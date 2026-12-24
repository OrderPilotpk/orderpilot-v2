<?php

namespace App\Services;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\Onboarding\SignupPlanConsentService;
use App\Exceptions\BusinessSuspendedException;
use App\Exceptions\EmailVerificationRequiredException;
use App\Exceptions\RegistrationPendingException;
use App\Exceptions\RegistrationRejectedException;
use App\Exceptions\TrialExpiredException;
use App\Mail\ResetPasswordMail;
use App\Mail\VerifyEmailMail;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

class AuthService
{
    /** How long a password reset code works. The reset email quotes this same number. */
    public const PASSWORD_RESET_CODE_MINUTES = 15;

    public function signup(array $data): array
    {
        $result = DB::transaction(function () use ($data) {
            // Monthly onboarding only (the controller sets this key only while the rollout control is on): the applicant's plan choice is
            // validated against the live public plan before anything is created, so a refusal leaves no account behind.
            $planChoice = null;
            if (! empty($data['plan_choice'])) {
                $consents = app(SignupPlanConsentService::class);
                $planChoice = $consents->wantsPayg($data['plan_choice'])
                    ? $consents->validatePayg($data['plan_choice'])
                    : $consents->validate($data['plan_choice']);
            }

            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => Hash::make($data['password']),
                'email_verification_required' => true,
            ]);

            // Create default business for user with pending approval
            $businessName = $data['business_name'] ?? ($data['name']."'s Business");
            $businessType = $data['business_type'] ?? 'restaurant';
            $requestedPlan = strtolower($data['requested_plan'] ?? $data['plan'] ?? 'trial');

            $defaultPlan = app(PlatformSettingsService::class)->getDefaultPlan();

            $business = Business::create([
                'name' => $businessName,
                'slug' => \App\Support\BusinessSlugGenerator::generate($businessName, $data['city'] ?? null),
                'type' => $businessType,
                'phone' => $data['phone'] ?? null,
                'currency' => $data['currency'] ?? 'PKR',
                'timezone' => $data['timezone'] ?? 'Asia/Karachi',
                'plan' => $defaultPlan,
                'is_active' => false,
                'approval_status' => 'pending',
                'requested_plan' => $requestedPlan,
                'metadata' => [
                    'address' => $data['address'] ?? null,
                    'city' => $data['city'] ?? null,
                    'area' => $data['area'] ?? null,
                    'cuisine' => $data['cuisine'] ?? null,
                    'prep_time_minutes' => $data['prep_time'] ?? 20,
                    'delivery_enabled' => $data['delivery'] ?? true,
                    'takeaway_enabled' => $data['takeaway'] ?? true,
                    'dine_in_enabled' => $data['dine_in'] ?? true,
                ],
            ]);

            // Assign user as owner
            BusinessMember::create([
                'business_id' => $business->id,
                'user_id' => $user->id,
                'role' => 'owner',
                'is_active' => true,
            ]);

            if ($planChoice !== null) {
                $consents = app(SignupPlanConsentService::class);
                if (($planChoice['model'] ?? null) !== 'payg') {
                    $consents->record((string) $business->id, $planChoice, $data['plan_choice_ip'] ?? null);
                }
                // The customer's selected model and package, kept for approval to honour (never silently replaced).
                $business->update(['metadata' => array_merge($business->metadata ?? [], ['signup_selection' => $consents->selectionSnapshot($planChoice, $data['plan_choice_ip'] ?? null)])]);
            }

            // Sign-up does not ask for opening hours. Without any schedule a restaurant counts as closed and cannot take
            // an order, so it starts with the default week (12:00 PM to 12:00 AM, every day), flagged as a default so
            // the owner is reminded to set the real hours in Settings.
            if (empty($data['hours']) || ! is_array($data['hours'])) {
                foreach (range(0, 6) as $day) {
                    BusinessHour::create([
                        'business_id' => $business->id,
                        'day_of_week' => $day,
                        'open_time' => '12:00:00',
                        'close_time' => '00:00:00',
                        'is_closed' => false,
                    ]);
                }
                $business->update(['metadata' => array_merge($business->metadata ?? [], ['hours_are_default' => true])]);
            }

            // Hours sent by an API client are used as they are
            if (! empty($data['hours']) && is_array($data['hours'])) {
                foreach ($data['hours'] as $hourData) {
                    BusinessHour::create([
                        'business_id' => $business->id,
                        'day_of_week' => $hourData['day_of_week'],
                        'open_time' => WorkspaceService::normalizeClockTime($hourData['open_time']) ?? $hourData['open_time'],
                        'close_time' => WorkspaceService::normalizeClockTime($hourData['close_time']) ?? $hourData['close_time'],
                        'is_closed' => (bool) ($hourData['is_closed'] ?? false),
                    ]);
                }
            }

            return [
                'user' => $user,
                'business' => $business,
                'approval_pending' => true,
                'email_verification_required' => true,
                'message' => 'Your account registration has been submitted successfully and is pending SuperAdmin approval. A verification link has been sent to your email address.',
            ];
        });

        // Send verification email after registration transaction has successfully committed
        try {
            $this->sendVerificationEmail($result['user']);
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch signup email verification', [
                'user_id' => $result['user']->id,
                'error' => get_class($e),
            ]);
        }

        return $result;
    }

    public function sendVerificationEmail(User $user): void
    {
        $signedApiUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        $frontendBaseUrl = $this->resolveFrontendUrl();

        $parsed = parse_url($signedApiUrl);
        parse_str($parsed['query'] ?? '', $queryParams);

        $expires = $queryParams['expires'] ?? '';
        $signature = $queryParams['signature'] ?? '';
        $hash = sha1($user->email);

        $verificationUrl = "{$frontendBaseUrl}/verify-email?id={$user->id}&hash={$hash}&expires={$expires}&signature={$signature}";

        $businessId = BusinessMember::withoutGlobalScopes()->where('user_id', $user->id)->orderBy('created_at')->value('business_id');
        $businessName = $businessId ? Business::withoutGlobalScopes()->whereKey($businessId)->value('name') : null;

        Mail::to($user->email)->queue(new VerifyEmailMail($user, $verificationUrl, $businessName !== null ? (string) $businessName : null));
    }

    public function resolveFrontendUrl(): string
    {
        $frontendBaseUrl = config('app.frontend_url') ?? env('FRONTEND_URL');
        $appUrl = (string) (config('app.url') ?? env('APP_URL', ''));

        $isStaging = app()->environment('staging')
            || str_contains($appUrl, 'staging')
            || (is_string($frontendBaseUrl) && str_contains($frontendBaseUrl, 'staging'));

        $isProduction = app()->environment('production')
            || (str_contains($appUrl, 'orderpilot.pk') && ! $isStaging)
            || (is_string($frontendBaseUrl) && str_contains($frontendBaseUrl, 'orderpilot.pk') && ! $isStaging);

        // Never allow localhost links in staging
        if ($isStaging) {
            if (empty($frontendBaseUrl) || str_contains($frontendBaseUrl, 'localhost') || str_contains($frontendBaseUrl, '127.0.0.1')) {
                return 'https://staging.orderpilot.pk';
            }

            return rtrim($frontendBaseUrl, '/');
        }

        // Never allow localhost links in production
        if ($isProduction) {
            if (empty($frontendBaseUrl) || str_contains($frontendBaseUrl, 'localhost') || str_contains($frontendBaseUrl, '127.0.0.1')) {
                return 'https://app.orderpilot.pk';
            }

            return rtrim($frontendBaseUrl, '/');
        }

        if (empty($frontendBaseUrl)) {
            $frontendBaseUrl = ! empty($appUrl)
                ? str_replace(['-api.orderpilot.pk', 'api.orderpilot.pk'], ['.orderpilot.pk', 'app.orderpilot.pk'], $appUrl)
                : 'https://app.orderpilot.pk';
        }

        return rtrim($frontendBaseUrl, '/');
    }

    /** A superadmin session: short, whatever "remember me" says. Used after the password (no 2FA yet) or the code. */
    public function superAdminSession(User $user, $business, bool $rememberMe): array
    {
        $token = $user->createToken('auth-token', ['*'], now()->addHours((int) config('security.superadmin.token_hours')))->plainTextToken;

        return [
            'user' => $user,
            'business' => $business,
            'token' => $token,
            'remember_me' => $rememberMe,
        ];
    }

    /**
     * The one place an email + password is checked (login and the pending-terms endpoints). An unknown email still pays for a password
     * hash check against a throwaway hash of the same cost, so an unknown email and a wrong password take the same time and give the same
     * answer (null).
     */
    public function verifyCredentials(string $email, string $password): ?User
    {
        $user = User::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();
        if (! $user) {
            Hash::check($password, self::dummyHash());

            return null;
        }

        return Hash::check($password, $user->password) ? $user : null;
    }

    /** A hash made once per process with the configured hasher, so checking it costs the same as checking a real password. */
    private static function dummyHash(): string
    {
        return self::$dummyHash ??= Hash::make('orderpilot-not-a-password');
    }

    private static ?string $dummyHash = null;

    /** @throws EmailVerificationRequiredException */
    public function assertEmailVerified(User $user): void
    {
        if ((bool) $user->email_verification_required && $user->email_verified_at === null) {
            throw new EmailVerificationRequiredException(
                'Your email address must be verified before accessing your account. Please check your inbox for the verification link.'
            );
        }
    }

    public function login(string $email, string $password, bool $rememberMe = true): ?array
    {
        $user = $this->verifyCredentials($email, $password);

        if (! $user) {
            return null;
        }

        $tokenExpiry = $rememberMe ? now()->addDays(7) : now()->addHours(24);

        // Superadmins can always authenticate into the platform
        if ($user->isSuperAdmin()) {
            $business = $user->businesses()->first();

            // With an authenticator set up, the password alone is not enough: no token until the code is right.
            if ($user->hasTwoFactorEnabled()) {
                return [
                    'user' => $user,
                    'business' => $business,
                    'token' => null,
                    'remember_me' => $rememberMe,
                    'two_factor_required' => true,
                ];
            }

            return $this->superAdminSession($user, $business, $rememberMe);
        }

        // Email verification required for new public signups before any token or workspace access
        $this->assertEmailVerified($user);

        // 1. First search for a fully active, approved, non-trial-expired business the user belongs to
        $activeBusiness = $user->businesses()
            ->wherePivot('is_active', true)
            ->where('businesses.is_active', true)
            ->where('businesses.approval_status', 'approved')
            ->get()
            ->first(fn ($b) => app(BusinessAccessPolicy::class)->canUseDashboard($b));

        // 2. If a valid active business exists, login succeeds immediately
        if ($activeBusiness) {
            $token = $user->createToken('auth-token', ['*'], $tokenExpiry)->plainTextToken;

            return [
                'user' => $user,
                'business' => $activeBusiness,
                'token' => $token,
                'remember_me' => $rememberMe,
            ];
        }

        // 3. If no active business is available, inspect user's businesses to throw specific status exceptions
        $allBusinesses = $user->businesses()->get();

        $pendingBizs = $allBusinesses->where('approval_status', 'pending');
        $pendingBiz = $pendingBizs->first();
        if ($pendingBiz) {
            // With several restaurants waiting, naming one would be wrong for the others (the owner picks which one to review below).
            throw new RegistrationPendingException(
                $pendingBizs->count() > 1
                    ? 'Your restaurant registrations are pending SuperAdmin approval. Your free trial will start once an administrator approves each account.'
                    : "Your account registration for '{$pendingBiz->name}' is pending SuperAdmin approval. Your free trial will start once an administrator approves your account."
            );
        }

        $rejectedBiz = $allBusinesses->firstWhere('approval_status', 'rejected');
        if ($rejectedBiz) {
            throw new RegistrationRejectedException(
                "Your account registration request for '{$rejectedBiz->name}' was rejected by administration."
            );
        }

        $supportEmail = app(PlatformSettingsService::class)->getSupportEmail();

        $expiredBiz = $allBusinesses->first(fn ($b) => $b->isTrialExpired() && ! app(BusinessAccessPolicy::class)->canUseDashboard($b) && ! app(BusinessAccessPolicy::class)->isPrepaid($b));
        if ($expiredBiz) {
            throw new TrialExpiredException(
                "Your free trial period for '{$expiredBiz->name}' has expired. Please contact support at {$supportEmail} to purchase a plan and activate your subscription."
            );
        }

        $suspendedBiz = $allBusinesses->firstWhere('is_active', false);
        if ($suspendedBiz) {
            $metadata = $suspendedBiz->metadata ?? [];
            if (is_string($metadata)) {
                $metadata = json_decode($metadata, true) ?? [];
            }

            $reason = $metadata['suspension_reason'] ?? null;
            $notes = $metadata['suspension_notes'] ?? null;

            $msg = "Your business '{$suspendedBiz->name}' has been suspended by administration.";
            if (! empty($reason)) {
                $msg .= " Reason: {$reason}.";
            }
            if (! empty($notes)) {
                $msg .= " Note: {$notes}.";
            }
            $msg .= " Please contact support at {$supportEmail} for assistance.";

            throw new BusinessSuspendedException($msg);
        }

        throw new BusinessSuspendedException(
            'Your account does not have access to any active business workspaces.'
        );
    }

    public function forgotPassword(string $email): array
    {
        $user = User::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();

        if (! $user) {
            // Return neutral response to prevent user enumeration. Pay for the same hash work a known account does, so the answer is
            // not distinguishable by time either.
            Hash::make(str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT));

            return [
                'success' => true,
                'message' => 'If your email is registered, you will receive password reset instructions.',
            ];
        }

        // Generate 6-digit reset code
        $resetCode = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);

        // Remove any legacy case-variant records that share the same lowercase email
        // but differ in literal casing from the user's stored email (e.g. an old
        // 'owner@x.com' record when $user->email is 'Owner@X.com'). Such rows won't
        // be caught by the upsert's conflict key and would leave ambiguous token rows.
        // Then upsert the canonical record atomically via a true SQL UPSERT statement
        // (INSERT … ON CONFLICT (email) DO UPDATE on PG/SQLite;
        //  INSERT … ON DUPLICATE KEY UPDATE on MySQL) — not a SELECT + UPDATE/INSERT.
        DB::transaction(function () use ($user, $resetCode) {
            DB::table('password_reset_tokens')
                ->whereRaw('LOWER(email) = ?', [strtolower($user->email)])
                ->where('email', '!=', $user->email)
                ->delete();

            DB::table('password_reset_tokens')->upsert(
                [['email' => $user->email, 'token' => Hash::make($resetCode), 'created_at' => now()]],
                ['email'],          // conflict key
                ['token', 'created_at']  // columns to overwrite on conflict
            );
        });

        // Send reset code via production email strictly to user's registered account email
        try {
            Mail::to($user->email)->queue(new ResetPasswordMail($resetCode, $user->name, $user->email));
        } catch (\Throwable $e) {
            Log::error('Failed to send password reset email', ['user_id' => $user->id, 'error' => get_class($e)]);
        }

        return [
            'success' => true,
            'message' => 'If your email is registered, you will receive password reset instructions.',
        ];
    }

    public function resetPassword(string $email, string $token, string $newPassword): bool
    {
        $rateLimitKey = 'reset-password-attempts:'.strtolower($email);

        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);
            throw new TooManyRequestsHttpException(
                $seconds,
                "Too many failed password reset attempts for this email. Please try again in {$seconds} seconds."
            );
        }

        $user = User::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();
        if (! $user) {
            Hash::check($token, self::dummyHash()); // same work as a real token check: unknown and known emails answer in the same time
            RateLimiter::hit($rateLimitKey, 900);

            return false;
        }

        $record = DB::table('password_reset_tokens')->whereRaw('LOWER(email) = ?', [strtolower($user->email)])->first();

        if (! $record) {
            Hash::check($token, self::dummyHash());
            RateLimiter::hit($rateLimitKey, 900); // 15 min lock

            return false;
        }

        // The reset code stops working after PASSWORD_RESET_CODE_MINUTES (the email quotes the same number).
        $createdAt = Carbon::parse($record->created_at);
        if ($createdAt->diffInMinutes(now()) > self::PASSWORD_RESET_CODE_MINUTES) {
            DB::table('password_reset_tokens')->whereRaw('LOWER(email) = ?', [strtolower($user->email)])->delete();
            RateLimiter::hit($rateLimitKey, 900);

            return false;
        }

        // Verify token match strictly via Hash::check to prevent raw DB hash reuse
        $isValidToken = Hash::check($token, $record->token);

        if (! $isValidToken) {
            RateLimiter::hit($rateLimitKey, 900);

            return false;
        }

        RateLimiter::clear($rateLimitKey);

        // Update password and revoke all existing tokens only for this resolved user
        $user->password = Hash::make($newPassword);
        $user->save();
        $user->tokens()->delete();
        app(\App\Domain\Notifications\SecurityNotifier::class)->passwordChanged($user);

        // Delete reset token
        DB::table('password_reset_tokens')->whereRaw('LOWER(email) = ?', [strtolower($user->email)])->delete();

        return true;
    }
}
