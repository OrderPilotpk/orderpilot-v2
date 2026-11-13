<?php

namespace App\Domain\CommercialBilling\Access;

/**
 * Reads the Phase 7 commercial access policy from configuration (commercial_billing.access_lifecycle) and validates it. An
 * unknown or malformed value never restricts anyone: an unknown mode is off, a missing or invalid grace length means no
 * grace length is configured (enforce then behaves as observe), and a channel value other than 'closed' is open.
 */
final class CommercialAccessPolicySettings
{
    public const MODE_OFF = 'off';

    public const MODE_OBSERVE = 'observe';

    public const MODE_ENFORCE = 'enforce';

    public const CHANNEL_TABLE_QR = 'table_qr';

    public const CHANNEL_WEB = 'web';

    public const CHANNELS = [self::CHANNEL_TABLE_QR, self::CHANNEL_WEB];

    public const MAX_GRACE_HOURS = 720;

    public function mode(): string
    {
        $mode = strtolower(trim((string) config('commercial_billing.access_lifecycle.mode', self::MODE_OFF)));

        return in_array($mode, [self::MODE_OBSERVE, self::MODE_ENFORCE], true) ? $mode : self::MODE_OFF;
    }

    /** Whether anything is recorded (observe or enforce). */
    public function tracking(): bool
    {
        return $this->mode() !== self::MODE_OFF;
    }

    /** The configured grace length in whole hours (1..720), or null when none is configured. There is no default. */
    public function graceHours(): ?int
    {
        $value = config('commercial_billing.access_lifecycle.grace_hours');
        if ($value === null || $value === '' || is_bool($value)) {
            return null;
        }
        $text = trim((string) $value);
        if (preg_match('/^\d+$/', $text) !== 1) {
            return null;
        }
        $hours = (int) $text;

        return $hours >= 1 && $hours <= self::MAX_GRACE_HOURS ? $hours : null;
    }

    /** Whether the storefront policy is applied: enforce mode AND an explicitly configured grace length. */
    public function enforcing(): bool
    {
        return $this->mode() === self::MODE_ENFORCE && $this->graceHours() !== null;
    }

    /** The effective mode recorded with a grace episode: enforce only when the policy is really enforced. */
    public function effectiveMode(): string
    {
        return $this->enforcing() ? self::MODE_ENFORCE : ($this->tracking() ? self::MODE_OBSERVE : self::MODE_OFF);
    }

    /** Whether a public channel is open in a commercial state, by the configured policy (grace or paused only). */
    public function channelOpen(string $state, string $channel): bool
    {
        if (! in_array($channel, self::CHANNELS, true)) {
            return true;
        }
        $value = strtolower(trim((string) config("commercial_billing.access_lifecycle.storefront.{$state}.{$channel}", 'open')));

        return $value !== 'closed';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $storefront = [];
        foreach (['grace', 'paused'] as $state) {
            foreach (self::CHANNELS as $channel) {
                $storefront[$state][$channel] = $this->channelOpen($state, $channel) ? 'open' : 'closed';
            }
        }

        return [
            'mode' => $this->mode(), 'grace_hours' => $this->graceHours(), 'policy_configured' => $this->graceHours() !== null,
            'enforcing' => $this->enforcing(), 'storefront' => $storefront,
        ];
    }
}
