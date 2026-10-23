<?php

namespace App\Domain\Agent\Tools\Restaurant;

use App\Domain\Agent\Restaurant\MenuDeliveryService;
use App\Domain\Agent\Tools\AgentTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;

/**
 * Asks the host to send the complete menu: the restaurant's menu flyer when one
 * is usable, otherwise a text menu from the catalog. The host delivers it after
 * the turn (AgentKernelConversationHandler); the model never writes the menu.
 */
class SendMenuTool implements AgentTool
{
    public const SIGNAL = 'menu_delivery';

    public function __construct(private readonly MenuDeliveryService $menus) {}

    public function name(): string
    {
        return 'send_menu';
    }

    public function description(): string
    {
        return 'Send the customer the complete menu (the restaurant\'s menu card, or a text menu if it has none). Use only when the customer asks to see or receive the whole menu. Not for questions about specific dishes, prices, sizes or add-ons: use search_menu or browse_menu for those.';
    }

    public function parameters(): array
    {
        return ['type' => 'OBJECT', 'properties' => (object) []];
    }

    public function tier(): ToolTier
    {
        return ToolTier::Signal;
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        $decision = $this->menus->decide($context->business);
        if ($decision === null) {
            return ToolResult::notConfigured('There is no menu to send right now.');
        }

        return ToolResult::ok([
            'menu_sent_as' => $decision['format'] === 'flyer' ? 'menu card image' : 'text menu',
            'instruction' => 'The full menu is delivered to the customer automatically. Do not list it yourself. If the customer only asked for the menu, nothing else is sent; if they also asked or ordered something, reply only to that.',
        ], [self::SIGNAL => $decision['format'] === 'flyer' ? 'flyer:'.$decision['flyer_id'] : 'text']);
    }
}
