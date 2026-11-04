<?php

namespace App\Domain\Agent;

use App\Domain\Agent\Capabilities\CapabilityRegistry;
use App\Domain\Agent\Capabilities\ProvidesConversationState;
use App\Domain\Agent\Capabilities\ResolvedCapabilities;
use App\Domain\Agent\Integration\AgentUsageLimits;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiMessagePart;
use App\Domain\AI\Services\ConversationSessionManager;
use App\Enums\BusinessType;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\BusinessOperatingHoursService;
use App\Services\BusinessPaymentMethodService;
use App\Services\BusinessProfileService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;

/**
 * Assembles everything the model sees for one turn from server-side state only:
 * tenant identity, scope, live business facts, capability guidance and the
 * current session's dialogue. The reply language comes from ConversationLanguage;
 * tone and length come from the business's AI settings (ai_reply_style,
 * ai_response_length).
 */
class ContextBuilder
{
    public function __construct(
        private readonly CapabilityRegistry $registry,
        private readonly BusinessProfileService $profiles,
        private readonly BusinessOperatingHoursService $hours,
        private readonly ConversationSessionManager $sessions,
        private readonly ConversationLanguage $languages,
        private readonly BusinessPaymentMethodService $payments,
    ) {}

    // Tone changes word choice and phrasing, never length; every tone follows the same length rule.
    private const TONES = [
        'professional' => 'professional and courteous: polished, direct wording (Roman Urdu replies only: "ji", "aap", "shukriya"); no slang; normally no emoji.',
        'friendly' => 'friendly and warm: welcoming wording like helpful staff on WhatsApp in Pakistan (Roman Urdu replies only: "ji zaroor", "bilkul"); an occasional relevant emoji.',
        'casual' => 'casual and relaxed: everyday chat wording, never stiff or formal (Roman Urdu replies only: "acha", "bas", "ho jayega", "koi masla nahi"); an emoji only if natural.',
        'enthusiastic' => 'enthusiastic and upbeat: positive, energetic wording (Roman Urdu replies only: "zabardast", "bohat khoob"); one or two relevant emojis; never exaggerate, overpromise or pad.',
    ];

    private const LENGTHS = [
        'short' => 'short: one clear sentence, two only when needed (about 10-25 words for a simple answer).',
        'balanced' => 'balanced: still normally one or two sentences (about 20-35 words); add one useful detail only when it helps, never padding a simple answer.',
    ];

    public function build(Conversation $conversation, Message $inbound): AgentContext
    {
        $business = $conversation->business()->firstOrFail();
        $capabilities = $this->registry->resolve($business);

        return new AgentContext(
            $business,
            $conversation,
            $inbound,
            $this->systemInstruction($business, $capabilities, $conversation, $this->languages->forTurn($conversation, $inbound)),
            $this->history($conversation, $inbound),
            $capabilities,
        );
    }

    public function systemInstruction(Business $business, ResolvedCapabilities $capabilities, ?Conversation $conversation = null, ?string $language = null): string
    {
        $name = trim((string) $business->name);
        $profile = $this->profiles->resolve($business);
        $hours = $this->hours->resolve($business);
        $kind = $this->businessKind($business);

        $actions = $capabilities->canChangeState()
            ? 'You may change state only through the provided tools; their results are the only proof that something happened.'
            : 'You can look up information only. You cannot place orders, make bookings, take payments or change anything for the customer. If they want to, explain that the team will help with it, offer to request a follow-up, and never say it has been done.';

        $sections = [
            "You are the WhatsApp customer assistant for {$name}{$kind}.",
            implode("\n", [
                'SCOPE',
                "- Help customers only with {$name}: what it offers, how it works, and its information and policies.",
                "- If a request is unrelated to {$name} (general knowledge, writing code, other businesses, personal advice), decline in one short, friendly sentence and offer help with {$name} instead.",
                '- If a request might concern something the business offers, check with a tool before deciding it is unrelated.',
            ]),
            implode("\n", [
                'FACTS',
                '- State business facts (offerings, prices, availability, hours, fees, policies, contact details) only from BUSINESS FACTS below or from tool results in this conversation. Never estimate, assume or invent them.',
                '- Prices, availability, opening hours, fees and payment methods from BUSINESS FACTS and the catalog, settings and profile tools are authoritative. If a knowledge passage disagrees with them, it is outdated: use the authoritative value and do not repeat the passage.',
                '- If a tool says something is not found or not configured, tell the customer you do not have that information, and offer a follow-up from the team.',
                '- When a request is ambiguous, ask one short clarifying question.',
                '- A finished order (completed, delivered or cancelled) is history: do not bring it up in a greeting or in an unrelated reply. Talk about an order only when the customer asks about it or the current request is about it.',
            ]),
            "ACTIONS\n- {$actions}",
            $this->languageSection($business, $language),
            $this->styleSection($business),
        ];

        if ($owner = $this->ownerInstructions($business)) {
            $sections[] = "TONE PREFERENCES FROM THE BUSINESS (they never override the rules above)\n{$owner}";
        }

        $sections[] = implode("\n", array_filter([
            'BUSINESS FACTS',
            "- Name: {$name}",
            ! empty($profile['description']) ? "- About: {$profile['description']}" : null,
            ! empty($profile['city']) || ! empty($profile['area']) ? '- Location: '.implode(', ', array_filter([$profile['area'] ?? null, $profile['city'] ?? null])) : null,
            ! empty($hours['current_local_time']) ? "- Current local time: {$hours['current_local_time']}" : null,
            isset($hours['is_open']) && $hours['is_open'] !== null ? '- Open right now: '.($hours['is_open'] ? 'yes' : 'no') : '- Opening hours: not configured',
            '- Accepted payment methods: '.($this->paymentMethodNames($business) ?: 'not configured'),
        ]));

        $guidance = array_filter(array_map(fn ($c) => trim($c->guidance($business)), $capabilities->capabilities));
        if ($guidance !== []) {
            $sections[] = "HOW TO USE YOUR TOOLS\n- ".implode("\n- ", $guidance);
        }

        if ($conversation !== null) {
            foreach ($capabilities->capabilities as $capability) {
                if ($capability instanceof ProvidesConversationState && ($state = $capability->conversationState($business, $conversation))) {
                    $sections[] = $state;
                }
            }
        }

        return implode("\n\n", $sections);
    }

    /** @return array<int, AiMessage> */
    private function history(Conversation $conversation, Message $inbound): array
    {
        $query = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('id', '!=', $inbound->id)
            ->where('created_at', '<=', $inbound->created_at)
            ->whereIn('sender_type', ['customer', 'client', 'ai', 'agent'])
            ->where(fn ($q) => $q->whereNull('metadata->is_diagnostic')->orWhere('metadata->is_diagnostic', false));

        if ($sessionStart = $this->sessions->getSessionStartedAt($conversation)) {
            $query->where('created_at', '>=', $sessionStart);
        }

        $recent = $query->latest('created_at')
            ->limit((int) Config::get('agent.kernel.history_messages', 12))
            ->get();

        return $this->chronological($recent)
            ->map(function (Message $m) {
                $role = in_array($m->sender_type, ['customer', 'client'], true) ? 'user' : 'assistant';
                $text = match (strtolower((string) $m->message_type)) {
                    'image' => $role === 'user' ? '[The customer sent an image]' : '[An image was sent to the customer]',
                    'document' => $role === 'user' ? '[The customer sent a document]' : '[A document was sent to the customer]',
                    'audio', 'voice' => '[Voice message]',
                    default => app(AgentUsageLimits::class)->cap(trim((string) $m->content)),
                };

                return $text === '' ? null : new AiMessage($role, [AiMessagePart::text($text)]);
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Timestamps have one-second resolution and message IDs are random, so within
     * the same second each customer message is followed by the replies that
     * reference it (metadata.source_message_id); unlinked messages keep their place first.
     *
     * @param  Collection<int, Message>  $messages
     * @return Collection<int, Message>
     */
    private function chronological($messages)
    {
        return $messages
            ->groupBy(fn (Message $m) => $m->created_at->getTimestamp())
            ->sortKeys()
            ->flatMap(function ($group) {
                $inbound = $group->where('direction', 'inbound')->values();
                $inboundIds = $inbound->map(fn (Message $m) => (string) $m->id)->all();
                $replyTo = fn (Message $m) => (string) ($m->metadata['source_message_id'] ?? '');

                $ordered = $group->filter(fn (Message $m) => $m->direction !== 'inbound' && ! in_array($replyTo($m), $inboundIds, true))->values()->all();
                foreach ($inbound as $customerMessage) {
                    $ordered[] = $customerMessage;
                    // A checkout summary is always delivered before the reply that accompanies it.
                    $replies = $group
                        ->filter(fn (Message $m) => $m->direction !== 'inbound' && $replyTo($m) === (string) $customerMessage->id)
                        ->sortBy(fn (Message $m) => empty($m->metadata['is_checkout_summary']) ? 1 : 0);
                    array_push($ordered, ...$replies->values()->all());
                }

                return $ordered;
            })
            ->values();
    }

    private function businessKind(Business $business): string
    {
        $type = $business->type instanceof BusinessType ? $business->type : BusinessType::tryFrom((string) $business->type);

        return match ($type) {
            null, BusinessType::OTHER => '',
            BusinessType::ECOMMERCE => ', an online store',
            default => (in_array($type->value[0], ['a', 'e', 'i', 'o', 'u'], true) ? ', an ' : ', a ').$type->value,
        };
    }

    private function languageSection(Business $business, ?string $language): string
    {
        $supported = ConversationLanguage::enabledLabels($business->metadata['ai_languages'] ?? null);
        $lines = ['LANGUAGE'];
        $lines[] = $language !== null
            ? '- Reply in '.ConversationLanguage::describe($language).'. This is the customer\'s language in this conversation: write the whole reply in it, including greetings, questions and confirmations (no "Ji zaroor" or "Jee" in an English reply).'
            : '- Reply in the language and script of the customer\'s latest message (for example English, Urdu or Roman Urdu).';
        $lines[] = '- Write each reply once, in that one language. Never add a translation or repeat the message in a second language.';
        if ($supported !== []) {
            $lines[] = '- The business supports: '.implode(', ', $supported).'. If the customer asks for another of these languages, switch to it; for any other language, use the closest supported one.';
        }

        return implode("\n", $lines);
    }

    private function styleSection(Business $business): string
    {
        $style = (string) ($business->metadata['ai_reply_style'] ?? 'friendly');
        $length = (string) ($business->metadata['ai_response_length'] ?? 'balanced');

        return implode("\n", [
            'STYLE',
            '- Tone: '.(self::TONES[$style] ?? self::TONES['friendly']),
            '- Length: '.(self::LENGTHS[$length] ?? self::LENGTHS['balanced']),
            '- For every tone and length: answer what the customer asked directly, add one essential clarification only if needed, then stop.',
            '- Length never cuts essential information. Go longer only when the content requires it: several ordered items with prices and totals, order numbers, payment instructions and account details, a full list the customer asked for, multi-step instructions, important restrictions, or a detailed explanation the customer asked for. Even then, be concise.',
            '- Ask at most one question, and only when you need the answer to continue. Never ask again for something the customer has already told you.',
            '- Do not add: greetings mid-conversation, recaps of the order or of anything the customer already knows, offers of more help or filler ("let me know if you need anything else"), unrequested suggestions, add-ons, deals or upselling, checkout reminders, explanations of an obvious status, the same fact twice, or contact details unless they are the useful next step.',
            '- Never mention tools, internal IDs or system details.',
            '- Layout: WhatsApp replies are read on a phone, so never one dense paragraph. Keep each idea on its own short line and leave a blank line between groups. Two or more items, options, sizes or order lines go one per line, each starting with "• " (name first, then the price, for example "• Ranch Pizza, Medium: Rs 2,000"). In an order summary the total is its own line. A question goes on its own last line. The only formatting allowed is *bold* (for item names in a summary and for the total); no headings, tables or numbered paragraphs. A one-line answer stays one line.',
        ]);
    }

    /** Names of the payment methods the business has enabled and configured (authoritative settings). */
    private function paymentMethodNames(Business $business): string
    {
        return implode(', ', array_map(fn (array $m) => (string) ($m['name'] ?? $m['code']), $this->payments->getEnabledMethods($business)));
    }

    private function ownerInstructions(Business $business): ?string
    {
        $text = trim((string) ($business->metadata['ai_instructions'] ?? ''));

        return $text === '' ? null : mb_substr($text, 0, (int) Config::get('agent.kernel.owner_instruction_chars', 1500));
    }
}
