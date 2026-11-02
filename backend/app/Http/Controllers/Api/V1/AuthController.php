<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\SubscriptionBilling\BusinessServiceAccessPolicy;
use App\Exceptions\BusinessSuspendedException;
use App\Exceptions\EmailVerificationRequiredException;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\User;
use App\Models\BusinessBillingContract;
use App\Services\AuthService;
use App\Services\PlatformSettingsService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use LogicException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly PlatformSettingsService $platformSettingsService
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
            'requested_billing_model' => ['nullable', 'string', Rule::in(BusinessBillingContract::BILLING_MODELS)],
            'requested_plan_version_id' => ['nullable', 'uuid'],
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

        try {
            $result = $this->authService->signup($validated);
        } catch (\Illuminate\Database\QueryException $e) {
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
        } catch (InvalidArgumentException|LogicException $exception) {
            return ApiResponse::error($exception->getMessage(), 'The selected subscription billing plan is not currently available.', 422);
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

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'remember_me' => 'nullable|boolean',
        ]);

        $rememberMe = filter_var($validated['remember_me'] ?? true, FILTER_VALIDATE_BOOLEAN);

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
            return ApiResponse::error(
                'INVALID_CREDENTIALS',
                'Invalid email or password.',
                401
            );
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
            'business' => $result['business'] ? [
                'id' => $result['business']->id,
                'name' => $result['business']->name,
                'type' => $result['business']->type->value,
                'currency' => $result['business']->currency,
                'timezone' => $result['business']->timezone,
                'features' => [
                    'broadcast' => $result['business']->hasFeature('broadcast'),
                    'analytics' => $result['business']->hasFeature('analytics'),
                    'ai_bot' => $result['business']->hasFeature('ai_bot'),
                    'baileys_gateway' => $result['business']->hasFeature('baileys_gateway'),
                    'meta_cloud_api' => $result['business']->hasFeature('meta_cloud_api'),
                    'whatsapp_gateway' => $result['business']->hasFeature('baileys_gateway') || $result['business']->hasFeature('meta_cloud_api'),
                ],
            ] : null,
            'token' => $result['token'],
        ]);

        if (! empty($result['token'])) {
            $cookieMinutes = $rememberMe ? 60 * 24 * 7 : 0;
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

        $businesses = $user->businesses()
            ->wherePivot('is_active', true)
            ->where('businesses.is_active', true)
            ->where('businesses.approval_status', 'approved')
            ->get()
            ->filter(fn ($b) => ! $b->isTrialExpired() || $user->isSuperAdmin() || app(BusinessServiceAccessPolicy::class)->usesMonthlyLifecycle($b))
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
            ],
            'businesses' => $businesses->map(fn ($b) => [
                'id' => $b->id,
                'name' => $b->name,
                'type' => $b->type->value,
                'role' => $b->pivot?->role ?? 'owner',
                'is_active' => (bool) $b->is_active,
                'currency' => $b->currency,
                'features' => [
                    'broadcast' => $b->hasFeature('broadcast'),
                    'analytics' => $b->hasFeature('analytics'),
                    'ai_bot' => $b->hasFeature('ai_bot'),
                    'baileys_gateway' => $b->hasFeature('baileys_gateway'),
                    'meta_cloud_api' => $b->hasFeature('meta_cloud_api'),
                    'whatsapp_gateway' => $b->hasFeature('baileys_gateway') || $b->hasFeature('meta_cloud_api'),
                ],
            ]),
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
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

        return ApiResponse::success([
            'verified' => true,
            'message' => 'Email verified successfully! You can now log in once your account is approved.',
        ]);
    }

    public function resendVerificationEmail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email|max:255',
        ]);

        $email = strtolower(trim($validated['email']));
        $ip = $request->ip() ?? '127.0.0.1';

        $emailKey = 'resend_verification_email:' . sha1($email);
        $ipKey = 'resend_verification_ip:' . $ip;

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
                    'error' => $e->getMessage(),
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
            return '+' . $clean;
        }

        if (preg_match('/^03\d{9}$/', $clean)) {
            return '+92' . substr($clean, 1);
        }

        if (preg_match('/^3\d{9}$/', $clean)) {
            return '+92' . $clean;
        }

        return null;
    }
}
