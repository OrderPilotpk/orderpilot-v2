<?php

namespace App\Services;

use App\Models\User;
use App\Support\Totp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * The second sign-in step for superadmins: a code from an authenticator app, or one of eight single-use recovery codes.
 */
class SuperAdminTwoFactorService
{
    public function required(): bool
    {
        return (bool) config('security.superadmin.two_factor_required');
    }

    /** Starts the setup: a new secret the app is told about, not yet active until a first code proves it works. */
    public function beginSetup(User $user): array
    {
        $secret = Totp::generateSecret();
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
        ])->save();

        return [
            'secret' => $secret,
            'otpauth_uri' => Totp::provisioningUri($user->email, $secret, (string) config('security.two_factor.issuer')),
        ];
    }

    /** Turns it on when the first code is right. Returns the recovery codes (shown once), or null for a wrong code. */
    public function confirmSetup(User $user, string $code): ?array
    {
        if ($user->hasTwoFactorEnabled() || empty($user->two_factor_secret)) {
            return null;
        }

        $step = Totp::verify($user->two_factor_secret, $code);
        if ($step === null) {
            return null;
        }

        $codes = collect(range(1, 8))->map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)))->all();
        $user->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_last_step' => $step,
            'two_factor_recovery_codes' => json_encode(array_map(fn ($c) => Hash::make($c), $codes)),
        ])->save();

        Log::warning('security.superadmin_2fa_enabled', ['user_id' => $user->id]);

        return $codes;
    }

    /** Takes away 2FA (used by the emergency command, never through the web). */
    public function reset(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();
        $user->tokens()->delete();
    }

    /** A code from the app (each one works once) or an unused recovery code. */
    public function verifyCode(User $user, string $code): bool
    {
        if (! $user->hasTwoFactorEnabled()) {
            return false;
        }

        $step = Totp::verify($user->two_factor_secret, $code, $user->two_factor_last_step);
        if ($step !== null) {
            $user->forceFill(['two_factor_last_step' => $step])->save();

            return true;
        }

        return $this->consumeRecoveryCode($user, $code);
    }

    /**
     * Fresh step-up for a destructive action: a current authenticator code (or an unused recovery code) typed for THIS request.
     * Codes are single-use (the TOTP step is recorded), so a code captured from login or an earlier action cannot be replayed.
     * Returns null when proven, otherwise the error code: TWO_FACTOR_SETUP_REQUIRED, STEP_UP_REQUIRED, STEP_UP_INVALID, STEP_UP_LOCKED.
     */
    public function stepUp(User $user, ?string $code): ?string
    {
        if (! $user->hasTwoFactorEnabled()) {
            return 'TWO_FACTOR_SETUP_REQUIRED';
        }
        if ($code === null || trim($code) === '') {
            return 'STEP_UP_REQUIRED';
        }
        $guessKey = 'superadmin_2fa_guesses:'.$user->id;
        if (RateLimiter::tooManyAttempts($guessKey, 10)) {
            return 'STEP_UP_LOCKED';
        }
        if (! $this->verifyCode($user, trim($code))) {
            RateLimiter::hit($guessKey, 900);
            Log::warning('security.superadmin_step_up_failed', ['user_id' => $user->id]);

            return 'STEP_UP_INVALID';
        }
        RateLimiter::clear($guessKey);

        return null;
    }

    private function consumeRecoveryCode(User $user, string $code): bool
    {
        $code = Str::lower(trim($code));
        if (! preg_match('/^[a-z0-9]{5}-[a-z0-9]{5}$/', $code)) {
            return false;
        }

        $hashes = json_decode((string) $user->two_factor_recovery_codes, true) ?: [];
        foreach ($hashes as $i => $hash) {
            if (Hash::check($code, $hash)) {
                unset($hashes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => json_encode(array_values($hashes))])->save();
                Log::warning('security.superadmin_recovery_code_used', ['user_id' => $user->id, 'remaining' => count($hashes)]);

                return true;
            }
        }

        return false;
    }

    /** After the password is right: a short-lived, single-use ticket to present with the code. */
    public function startChallenge(User $user, bool $rememberMe): string
    {
        $ticket = Str::random(48);
        Cache::put($this->challengeKey($ticket), [
            'user_id' => $user->id,
            'remember_me' => $rememberMe,
            'attempts' => 0,
        ], now()->addMinutes((int) config('security.two_factor.challenge_minutes')));

        return $ticket;
    }

    /** Returns [User, rememberMe] when the ticket and code are right; the ticket is spent. */
    public function completeChallenge(string $ticket, string $code): ?array
    {
        $key = $this->challengeKey($ticket);
        $challenge = Cache::get($key);
        if (! is_array($challenge)) {
            return null;
        }

        $user = User::find($challenge['user_id']);
        if (! $user || ! $user->isSuperAdmin()) {
            Cache::forget($key);

            return null;
        }

        // Across all tickets: new tickets cannot be used to keep guessing codes for the same account.
        $guessKey = 'superadmin_2fa_guesses:'.$user->id;
        if (RateLimiter::tooManyAttempts($guessKey, 10)) {
            return null;
        }

        if ($this->verifyCode($user, $code)) {
            RateLimiter::clear($guessKey);
            Cache::forget($key);
            Log::warning('security.superadmin_login', ['user_id' => $user->id]);

            return [$user, (bool) $challenge['remember_me']];
        }

        RateLimiter::hit($guessKey, 900);
        $challenge['attempts']++;
        if ($challenge['attempts'] >= (int) config('security.two_factor.max_challenge_attempts')) {
            Cache::forget($key);
            Log::warning('security.superadmin_2fa_challenge_burned', ['user_id' => $user->id]);
        } else {
            Cache::put($key, $challenge, now()->addMinutes((int) config('security.two_factor.challenge_minutes')));
        }

        return null;
    }

    private function challengeKey(string $ticket): string
    {
        return 'superadmin_2fa_challenge:'.hash('sha256', $ticket);
    }
}
