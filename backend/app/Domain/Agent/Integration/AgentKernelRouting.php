<?php

namespace App\Domain\Agent\Integration;

use App\Domain\AI\Services\ConversationSessionManager;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Decides which architecture owns a conversation. The kernel handles a
 * conversation only when the feature flag is on AND the conversation is pinned
 * to it: either a synthetic test conversation pinned explicitly, or a real
 * WhatsApp conversation assigned by the staging pilot (see config agent.pilot).
 * The choice is stored on the conversation, so it never changes between turns.
 */
final class AgentKernelRouting
{
    public const ARCHITECTURE_KEY = 'agent_architecture';

    public const KERNEL_V1 = 'agent_kernel_v1';

    public const ASSIGNED_BY_KEY = 'agent_assigned_by';

    public const STAGING_PILOT = 'staging_pilot';

    public const ROLLOUT = 'rollout';

    public static function handles(Conversation $conversation): bool
    {
        if (! (bool) Config::get('agent.kernel.enabled', false) || ! self::isPinned($conversation)) {
            return false;
        }

        return $conversation->isTest() || self::pilotCovers($conversation) || self::rolloutCovers($conversation);
    }

    /**
     * A conversation pinned to the kernel is owned by it for good: when the kernel
     * or the pilot is switched off, or its number leaves the allowlist, its turns
     * are suspended rather than handed to the existing bot, which must never act
     * on kernel-owned order state.
     */
    public static function isSuspended(Conversation $conversation): bool
    {
        return self::isPinned($conversation) && ! self::handles($conversation);
    }

    /**
     * Staging pilot: assign a real WhatsApp conversation (Meta Cloud or WhatsApp Web) to the kernel when the
     * pilot covers it and the existing bot has nothing in progress there.
     */
    public static function assignPilot(Conversation $conversation, ?WhatsAppConnection $connection, ?Message $inbound = null): void
    {
        $assigned = ($conversation->metadata ?? [])[self::ARCHITECTURE_KEY] ?? null;
        if ($assigned !== null
            || $conversation->isTest()
            || ! (bool) Config::get('agent.kernel.enabled', false)
            || $connection === null
            || ! self::supportsKernel($connection)
            || (string) $connection->business_id !== (string) $conversation->business_id
            || ! self::pilotCovers($conversation)) {
            return;
        }

        // Never take over mid-flow: a fresh legacy cart or pending confirmation stays with the existing bot.
        if (! self::assign($conversation, $inbound, self::STAGING_PILOT)) {
            Log::info('Agent pilot: conversation left on the existing bot because it has an order in progress.', [
                'conversation_id' => (string) $conversation->id,
            ]);

            return;
        }
        Log::info('Agent pilot: conversation assigned to the agent kernel.', ['conversation_id' => (string) $conversation->id]);
    }

    /**
     * Rollout to real customers: assign a real WhatsApp conversation (Meta Cloud or WhatsApp Web) to the kernel when the rollout mode
     * covers its business and the existing bot has nothing in progress there.
     */
    public static function assignRollout(Conversation $conversation, ?WhatsAppConnection $connection, ?Message $inbound = null): void
    {
        $assigned = ($conversation->metadata ?? [])[self::ARCHITECTURE_KEY] ?? null;
        if ($assigned !== null
            || $conversation->isTest()
            || $connection === null
            || ! self::supportsKernel($connection)
            || (string) $connection->business_id !== (string) $conversation->business_id
            || ! self::rolloutCovers($conversation)) {
            return;
        }

        if (! self::assign($conversation, $inbound, self::ROLLOUT)) {
            Log::info('Agent rollout: conversation left on the existing bot because it has an order in progress.', [
                'conversation_id' => (string) $conversation->id,
            ]);

            return;
        }
        Log::info('Agent rollout: conversation assigned to the agent kernel.', ['conversation_id' => (string) $conversation->id]);
    }

    /**
     * Pins the conversation to the kernel unless the existing bot has a fresh order in progress there (an active
     * cart with items, or a confirmation awaiting "yes"). Stale legacy order state is closed first, in the same
     * transaction: no customer message, cart change or confirmation for agent.kernel.draft_idle_hours, or a
     * confirmation whose cart is no longer active. Its carts are abandoned and the confirmation is cleared by the
     * session rollover; placed orders are never touched. The kernel's session starts at this message, so it never
     * reads what the existing bot said before.
     */
    private static function assign(Conversation $conversation, ?Message $inbound, string $assignedBy): bool
    {
        $carts = Cart::where('conversation_id', $conversation->id)->where('status', 'active')->whereHas('items')->get(['id', 'updated_at']);
        $pending = ($conversation->metadata ?? [])['pending_order_confirmation'] ?? null;
        $awaiting = is_array($pending) && ($pending['state'] ?? null) === OrderConfirmationGuard::STATE_AWAITING;
        $stale = ($carts->isNotEmpty() || $awaiting) && self::legacyOrderIsStale($conversation, $inbound, $carts, $awaiting ? $pending : null);
        if (($carts->isNotEmpty() || $awaiting) && ! $stale) {
            return false;
        }

        DB::transaction(function () use ($conversation, $inbound, $assignedBy, $stale) {
            $locked = Conversation::whereKey($conversation->id)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }
            if ($stale) {
                app(ConversationSessionManager::class)->performSessionRollover($locked, now());
                Log::info('Agent routing: stale order state of the existing bot closed before assigning the conversation.', [
                    'conversation_id' => (string) $locked->id,
                ]);
            }
            $locked->forceFill([
                'metadata' => array_merge($locked->metadata ?? [], [
                    self::ARCHITECTURE_KEY => self::KERNEL_V1,
                    self::ASSIGNED_BY_KEY => $assignedBy,
                    'agent_assigned_at' => now()->toIso8601String(),
                    'ai_session_started_at' => ($inbound?->created_at ?? now())->toIso8601String(),
                ]),
            ])->save();
            $conversation->metadata = $locked->metadata;
            $conversation->syncOriginalAttribute('metadata');
        });

        return true;
    }

    /**
     * Legacy order state is stale when nothing happened for agent.kernel.draft_idle_hours (no customer message
     * before this one, cart change or confirmation), or when only a confirmation is left and its cart is no
     * longer active (a later "yes" could never place it).
     *
     * @param  Collection<int, Cart>  $carts
     */
    private static function legacyOrderIsStale(Conversation $conversation, ?Message $inbound, Collection $carts, ?array $pending): bool
    {
        if ($carts->isEmpty() && $pending !== null) {
            $cartId = (string) ($pending['cart_id'] ?? '');
            $cartActive = Str::isUuid($cartId) && Cart::whereKey($cartId)->where('conversation_id', $conversation->id)->where('status', 'active')->exists();
            if (! $cartActive) {
                return true;
            }
        }

        $idleHours = (int) Config::get('agent.kernel.draft_idle_hours', 3);
        if ($idleHours <= 0) {
            return false;
        }
        $cutoff = now()->subHours($idleHours);

        $times = $carts->pluck('updated_at')->filter()->all();
        foreach (['prompt_issued_at', 'created_at'] as $key) {
            try {
                if (! empty($pending[$key])) {
                    $times[] = Carbon::parse($pending[$key]);
                }
            } catch (\Throwable) {
                // An unreadable timestamp is no evidence of recent activity.
            }
        }
        $previous = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'inbound')
            ->whereIn('sender_type', ['customer', 'client'])
            ->when($inbound !== null, fn ($q) => $q->where('id', '!=', $inbound->id)->where('created_at', '<=', $inbound->created_at))
            ->latest('created_at')
            ->value('created_at');
        if ($previous !== null) {
            $times[] = Carbon::parse($previous);
        }

        foreach ($times as $time) {
            if (Carbon::parse($time)->greaterThan($cutoff)) {
                return false;
            }
        }

        return true;
    }

    /** Meta Cloud and WhatsApp Web (QR / Baileys) conversations can both be served by the kernel. */
    private static function supportsKernel(WhatsAppConnection $connection): bool
    {
        return $connection->isMetaCloud() || $connection->transport === 'baileys';
    }

    /** The business's only WhatsApp connection when the rollout covers this conversation (else null). */
    public static function rolloutConnection(Conversation $conversation): ?WhatsAppConnection
    {
        if ($conversation->isTest() || ! self::rolloutCovers($conversation)) {
            return null;
        }
        $connections = WhatsAppConnection::where('business_id', $conversation->business_id)->limit(2)->get();

        return $connections->count() === 1 ? $connections->first() : null;
    }

    /**
     * The rollout mode covers this conversation's business: kernel on, mode opt_in with the business switched
     * on, or mode all unless the business was switched off with the 'ai_kernel' override. A suspended or
     * inactive business, or one with AI off, is never covered.
     */
    public static function rolloutCovers(Conversation $conversation): bool
    {
        if ($conversation->isTest()) {
            return false;
        }

        return self::rolloutCoversBusiness($conversation->business);
    }

    /** Whether new conversations of this business go to the new assistant under the platform's rollout mode. */
    public static function rolloutCoversBusiness(?\App\Models\Business $business): bool
    {
        $mode = (string) Config::get('agent.rollout.mode', 'off');
        if (! (bool) Config::get('agent.kernel.enabled', false) || ! in_array($mode, ['opt_in', 'all'], true)) {
            return false;
        }

        if (! $business || ! $business->is_active || ! $business->isAiEnabled()) {
            return false;
        }
        $override = $business->getFeatureOverride('ai_kernel');

        return $mode === 'all' ? $override !== false : $override === true;
    }

    /**
     * The business's WhatsApp connection, as SendWhatsAppMessage resolves it: the
     * business's only connection. Ambiguous (several) or missing connections yield
     * null, so the pilot never assigns a conversation it cannot attribute.
     */
    public static function pilotConnection(Conversation $conversation): ?WhatsAppConnection
    {
        if ($conversation->isTest() || ! self::pilotCovers($conversation)) {
            return null;
        }
        $connections = WhatsAppConnection::where('business_id', $conversation->business_id)->limit(2)->get();

        return $connections->count() === 1 ? $connections->first() : null;
    }

    /** The pilot is on, in an allowed non-production environment, for this business and WhatsApp number. */
    public static function pilotCovers(Conversation $conversation): bool
    {
        $environments = array_values(array_diff((array) Config::get('agent.pilot.environments', []), ['production', 'prod']));
        $businessId = (string) Config::get('agent.pilot.business_id', '');
        $number = self::waId($conversation);

        return (bool) Config::get('agent.pilot.enabled', false)
            && $environments !== []
            && App::environment($environments)
            && ! App::environment(['production', 'prod'])
            && $businessId !== ''
            && (string) $conversation->business_id === $businessId
            && $number !== null
            && in_array($number, (array) Config::get('agent.pilot.numbers', []), true);
    }

    private static function isPinned(Conversation $conversation): bool
    {
        $metadata = $conversation->metadata ?? [];
        if (($metadata[self::ARCHITECTURE_KEY] ?? null) !== self::KERNEL_V1) {
            return false;
        }

        return $conversation->isTest() || in_array($metadata[self::ASSIGNED_BY_KEY] ?? null, [self::STAGING_PILOT, self::ROLLOUT], true);
    }

    /** The customer's WhatsApp ID from the Meta reply address (the digits before "@s.whatsapp.net"). */
    private static function waId(Conversation $conversation): ?string
    {
        $jid = (string) ($conversation->canonical_reply_jid ?: $conversation->remote_jid);
        if (! str_ends_with($jid, '@s.whatsapp.net')) {
            return null;
        }
        $digits = (string) preg_replace('/\D/', '', strstr($jid, '@', true));

        return $digits !== '' ? $digits : null;
    }

    /** Pin a test conversation to the kernel. Real conversations are assigned only through the staging pilot. */
    public static function pin(Conversation $conversation): void
    {
        if (! $conversation->isTest()) {
            throw new \DomainException('Only test conversations can be pinned to the agent kernel directly; real conversations go through the staging pilot.');
        }

        $conversation->forceFill([
            'metadata' => array_merge($conversation->metadata ?? [], [self::ARCHITECTURE_KEY => self::KERNEL_V1]),
        ])->save();
    }
}
