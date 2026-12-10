<?php

namespace Tests\Support;

use App\Models\User;
use App\Support\Totp;

/**
 * Test helper for destructive tenant actions that need a fresh authenticator code. A code works once (its step is recorded), so the
 * helper hands out the successive steps current-1, current, current+1 (all inside the verifier window): up to three per test user.
 */
trait SuperAdminStepUp
{
    private const STEP_UP_SECRET = 'JBSWY3DPEHPK3PXP';

    /** @var array<string,int> */
    private array $stepUpOffsets = [];

    protected function withTwoFactor(User $user): User
    {
        $user->forceFill(['two_factor_secret' => self::STEP_UP_SECRET, 'two_factor_confirmed_at' => now(), 'two_factor_last_step' => null])->save();

        return $user;
    }

    protected function freshCode(User $user): string
    {
        $offset = $this->stepUpOffsets[$user->id] ?? -1;
        if ($offset > 1) {
            throw new \LogicException('Only three step-up codes fit one verifier window per test user.');
        }
        $this->stepUpOffsets[$user->id] = $offset + 1;

        return Totp::code(self::STEP_UP_SECRET, Totp::currentStep() + $offset);
    }
}
