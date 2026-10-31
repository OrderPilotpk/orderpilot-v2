<?php

namespace App\Domain\Agent\Integration;

use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\WhatsAppConnection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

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
     * Staging pilot: assign a real Meta Cloud conversation to the kernel when the
     * pilot covers it and the existing bot has nothing in progress there.
     */
    public static function assignPilot(Conversation $conversation, ?WhatsAppConnection $connection): void
    {
        $assigned = ($conversation->metadata ?? [])[self::ARCHITECTURE_KEY] ?? null;
        if ($assigned !== null
            || $conversation->isTest()
            || ! (bool) Config::get('agent.kernel.enabled', false)
            || $connection === null
            || ! $connection->isMetaCloud()
            || (string) $connection->business_id !== (string) $conversation->business_id
            || ! self::pilotCovers($conversation)) {
            return;
        }

        // Never take over mid-flow: a legacy cart or pending confirmation stays with the existing bot.
        $legacyCart = Cart::where('conversation_id', $conversation->id)->where('status', 'active')->whereHas('items')->exists();
        $legacyConfirmation = (($conversation->metadata ?? [])['pending_order_confirmation']['state'] ?? null) === OrderConfirmationGuard::STATE_AWAITING;
        if ($legacyCart || $legacyConfirmation) {
            Log::info('Agent pilot: conversation left on the existing bot because it has an order in progress.', [
                'conversation_id' => (string) $conversation->id,
            ]);

            return;
        }

        $conversation->forceFill([
            'metadata' => array_merge($conversation->metadata ?? [], [
                self::ARCHITECTURE_KEY => self::KERNEL_V1,
                self::ASSIGNED_BY_KEY => self::STAGING_PILOT,
                'agent_assigned_at' => now()->toIso8601String(),
            ]),
        ])->save();
        Log::info('Agent pilot: conversation assigned to the agent kernel.', ['conversation_id' => (string) $conversation->id]);
    }

    /**
     * Rollout to real customers: assign a real Meta Cloud conversation to the kernel when the rollout mode
     * covers its business and the existing bot has nothing in progress there.
     */
    public static function assignRollout(Conversation $conversation, ?WhatsAppConnection $connection): void
    {
        $assigned = ($conversation->metadata ?? [])[self::ARCHITECTURE_KEY] ?? null;
        if ($assigned !== null
            || $conversation->isTest()
            || $connection === null
            || ! $connection->isMetaCloud()
            || (string) $connection->business_id !== (string) $conversation->business_id
            || ! self::rolloutCovers($conversation)) {
            return;
        }

        $legacyCart = Cart::where('conversation_id', $conversation->id)->where('status', 'active')->whereHas('items')->exists();
        $legacyConfirmation = (($conversation->metadata ?? [])['pending_order_confirmation']['state'] ?? null) === OrderConfirmationGuard::STATE_AWAITING;
        if ($legacyCart || $legacyConfirmation) {
            Log::info('Agent rollout: conversation left on the existing bot because it has an order in progress.', [
                'conversation_id' => (string) $conversation->id,
            ]);

            return;
        }

        $conversation->forceFill([
            'metadata' => array_merge($conversation->metadata ?? [], [
                self::ARCHITECTURE_KEY => self::KERNEL_V1,
                self::ASSIGNED_BY_KEY => self::ROLLOUT,
                'agent_assigned_at' => now()->toIso8601String(),
            ]),
        ])->save();
        Log::info('Agent rollout: conversation assigned to the agent kernel.', ['conversation_id' => (string) $conversation->id]);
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
        $mode = (string) Config::get('agent.rollout.mode', 'off');
        if (! (bool) Config::get('agent.kernel.enabled', false) || ! in_array($mode, ['opt_in', 'all'], true) || $conversation->isTest()) {
            return false;
        }

        $business = $conversation->business;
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

    /**
     * Local development only. A developer machine that shares a live WhatsApp number (the local pilot is on)
     * may talk to the allowlisted testers and nobody else: any other customer who writes to that number is
     * neither answered by the existing bot nor sent anything from here. Never true outside APP_ENV=local, so
     * staging and production are unaffected. A customer whose number cannot be read counts as not allowlisted.
     */
    public static function localRecipientBlocked(Conversation $conversation): bool
    {
        if (! App::environment('local') || ! (bool) Config::get('agent.pilot.enabled', false) || $conversation->isTest()) {
            return false;
        }
        $number = self::waId($conversation);

        return $number === null || ! in_array($number, (array) Config::get('agent.pilot.numbers', []), true);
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
