<?php

namespace App\Services;

use App\Domain\SubscriptionBilling\BusinessServiceAccessPolicy;
use App\Exceptions\BusinessSuspendedException;
use App\Exceptions\RegistrationPendingException;
use App\Exceptions\RegistrationRejectedException;
use App\Exceptions\TrialExpiredException;
use App\Mail\ResetPasswordMail;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\BusinessMember;
use App\Models\BusinessBillingContract;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use InvalidArgumentException;

class AuthService
{
    public function signup(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => Hash::make($data['password']),
            ]);

            // Create default business for user with pending approval
            $businessName = $data['business_name'] ?? ($data['name']."'s Business");
            $businessType = $data['business_type'] ?? 'restaurant';
            $requestedBillingModel = $data['requested_billing_model'] ?? BusinessBillingContract::MODEL_PAY_PER_ORDER;
            $requestedPlanVersionId = $data['requested_plan_version_id'] ?? null;
            if ($requestedBillingModel === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
                if ($requestedPlanVersionId === null) {
                    throw new InvalidArgumentException('MONTHLY_PLAN_SELECTION_REQUIRED');
                }
                $version = SubscriptionPlanVersion::query()
                    ->with('plan')
                    ->whereKey($requestedPlanVersionId)
                    ->where('effective_from', '<=', now())
                    ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>', now()))
                    ->whereHas('plan', fn ($query) => $query->where('is_active', true)->where('is_public', true))
                    ->first();
                if ($version === null) {
                    throw new InvalidArgumentException('MONTHLY_PLAN_SELECTION_INVALID');
                }
                if (strtoupper($version->currency) !== strtoupper((string) ($data['currency'] ?? 'PKR'))) {
                    throw new InvalidArgumentException('MONTHLY_PLAN_SELECTION_CURRENCY_MISMATCH');
                }
            } elseif ($requestedPlanVersionId !== null) {
                throw new InvalidArgumentException('MONTHLY_PLAN_SELECTION_UNEXPECTED');
            }
            $requestedPlan = $requestedBillingModel === BusinessBillingContract::MODEL_PAY_PER_ORDER
                ? strtolower($data['requested_plan'] ?? $data['plan'] ?? 'trial')
                // This legacy non-nullable column has no Monthly meaning. The structured
                // metadata below is the sole source of the selected Monthly plan version.
                : '';

            $defaultPlan = app(PlatformSettingsService::class)->getDefaultPlan();

            $business = Business::create([
                'name' => $businessName,
                'slug' => Str::slug($businessName).'-'.Str::random(5),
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
                    'subscription_billing_request' => $requestedBillingModel === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION
                        ? ['billing_model' => $requestedBillingModel, 'plan_version_id' => $requestedPlanVersionId]
                        : null,
                ],
            ]);

            // Assign user as owner
            BusinessMember::create([
                'business_id' => $business->id,
                'user_id' => $user->id,
                'role' => 'owner',
                'is_active' => true,
            ]);

            // Only create business hours if explicitly provided by user
            if (! empty($data['hours']) && is_array($data['hours'])) {
                foreach ($data['hours'] as $hourData) {
                    BusinessHour::create([
                        'business_id' => $business->id,
                        'day_of_week' => $hourData['day_of_week'],
                        'open_time' => $hourData['open_time'],
                        'close_time' => $hourData['close_time'],
                        'is_closed' => (bool) ($hourData['is_closed'] ?? false),
                    ]);
                }
            }

            return [
                'user' => $user,
                'business' => $business,
                'approval_pending' => true,
                'message' => 'Your account registration has been submitted successfully and is pending SuperAdmin approval. You will receive access once approved.',
            ];
        });
    }

    public function login(string $email, string $password, bool $rememberMe = true): ?array
    {
        $user = User::where('email', $email)->first();

        if (! $user || ! Hash::check($password, $user->password)) {
            return null;
        }

        $tokenExpiry = $rememberMe ? now()->addDays(7) : now()->addHours(24);

        // Superadmins can always authenticate into the platform
        if ($user->isSuperAdmin()) {
            $business = $user->businesses()->first();
            $token = $user->createToken('auth-token', ['*'], $tokenExpiry)->plainTextToken;

            return [
                'user' => $user,
                'business' => $business,
                'token' => $token,
                'remember_me' => $rememberMe,
            ];
        }

        // 1. First search for a fully active, approved, non-trial-expired business the user belongs to
        $activeBusiness = $user->businesses()
            ->wherePivot('is_active', true)
            ->where('businesses.is_active', true)
            ->where('businesses.approval_status', 'approved')
            ->get()
            ->first(fn ($b) => ! $b->isTrialExpired() || app(BusinessServiceAccessPolicy::class)->usesMonthlyLifecycle($b));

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

        $pendingBiz = $allBusinesses->firstWhere('approval_status', 'pending');
        if ($pendingBiz) {
            $metadata = $pendingBiz->metadata ?? [];
            if (is_string($metadata)) {
                $metadata = json_decode($metadata, true) ?? [];
            }
            $isMonthlyRequest = ($metadata['subscription_billing_request']['billing_model'] ?? null) === 'monthly_subscription';
            $trialDescription = $isMonthlyRequest ? '14-day Monthly trial' : '3-day trial';

            throw new RegistrationPendingException(
                "Your account registration for '{$pendingBiz->name}' is pending SuperAdmin approval. Your {$trialDescription} will start once an administrator approves your account."
            );
        }

        $rejectedBiz = $allBusinesses->firstWhere('approval_status', 'rejected');
        if ($rejectedBiz) {
            throw new RegistrationRejectedException(
                "Your account registration request for '{$rejectedBiz->name}' was rejected by administration."
            );
        }

        $supportEmail = app(PlatformSettingsService::class)->getSupportEmail();

        $expiredBiz = $allBusinesses->first(fn ($b) => $b->isTrialExpired() && ! app(BusinessServiceAccessPolicy::class)->usesMonthlyLifecycle($b));
        if ($expiredBiz) {
            throw new TrialExpiredException(
                "Your 3-day trial period for '{$expiredBiz->name}' has expired. Please contact support at {$supportEmail} to purchase a plan and activate your subscription."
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
        $user = User::where('email', $email)->first();

        if (! $user) {
            // Return neutral response to prevent user enumeration
            return [
                'success' => true,
                'message' => 'If your email is registered, you will receive password reset instructions.',
            ];
        }

        // Generate 6-digit reset code
        $resetCode = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            [
                'token' => Hash::make($resetCode),
                'created_at' => now(),
            ]
        );

        // Send reset code via production email
        try {
            Mail::to($email)->send(new ResetPasswordMail($resetCode, $user->name, $email));
        } catch (\Throwable $e) {
            Log::error("Failed to send password reset email to {$email}: ".$e->getMessage());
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

        $record = DB::table('password_reset_tokens')->where('email', $email)->first();

        if (! $record) {
            RateLimiter::hit($rateLimitKey, 900); // 15 min lock

            return false;
        }

        // Token expiry after 15 minutes (hardened from 60 mins)
        $createdAt = Carbon::parse($record->created_at);
        if ($createdAt->diffInMinutes(now()) > 15) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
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

        $user = User::where('email', $email)->first();
        if (! $user) {
            return false;
        }

        // Update password and revoke all existing tokens
        $user->password = Hash::make($newPassword);
        $user->save();
        $user->tokens()->delete();

        // Delete reset token
        DB::table('password_reset_tokens')->where('email', $email)->delete();

        return true;
    }
}
