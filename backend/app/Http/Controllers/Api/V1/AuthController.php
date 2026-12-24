<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Business\Services\BusinessApprovalService;
use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\Onboarding\OnboardingException;
use App\Domain\CommercialBilling\Onboarding\SignupPlanConsentService;
use App\Domain\CommercialBilling\Onboarding\SignupTermsReconsentService;
use App\Exceptions\BusinessSuspendedException;
use App\Exceptions\EmailVerificationRequiredException;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Services\AuthService;
use App\Services\PlatformSettingsService;
use App\Services\SuperAdminTwoFactorService;
use App\Support\ApiResponse;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly PlatformSettingsService $platformSettingsService,
        private readonly SuperAdminTwoFactorService $twoFactor
    ) {}

    public function signup(Request $request): JsonResponse
    {
        if (! $this->platformSettingsService->isPublicSignupAllowed()) {
            return ApiResponse::error(
                'PUBLIC_SIGNUPS_DISABLED',
                'Public registration is currently disabled. Please contact support.',
                403
            );
        }

        $type = $request->input('business_type');
        $isRestaurant = empty($type) || $type === 'restaurant';
        $rawPhone = $request->input('phone');

        if ($isRestaurant) {
            $normalizedPhone = $this->normalizePakistaniPhone(is_string($rawPhone) ? $rawPhone : null);
            if ($normalizedPhone === null) {
                $request->merge(['phone' => is_string($rawPhone) ? trim($rawPhone) : null]);
            } else {
                $request->merge(['phone' => $normalizedPhone]);
            }
        } else {
            if (! is_null($rawPhone) && trim((string) $rawPhone) !== '') {
                $normalizedPhone = $this->normalizePakistaniPhone((string) $rawPhone);
                if ($normalizedPhone === null) {
                    $request->merge(['phone' => trim((string) $rawPhone)]);
                } else {
                    $request->merge(['phone' => $normalizedPhone]);
                }
            } else {
                $request->merge(['phone' => null]);
            }
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => [
                'required',
                'email',
                'max:255',
                'unique:users,email',
                function ($attribute, $value, $fail) {
                    if ($value && User::whereRaw('LOWER(email) = ?', [strtolower(trim($value))])->exists()) {
                        $fail('This email address is already registered. Please log in or use another email.');
                    }
                },
            ],
            'password' => ['required', 'string', Password::min(8)->mixedCase()->numbers()->symbols()],
            'phone' => [
                'nullable',
                Rule::requiredIf(function () use ($request) {
                    $type = $request->input('business_type');

                    return empty($type) || $type === 'restaurant';
                }),
                'string',
                'regex:/^\+923\d{9}$/',
                Rule::unique('users', 'phone'),
            ],
            'business_type' => ['nullable', 'string', Rule::in(['restaurant', 'salon', 'ecommerce', 'clinic', 'agency', 'other'])],
            'business_name' => [
                Rule::requiredIf(function () use ($request) {
                    $type = $request->input('business_type');

                    return empty($type) || $type === 'restaurant';
                }),
                'string',
                'max:255',
                function ($attribute, $value, $fail) use ($request) {
                    $type = $request->input('business_type');
                    $isRestaurant = empty($type) || $type === 'restaurant';
                    if ($isRestaurant && (is_null($value) || trim((string) $value) === '')) {
                        $fail('The business name field is required for restaurant registrations.');
                    }
                },
            ],
            'requested_plan' => 'nullable|string|max:50',
            'plan' => 'nullable|string|max:50',
            'currency' => [
                'nullable',
                'string',
                'size:3',
                function ($attribute, $value, $fail) {
                    if ($value !== null) {
                        $allowed = ['PKR', 'AED', 'USD', 'EUR', 'GBP', 'SAR', 'CAD', 'AUD', 'INR'];
                        if (! in_array(strtoupper((string) $value), $allowed, true)) {
                            $fail('The selected currency is invalid.');
                        }
                    }
                },
            ],
            'timezone' => [
                'nullable',
                'string',
                'max:100',
                function ($attribute, $value, $fail) {
                    if ($value !== null && ! in_array($value, \DateTimeZone::listIdentifiers(), true)) {
                        $fail('The selected timezone is invalid.');
                    }
                },
            ],
            'city' => 'nullable|string|max:100',
            'area' => 'nullable|string|max:100',
            'cuisine' => 'nullable|string|max:100',
            'prep_time' => 'nullable|integer|min:1|max:480',
            'delivery' => 'nullable|boolean',
            'takeaway' => 'nullable|boolean',
            'dine_in' => 'nullable|boolean',
            'address' => [
                'nullable',
                Rule::requiredIf(function () use ($request) {
                    $type = $request->input('business_type');

                    return empty($type) || $type === 'restaurant';
                }),
                'string',
                'max:500',
                function ($attribute, $value, $fail) use ($request) {
                    $type = $request->input('business_type');
                    $isRestaurant = empty($type) || $type === 'restaurant';
                    if ($isRestaurant && (is_null($value) || trim((string) $value) === '')) {
                        $fail('The address field is required for restaurant registrations.');
                    }
                },
            ],
            'hours' => ['nullable', 'array', 'max:7', function ($attribute, $value, $fail) {
                // A full week with every day closed would make the restaurant closed forever (orders refused).
                if (is_array($value) && count($value) === 7 && collect($value)->every(fn ($day) => ! empty($day['is_closed']))) {
                    $fail('At least one day must be open.');
                }
            }],
            'hours.*.day_of_week' => 'required_with:hours|integer|between:0,6|distinct',
            'hours.*.open_time' => 'required_with:hours|date_format:H:i,H:i:s',
            'hours.*.close_time' => 'required_with:hours|date_format:H:i,H:i:s',
            'hours.*.is_closed' => 'nullable|boolean',
        ], [
            'email.unique' => 'This email address is already registered. Please log in or use another email.',
            'phone.unique' => 'This WhatsApp phone number is already registered. Please log in or use another number.',
            'phone.required' => 'The WhatsApp phone number field is required for restaurant registrations.',
            'phone.regex' => 'Please enter a valid Pakistani WhatsApp mobile number (e.g. 0312 3456789).',
        ]);

        if (isset($validated['business_name']) && is_string($validated['business_name'])) {
            $validated['business_name'] = trim($validated['business_name']);
        }

        if (isset($validated['address']) && is_string($validated['address'])) {
            $validated['address'] = trim($validated['address']);
        }

        // Monthly onboarding (off by default): only while the rollout control is on does a plan choice and its pricing consent take part.
        // With the control off none of these fields is read, so the sign-up is exactly what it always was.
        $planConsents = app(SignupPlanConsentService::class);
        if ($planConsents->enabled() && $planConsents->requested($request->all())) {
            $validated['plan_choice'] = $request->only(['plan_slug', 'plan_version', 'price_minor', 'currency', 'pricing_consent', 'pricing_terms_version', 'commercial_model', 'payg_terms_version']);
            $validated['plan_choice_ip'] = $request->ip();
        }

        try {
            $result = $this->authService->signup($validated);
        } catch (OnboardingException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        } catch (QueryException $e) {
            $msg = strtolower($e->getMessage());
            $isUniqueViolation = str_contains($msg, 'unique') || in_array($e->getCode(), [23505, 1062, 19, '23505'], true);
            // Check only known email-constraint identifiers. Checking for 'email' anywhere
            // in $msg is unreliable: the INSERT SQL contains "email" as a column name, so
            // a phone or slug unique violation message also matches that generic string.
            $isEmailConstraint =
                str_contains($msg, 'users_email_lower_unique') ||     // our functional index (PG + SQLite)
                str_contains($msg, 'users_email_unique') ||            // standard named email index
                (bool) preg_match('/unique constraint failed:\s*users\.email\b/i', $e->getMessage()); // SQLite column format
            if ($isUniqueViolation && $isEmailConstraint) {
                return ApiResponse::error(
                    'VALIDATION_ERROR',
                    'This email address is already registered. Please log in or use another email.',
                    422,
                    ['email' => ['This email address is already registered. Please log in or use another email.']]
                );
            }
            throw $e;
        }

        if (! empty($result['approval_pending'])) {
            return ApiResponse::success([
                'user' => [
                    'id' => $result['user']->id,
                    'name' => $result['user']->name,
                    'email' => $result['user']->email,
                    'phone' => $result['user']->phone,
                ],
                'business' => [
                    'id' => $result['business']->id,
                    'name' => $result['business']->name,
                    'type' => $result['business']->type->value,
                    'currency' => $result['business']->currency,
                    'timezone' => $result['business']->timezone,
                ],
                'approval_pending' => true,
                'email_verification_required' => (bool) ($result['email_verification_required'] ?? false),
                'message' => $result['message'],
            ], [], 201);
        }

        $response = ApiResponse::success([
            'user' => [
                'id' => $result['user']->id,
                'name' => $result['user']->name,
                'email' => $result['user']->email,
                'phone' => $result['user']->phone,
                'avatar_url' => $result['user']->avatar_url,
                'is_superadmin' => (bool) $result['user']->is_superadmin,
            ],
            'business' => [
                'id' => $result['business']->id,
                'name' => $result['business']->name,
                'type' => $result['business']->type->value,
                'currency' => $result['business']->currency,
                'timezone' => $result['business']->timezone,
            ],
            'token' => $result['token'],
        ], [], 201);

        if (! empty($result['token'])) {
            $response->cookie(
                'orderpilot_token',
                $result['token'],
                60 * 24 * 7,
                '/',
                null,
                config('app.env') === 'production',
                true, // HttpOnly
                false,
                'Lax'
            );
        }

        return $response;
    }

    /**
     * Sign-up, step by step: whether the email (step 1) or the WhatsApp number (step 2) is already registered, checked with the same
     * rules as the sign-up itself, so the step says it at once instead of the last step. The sign-up already tells this, so nothing new
     * is disclosed; it has its own per-address limit (routes) and answers only for a well-formed value.
     */
    public function signupAvailability(Request $request): JsonResponse
    {
        if (! $this->platformSettingsService->isPublicSignupAllowed()) {
            return ApiResponse::error('PUBLIC_SIGNUPS_DISABLED', 'Public registration is currently disabled. Please contact support.', 403);
        }

        $validated = $request->validate([
            'email' => 'nullable|string|email|max:255',
            'phone' => 'nullable|string|max:30',
        ]);

        $result = [];
        if (! empty($validated['email'])) {
            $taken = User::whereRaw('LOWER(email) = ?', [strtolower(trim($validated['email']))])->exists();
            $result['email'] = $taken
                ? ['available' => false, 'message' => 'This email address is already registered. Please log in or use another email.']
                : ['available' => true];
        }
        if (! empty($validated['phone'])) {
            $phone = $this->normalizePakistaniPhone($validated['phone']);
            if ($phone === null) {
                $result['phone'] = ['available' => false, 'message' => 'Please enter a valid Pakistani WhatsApp mobile number (e.g. 0312 3456789).'];
            } else {
                $taken = User::where('phone', $phone)->exists();
                $result['phone'] = $taken
                    ? ['available' => false, 'message' => 'This WhatsApp phone number is already registered. Please log in or use another number.']
                    : ['available' => true];
            }
        }

        return ApiResponse::success($result);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'remember_me' => 'nullable|boolean',
        ]);

        $rememberMe = filter_var($validated['remember_me'] ?? true, FILTER_VALIDATE_BOOLEAN);

        // Guessing passwords pauses after a few misses. Keyed by email AND network address, so a stranger cannot
        // lock the real owner out by typing their email.
        $throttleKey = 'login:'.strtolower(trim($validated['email'])).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, (int) config('security.login.max_attempts'))) {
            return ApiResponse::error(
                'TOO_MANY_LOGIN_ATTEMPTS',
                'Too many sign-in attempts. Please wait '.ceil(RateLimiter::availableIn($throttleKey) / 60).' minute(s) and try again.',
                429
            );
        }

        try {
            $result = $this->authService->login($validated['email'], $validated['password'], $rememberMe);
        } catch (EmailVerificationRequiredException $e) {
            return ApiResponse::error(
                'EMAIL_VERIFICATION_REQUIRED',
                $e->getMessage(),
                403
            );
        } catch (BusinessSuspendedException $e) {
            return ApiResponse::error(
                'BUSINESS_SUSPENDED',
                $e->getMessage(),
                403
            );
        }

        if (! $result) {
            RateLimiter::hit($throttleKey, (int) config('security.login.lockout_seconds'));

            return ApiResponse::error(
                'INVALID_CREDENTIALS',
                'Invalid email or password.',
                401
            );
        }

        RateLimiter::clear($throttleKey);

        if (! empty($result['two_factor_required'])) {
            return ApiResponse::success([
                'two_factor_required' => true,
                'challenge' => $this->twoFactor->startChallenge($result['user'], $rememberMe),
            ]);
        }

        return $this->sessionResponse($result, $rememberMe);
    }

    /**
     * A restaurant waiting for approval cannot sign in, so the owner proves who they are with the sign-up email and password (the same
     * attempt limit as login) and sees whether updated terms need their acceptance. Owner role only; never returns the consent IP.
     */
    public function pendingTerms(Request $request): JsonResponse
    {
        [$business, $error] = $this->pendingOwnerBusiness($request);

        if ($error === null) {
            app(SignupTermsReconsentService::class)->auditTextChange($business);
        }

        return $error ?? ApiResponse::success(app(SignupTermsReconsentService::class)->view($business))->header('Cache-Control', 'no-store');
    }

    /** The owner accepts the terms they were shown (their fingerprint must match the terms in force now). Idempotent. */
    public function acceptPendingTerms(Request $request): JsonResponse
    {
        $request->validate(['fingerprint' => 'required|string|max:64', 'accept' => 'required|accepted']);
        [$business, $error, $user] = $this->pendingOwnerBusiness($request);
        if ($error !== null) {
            return $error;
        }
        try {
            $done = app(SignupTermsReconsentService::class)->accept((string) $business->id, (string) $request->input('fingerprint'), (string) $user->id, $request->ip());
        } catch (OnboardingException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }

        return ApiResponse::success($done + ['view' => app(SignupTermsReconsentService::class)->view($business->fresh())])->header('Cache-Control', 'no-store');
    }

    /** @return array{0: ?Business, 1: ?JsonResponse, 2: ?User} */
    private function pendingOwnerBusiness(Request $request): array
    {
        $v = $request->validate(['email' => 'required|email', 'password' => 'required|string', 'business_id' => 'nullable|uuid']);
        $key = 'login:'.strtolower(trim($v['email'])).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, (int) config('security.login.max_attempts'))) {
            return [null, ApiResponse::error('TOO_MANY_LOGIN_ATTEMPTS', 'Too many attempts. Please wait a few minutes and try again.', 429), null];
        }
        $user = $this->authService->verifyCredentials($v['email'], $v['password']);
        if (! $user) {
            RateLimiter::hit($key, (int) config('security.login.lockout_seconds'));

            return [null, ApiResponse::error('INVALID_CREDENTIALS', 'Invalid email or password.', 401), null];
        }
        // Same rule as sign-in: no consent (or any view of the terms) before the email is verified.
        try {
            $this->authService->assertEmailVerified($user);
        } catch (EmailVerificationRequiredException $e) {
            return [null, ApiResponse::error('EMAIL_VERIFICATION_REQUIRED', $e->getMessage(), 403), null];
        }
        // Only the tenant's own pending registrations; a business id from anywhere else is simply not found.
        $memberships = BusinessMember::withoutGlobalScopes()->where('user_id', $user->id)->where('is_active', true)
            ->whereIn('business_id', Business::withoutGlobalScopes()->where('approval_status', 'pending')->select('id'))
            ->when($v['business_id'] ?? null, fn ($q, $id) => $q->where('business_id', $id))->get();
        if ($memberships->isEmpty()) {
            return [null, ApiResponse::error('NOT_FOUND', 'There is no registration waiting for approval for this account.', 404), null];
        }
        $owned = $memberships->where('role', 'owner')->values();
        if ($owned->isEmpty()) {
            return [null, ApiResponse::error('OWNER_ONLY', 'Only the owner of the restaurant can review and accept its terms.', 403), null];
        }
        if ($owned->count() > 1) {
            // Never pick one silently: the owner chooses (listed only after the credentials were verified).
            $businesses = Business::withoutGlobalScopes()->whereIn('id', $owned->pluck('business_id'))->orderBy('name')->get(['id', 'name'])
                ->map(fn ($b) => ['id' => (string) $b->id, 'name' => (string) $b->name])->all();

            return [null, ApiResponse::error('BUSINESS_SELECTION_REQUIRED', 'More than one of your restaurants is waiting for approval. Choose which one.', 422, ['businesses' => $businesses]), null];
        }

        return [Business::withoutGlobalScopes()->findOrFail($owned->first()->business_id), null, $user];
    }

    /** Second step of a superadmin sign-in: the ticket from login plus a code (or a recovery code). */
    public function verifyTwoFactor(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge' => 'required|string|max:100',
            'code' => 'required|string|max:32',
        ]);

        $done = $this->twoFactor->completeChallenge($validated['challenge'], $validated['code']);
        if (! $done) {
            return ApiResponse::error('INVALID_TWO_FACTOR_CODE', 'That code is not right, or the sign-in expired. Start again if needed.', 401);
        }

        [$user, $rememberMe] = $done;
        $result = $this->authService->superAdminSession($user, $user->businesses()->first(), $rememberMe);

        return $this->sessionResponse($result, $rememberMe);
    }

    /** Signed-in superadmin starts setting up the authenticator: gets the secret and the address for the QR code. */
    public function twoFactorSetup(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isSuperAdmin()) {
            return ApiResponse::error('FORBIDDEN_SUPERADMIN', 'Access denied. Superadmin privileges required.', 403);
        }
        if ($user->hasTwoFactorEnabled()) {
            return ApiResponse::error('TWO_FACTOR_ALREADY_ENABLED', 'Two-factor sign-in is already on. Ask the platform owner to reset it if the device is lost.', 409);
        }

        return ApiResponse::success($this->twoFactor->beginSetup($user));
    }

    public function twoFactorEnable(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isSuperAdmin()) {
            return ApiResponse::error('FORBIDDEN_SUPERADMIN', 'Access denied. Superadmin privileges required.', 403);
        }

        $validated = $request->validate(['code' => 'required|string|max:16']);
        $codes = $this->twoFactor->confirmSetup($user, $validated['code']);
        if ($codes === null) {
            return ApiResponse::error('INVALID_TWO_FACTOR_CODE', 'That code is not right. Check the code in your authenticator app.', 422);
        }

        return ApiResponse::success(['recovery_codes' => $codes]);
    }

    /** @return array<string, array<string, mixed>> every visible catalog feature keyed by its key (`allowed`, `state`, `reason_code`, ...) */
    private function entitlementMap(\App\Models\Business $business): array
    {
        return array_map(fn (\App\Domain\CommercialBilling\Entitlements\Entitlement $e) => $e->toArray(), app(\App\Domain\CommercialBilling\Entitlements\EntitlementResolver::class)->visibleTo($business));
    }

    private function sessionResponse(array $result, bool $rememberMe): JsonResponse
    {
        $response = ApiResponse::success([
            'user' => [
                'id' => $result['user']->id,
                'name' => $result['user']->name,
                'email' => $result['user']->email,
                'phone' => $result['user']->phone,
                'avatar_url' => $result['user']->avatar_url,
                'is_superadmin' => (bool) $result['user']->is_superadmin,
            ],
            'business' => $result['business'] ? [
                'id' => $result['business']->id,
                'name' => $result['business']->name,
                'type' => $result['business']->type->value,
                'currency' => $result['business']->currency,
                'timezone' => $result['business']->timezone,
                'features' => [
                    'broadcast' => $result['business']->hasFeature('broadcast'),
                    'analytics' => app(BusinessAccessPolicy::class)->featureEnabled($result['business'], 'analytics'),
                    'knowledge_faqs' => app(BusinessAccessPolicy::class)->featureEnabled($result['business'], 'knowledge_faqs'),
                    'ai_bot' => $result['business']->hasFeature('ai_bot'),
                    'baileys_gateway' => $result['business']->hasFeature('baileys_gateway'),
                    'meta_cloud_api' => $result['business']->hasFeature('meta_cloud_api'),
                    'whatsapp_gateway' => $result['business']->hasFeature('baileys_gateway') || $result['business']->hasFeature('meta_cloud_api'),
                ],
                // The full canonical entitlement map (every catalog feature the restaurant may see), the same decisions the API enforces.
                'entitlements' => $this->entitlementMap($result['business']),
            ] : null,
            'token' => $result['token'],
        ]);

        if (! empty($result['token'])) {
            $cookieMinutes = $result['user']->isSuperAdmin()
                ? 60 * (int) config('security.superadmin.token_hours')
                : ($rememberMe ? 60 * 24 * 7 : 0);
            $response->cookie(
                'orderpilot_token',
                $result['token'],
                $cookieMinutes,
                '/',
                null,
                config('app.env') === 'production',
                true, // HttpOnly
                false,
                'Lax'
            );
        }

        return $response;
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->isSuperAdmin()) {
            $hasActiveBusiness = $user->businesses()
                ->wherePivot('is_active', true)
                ->where('businesses.is_active', true)
                ->exists();

            if (! $hasActiveBusiness) {
                $suspendedBusiness = $user->businesses()->where('businesses.is_active', false)->first();
                $metadata = $suspendedBusiness?->metadata ?? [];
                if (is_string($metadata)) {
                    $metadata = json_decode($metadata, true) ?? [];
                }
                $reason = $metadata['suspension_reason'] ?? null;
                $notes = $metadata['suspension_notes'] ?? null;

                $supportEmail = app(PlatformSettingsService::class)->getSupportEmail();

                $msg = 'Your business '.($suspendedBusiness ? "'{$suspendedBusiness->name}' " : '').'has been suspended by administration.';
                if (! empty($reason)) {
                    $msg .= " Reason: {$reason}.";
                }
                if (! empty($notes)) {
                    $msg .= " Note: {$notes}.";
                }
                $msg .= " Please contact support at {$supportEmail} for assistance.";

                return ApiResponse::error(
                    'BUSINESS_SUSPENDED',
                    $msg,
                    403
                );
            }
        }

        // One read snapshot for the whole response: every feature of every restaurant is resolved from lookups made once (not per feature).
        return \App\Domain\CommercialBilling\Entitlements\EntitlementSnapshot::run(function () use ($request, $user): JsonResponse {
            $businesses = $user->businesses()
                ->wherePivot('is_active', true)
                ->where('businesses.is_active', true)
                ->where('businesses.approval_status', 'approved')
                ->get()
                ->filter(fn ($b) => app(BusinessAccessPolicy::class)->canUseDashboard($b) || $user->isSuperAdmin())
                ->values();

            // If Super Admin specified an X-Business-Id or X-Workspace-Id header, include that target business
            $targetBusinessId = $request->header('X-Business-Id')
                ?? $request->header('X-Workspace-Id')
                ?? $request->query('business_id');

            if ($user->isSuperAdmin() && $targetBusinessId) {
                $targetBusiness = Business::find($targetBusinessId);
                if ($targetBusiness && ! $businesses->contains('id', $targetBusiness->id)) {
                    $businesses->prepend($targetBusiness);
                }
            }

            return ApiResponse::success([
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'avatar_url' => $user->avatar_url,
                    'is_superadmin' => (bool) $user->is_superadmin,
                    'two_factor_enabled' => $user->hasTwoFactorEnabled(),
                    'two_factor_setup_required' => $user->isSuperAdmin() && $this->twoFactor->required() && ! $user->hasTwoFactorEnabled(),
                ],
                'businesses' => $businesses->map(fn ($b) => [
                    'id' => $b->id,
                    'access' => app(BusinessAccessPolicy::class)->status($b),
                    'name' => $b->name,
                    'type' => $b->type->value,
                    'role' => $b->pivot?->role ?? 'owner',
                    'is_active' => (bool) $b->is_active,
                    'currency' => $b->currency,
                    'features' => [
                        'broadcast' => $b->hasFeature('broadcast'),
                        'analytics' => app(BusinessAccessPolicy::class)->featureEnabled($b, 'analytics'),
                        'knowledge_faqs' => app(BusinessAccessPolicy::class)->featureEnabled($b, 'knowledge_faqs'),
                        'ai_bot' => $b->hasFeature('ai_bot'),
                        'baileys_gateway' => $b->hasFeature('baileys_gateway'),
                        'meta_cloud_api' => $b->hasFeature('meta_cloud_api'),
                        'whatsapp_gateway' => $b->hasFeature('baileys_gateway') || $b->hasFeature('meta_cloud_api'),
                    ],
                    'entitlements' => $this->entitlementMap($b),
                ]),
            ]);
        });
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'phone' => ['nullable', 'string', 'max:30', Rule::unique('users', 'phone')->ignore($user->id)],
            'current_password' => 'required_with:new_password|string',
            'new_password' => ['nullable', 'string', Password::min(8)->mixedCase()->numbers()->symbols()],
        ]);

        if (! empty($validated['new_password'])) {
            if (! Hash::check($validated['current_password'], $user->password)) {
                return ApiResponse::error('INVALID_PASSWORD', 'Current password does not match.', 422);
            }
            $user->password = Hash::make($validated['new_password']);

            // Security: Revoke all other active sessions/tokens when password changes
            $currentToken = $user->currentAccessToken();
            if ($currentToken) {
                $user->tokens()->where('id', '!=', $currentToken->id)->delete();
            } else {
                $user->tokens()->delete();
            }
        }

        if (isset($validated['name'])) {
            $user->name = $validated['name'];
        }
        if (array_key_exists('phone', $validated)) {
            $user->phone = $validated['phone'];
        }

        $user->save();
        if (! empty($validated['new_password'])) {
            app(\App\Domain\Notifications\SecurityNotifier::class)->passwordChanged($user);
        }

        return ApiResponse::success([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'avatar_url' => $user->avatar_url,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = auth('sanctum')->user() ?? $request->user();
        if ($user) {
            $user->currentAccessToken()?->delete();
        }

        $cookie = cookie()->forget('orderpilot_token');

        return ApiResponse::success(['message' => 'Successfully logged out.'])->withCookie($cookie);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        $result = $this->authService->forgotPassword($validated['email']);

        return ApiResponse::success($result);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'token' => 'required|string',
            'password' => ['required', 'string', Password::min(8)->mixedCase()->numbers()->symbols()],
        ]);

        $success = $this->authService->resetPassword(
            $validated['email'],
            $validated['token'],
            $validated['password']
        );

        if (! $success) {
            return ApiResponse::error(
                'INVALID_RESET_TOKEN',
                'Invalid or expired password reset code.',
                422
            );
        }

        return ApiResponse::success(['message' => 'Password reset successfully. You can now log in with your new password.']);
    }

    /**
     * REGISTRATION_AUTO_APPROVE: approve the (pending) restaurants this user owns, through the same service a SuperAdmin uses.
     * Never throws: a business that cannot be approved stays pending for a SuperAdmin, and the failure is logged.
     */
    private function autoApprovePendingBusinesses(User $user): bool
    {
        $approved = false;
        $pending = Business::withoutGlobalScopes()
            ->where('approval_status', 'pending')
            ->whereIn('id', BusinessMember::withoutGlobalScopes()->where('user_id', $user->id)->where('role', 'owner')->select('business_id'))
            ->get();

        foreach ($pending as $business) {
            // Never approve over terms the customer has not accepted (a model or package change, or PAYG terms that moved).
            if (app(SignupTermsReconsentService::class)->required($business)) {
                continue;
            }
            try {
                app(BusinessApprovalService::class)->approve((string) $business->id, [], null);
                $approved = true;
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Auto-approval after e-mail verification did not approve the business', [
                    'business_id' => $business->id, 'error' => $e->getMessage(),
                ]);
            }
        }

        return $approved;
    }

    public function verifyEmail(Request $request, string $id, string $hash): JsonResponse
    {
        if ($request->has('expires') && ! $request->query->has('expires')) {
            $request->query->set('expires', (string) $request->input('expires'));
        }
        if ($request->has('signature') && ! $request->query->has('signature')) {
            $request->query->set('signature', (string) $request->input('signature'));
        }

        $expires = (int) ($request->query('expires') ?? $request->input('expires'));
        if ($expires && $expires < now()->getTimestamp()) {
            return ApiResponse::error(
                'EXPIRED_VERIFICATION_LINK',
                'This email verification link has expired. Please request a new verification link.',
                400
            );
        }

        if (! $request->hasValidSignature() && ! $request->hasValidRelativeSignature()) {
            return ApiResponse::error(
                'INVALID_VERIFICATION_LINK',
                'Invalid or corrupted verification link.',
                400
            );
        }

        $user = User::find($id);
        if (! $user || sha1($user->email) !== $hash) {
            return ApiResponse::error(
                'INVALID_VERIFICATION_LINK',
                'Invalid or corrupted verification link.',
                400
            );
        }

        if ($user->email_verified_at !== null) {
            return ApiResponse::error(
                'EMAIL_ALREADY_VERIFIED',
                'This email address has already been verified. You may proceed to log in.',
                400
            );
        }

        $user->email_verified_at = now();
        $user->save();

        $autoApproved = config('registration.auto_approve') ? $this->autoApprovePendingBusinesses($user) : false;

        return ApiResponse::success([
            'verified' => true,
            'auto_approved' => $autoApproved,
            'message' => $autoApproved
                ? 'Email verified successfully! Your account is approved and your free trial has started: you can log in now.'
                : 'Email verified successfully! You can now log in once your account is approved.',
        ]);
    }

    public function resendVerificationEmail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email|max:255',
        ]);

        $email = strtolower(trim($validated['email']));
        $ip = $request->ip() ?? '127.0.0.1';

        $emailKey = 'resend_verification_email:'.sha1($email);
        $ipKey = 'resend_verification_ip:'.$ip;

        if (RateLimiter::tooManyAttempts($emailKey, 3) || RateLimiter::tooManyAttempts($ipKey, 10)) {
            $seconds = max(RateLimiter::availableIn($emailKey), RateLimiter::availableIn($ipKey));

            return ApiResponse::error(
                'TOO_MANY_REQUESTS',
                "Too many verification requests. Please wait {$seconds} seconds before trying again.",
                429
            );
        }

        RateLimiter::hit($emailKey, 300); // 5 minutes decay
        RateLimiter::hit($ipKey, 300);

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

        // Account enumeration protection: return uniform generic response
        if ($user && (bool) $user->email_verification_required && $user->email_verified_at === null) {
            try {
                $this->authService->sendVerificationEmail($user);
            } catch (\Throwable $e) {
                Log::warning('Failed to resend verification email', [
                    'user_id' => $user->id,
                    'error' => get_class($e),
                ]);
            }
        }

        return ApiResponse::success([
            'message' => 'If an unverified account exists for this email, a verification link has been sent.',
        ]);
    }

    private function normalizePakistaniPhone(?string $val): ?string
    {
        if (is_null($val)) {
            return null;
        }

        $clean = preg_replace('/[\s\-]/', '', trim($val));
        if ($clean === '') {
            return null;
        }

        if (! preg_match('/^\+?\d+$/', $clean)) {
            return null;
        }

        if (preg_match('/^\+923\d{9}$/', $clean)) {
            return $clean;
        }

        if (preg_match('/^923\d{9}$/', $clean)) {
            return '+'.$clean;
        }

        if (preg_match('/^03\d{9}$/', $clean)) {
            return '+92'.substr($clean, 1);
        }

        if (preg_match('/^3\d{9}$/', $clean)) {
            return '+92'.$clean;
        }

        return null;
    }
}
