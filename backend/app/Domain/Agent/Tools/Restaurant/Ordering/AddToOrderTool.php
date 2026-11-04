<?php

namespace App\Domain\Agent\Tools\Restaurant\Ordering;

use App\Domain\Agent\Restaurant\DraftChangeRejected;
use App\Domain\Agent\Restaurant\OrderDraftService;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\AgentTransaction;
use App\Models\Cart;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

class AddToOrderTool extends OrderTool
{
    public function __construct(OrderDraftService $drafts, private readonly RestaurantCartService $carts)
    {
        parent::__construct($drafts);
    }

    public function name(): string
    {
        return 'add_to_order';
    }

    public function description(): string
    {
        return 'Add one or more menu items or deals to the customer\'s order, using IDs from search_menu or browse_menu. Only call when the customer asks to order or add something. All lines are added together or none are.';
    }

    public function parameters(): array
    {
        $max = (int) Config::get('agent.ordering.max_quantity', 50);

        return [
            'type' => 'OBJECT',
            'properties' => [
                'lines' => [
                    'type' => 'ARRAY',
                    'minItems' => 1,
                    'maxItems' => (int) Config::get('agent.ordering.max_lines_per_call', 10),
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'item_id' => ['type' => 'STRING', 'description' => 'item_id of a menu item. Omit for deals.', 'maxLength' => 64],
                            'deal_id' => ['type' => 'STRING', 'description' => 'deal_id of a deal. Omit for menu items.', 'maxLength' => 64],
                            'variant_id' => ['type' => 'STRING', 'description' => 'Required when the item has sizes or variants: the one the customer chose.', 'maxLength' => 64],
                            'quantity' => ['type' => 'INTEGER', 'minimum' => 1, 'maximum' => $max],
                            'add_ons' => [
                                'type' => 'ARRAY',
                                'maxItems' => 10,
                                'items' => [
                                    'type' => 'OBJECT',
                                    'properties' => [
                                        'add_on_id' => ['type' => 'STRING', 'maxLength' => 64],
                                        'quantity' => ['type' => 'INTEGER', 'description' => 'Total add-on units for this line. Defaults to one per item.', 'minimum' => 1, 'maximum' => $max],
                                    ],
                                    'required' => ['add_on_id'],
                                ],
                            ],
                            'notes' => ['type' => 'STRING', 'description' => 'Preparation request the customer stated, e.g. "no onions".', 'maxLength' => 200],
                        ],
                        'required' => ['quantity'],
                    ],
                ],
            ],
            'required' => ['lines'],
        ];
    }

    public function tier(): ToolTier
    {
        return ToolTier::Draft;
    }

    protected function handle(array $arguments, ToolContext $context): ToolResult
    {
        $resolved = [];
        $problems = [];
        foreach ($arguments['lines'] as $index => $line) {
            $result = $this->resolveLine($line, $context);
            if (isset($result['problem'])) {
                $problems[] = ['line' => $index] + $result['problem'];
            } else {
                $resolved[] = $result;
            }
        }

        if ($problems !== []) {
            throw new DraftChangeRejected('LINES_NEED_ATTENTION', 'Nothing was added. Resolve these lines first (ask the customer where a choice is needed).', ['problems' => $problems]);
        }

        $transaction = $this->drafts->mutate($context, function (AgentTransaction $transaction, Cart $cart) use ($resolved) {
            foreach ($resolved as $line) {
                if ($line['deal_id'] !== null) {
                    $this->carts->addDeal($cart, $line['deal_id'], $line['quantity'], [], $line['notes']);
                } else {
                    $this->carts->addItem($cart, $line['item_id'], $line['quantity'], $line['variant_id'], $line['add_ons'], $line['notes']);
                }
                $cart->refresh();
            }
        });

        return ToolResult::ok([
            'added' => array_map(fn ($l) => ['name' => $l['name'], 'quantity' => $l['quantity']], $resolved),
            'order' => $this->present($context, $transaction),
        ]);
    }

    /** @return array<string, mixed> */
    private static function priceNotSet(string $name): array
    {
        return [
            'code' => 'PRICE_NOT_SET',
            'message' => "{$name} has no price set yet, so it cannot be added. Tell the customer its price is not set at the moment and that the restaurant staff can confirm it; offer to pass the question to staff. Do not guess a price.",
            'item' => $name,
        ];
    }

    /** @return array<string, mixed> Either a resolved line or ['problem' => ...] */
    private function resolveLine(array $line, ToolContext $context): array
    {
        $itemId = $line['item_id'] ?? null;
        $dealId = $line['deal_id'] ?? null;
        $quantity = (int) $line['quantity'];
        $notes = isset($line['notes']) && trim($line['notes']) !== '' ? trim($line['notes']) : null;

        if (($itemId === null) === ($dealId === null)) {
            return ['problem' => ['code' => 'ITEM_OR_DEAL_REQUIRED', 'message' => 'Give exactly one of item_id or deal_id.']];
        }

        if ($dealId !== null) {
            $deal = Str::isUuid($dealId) ? MenuDeal::where('business_id', $context->businessId())->find($dealId) : null;
            if (! $deal) {
                return ['problem' => ['code' => 'NOT_ON_MENU', 'message' => 'Unknown deal_id. Look the deal up with browse_menu.']];
            }
            if (! $deal->is_available) {
                return ['problem' => ['code' => 'UNAVAILABLE', 'message' => "{$deal->name} is not available right now."]];
            }
            if (! empty($line['variant_id']) || ! empty($line['add_ons'])) {
                return ['problem' => ['code' => 'NOT_APPLICABLE_TO_DEAL', 'message' => 'Deals take no variant or add-ons.']];
            }
            if ((float) $deal->price <= 0) {
                return ['problem' => self::priceNotSet($deal->name)];
            }

            return ['deal_id' => (string) $deal->id, 'item_id' => null, 'variant_id' => null, 'add_ons' => [], 'quantity' => $quantity, 'notes' => $notes, 'name' => $deal->name];
        }

        $item = Str::isUuid($itemId) ? MenuItem::where('business_id', $context->businessId())->with(['variants', 'addOns'])->find($itemId) : null;
        if (! $item) {
            return ['problem' => ['code' => 'NOT_ON_MENU', 'message' => 'Unknown item_id. Look the item up with search_menu.']];
        }
        if (! $item->is_available) {
            return ['problem' => ['code' => 'UNAVAILABLE', 'message' => "{$item->name} is not available right now."]];
        }

        $variants = $item->variants->filter(fn ($v) => $v->is_available !== false)->values();
        $variantId = $line['variant_id'] ?? null;
        $options = $variants->map(fn ($v) => ['variant_id' => (string) $v->id, 'name' => $v->name, 'price' => (float) ($v->price_override ?? $item->price)])->all();

        if ($variants->isNotEmpty() && $variantId === null) {
            return ['problem' => ['code' => 'VARIANT_REQUIRED', 'message' => "Ask which option of {$item->name} the customer wants; do not choose for them.", 'item' => $item->name, 'options' => $options]];
        }
        if ($variantId !== null && ! $variants->contains(fn ($v) => (string) $v->id === $variantId)) {
            return ['problem' => ['code' => 'INVALID_VARIANT', 'message' => "That option does not belong to {$item->name}.", 'item' => $item->name, 'options' => $options]];
        }

        // The price the customer would pay for the dish itself (its chosen option, or the dish). Free add-ons are fine.
        $chosen = $variantId !== null ? $variants->first(fn ($v) => (string) $v->id === $variantId) : null;
        if ((float) ($chosen?->price_override ?? $item->price) <= 0) {
            return ['problem' => self::priceNotSet($item->name)];
        }

        $addOns = [];
        foreach ((array) ($line['add_ons'] ?? []) as $requested) {
            $addOn = $item->addOns->first(fn ($a) => (string) $a->id === (string) $requested['add_on_id'] && $a->is_available);
            if (! $addOn) {
                return ['problem' => [
                    'code' => 'INVALID_ADD_ON',
                    'message' => "That add-on is not available for {$item->name}.",
                    'item' => $item->name,
                    'options' => $item->addOns->where('is_available', true)->map(fn ($a) => ['add_on_id' => (string) $a->id, 'name' => $a->name, 'price' => (float) $a->price])->values()->all(),
                ]];
            }
            $addOns[] = ['id' => (string) $addOn->id, 'quantity' => (int) ($requested['quantity'] ?? $quantity)];
        }

        return ['item_id' => (string) $item->id, 'deal_id' => null, 'variant_id' => $variantId, 'add_ons' => $addOns, 'quantity' => $quantity, 'notes' => $notes, 'name' => $item->name];
    }
}
