<?php

namespace App\Http\Controllers\Api\V1;

use App\Rules\PhoneNumberLike;
use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\Services\RestaurantRbacService;
use App\Enums\BusinessMemberRole;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequirePremiumFeature;
use App\Services\BusinessLogoService;
use App\Services\WorkspaceService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkspaceController extends Controller
{
    public function __construct(
        private readonly WorkspaceService $workspaceService
    ) {}

    public function show(Request $request): JsonResponse
    {
        $workspace = $this->workspaceService->getCurrentWorkspace($request->user());

        return ApiResponse::success($workspace);
    }

    public function update(Request $request): JsonResponse
    {
        // The assistant's custom instructions belong to the paid Knowledge feature. Refuse the whole request up front, so a mixed
        // request never half-applies; every other setting needed to run the restaurant stays editable.
        if ($request->has('ai_instructions') && ! $request->user()?->isSuperAdmin()) {
            $business = CurrentBusinessResolver::get();
            $denial = $business ? app(BusinessAccessPolicy::class)->premiumFeatureDenial($business, 'knowledge_faqs') : null;
            if ($denial !== null) {
                return RequirePremiumFeature::refusal($denial);
            }
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'phone' => ['nullable', 'string', 'max:30', new PhoneNumberLike],
            'whatsapp_phone' => ['nullable', 'string', 'max:30', new PhoneNumberLike],
            'email' => 'nullable|email|max:255',
            'description' => 'nullable|string',
            'opening_time' => [
                'nullable',
                'string',
                'max:10',
                'required_with:closing_time',
                function ($attribute, $value, $fail) {
                    if (filled($value) && WorkspaceService::normalizeClockTime($value) === null) {
                        $fail('Enter the opening time as a valid time, for example 09:30.');
                    }
                },
            ],
            'closing_time' => [
                'nullable',
                'string',
                'max:10',
                'required_with:opening_time',
                function ($attribute, $value, $fail) use ($request) {
                    if (! filled($value)) {
                        return;
                    }
                    $closing = WorkspaceService::normalizeClockTime($value);
                    if ($closing === null) {
                        $fail('Enter the closing time as a valid time, for example 23:00.');
                    } elseif ($closing === WorkspaceService::normalizeClockTime($request->input('opening_time'))) {
                        $fail('Closing time must be different from the opening time.');
                    }
                },
            ],
            'currency' => [
                'sometimes',
                'string',
                'size:3',
                function ($attribute, $value, $fail) {
                    $allowed = ['PKR', 'AED', 'USD', 'EUR', 'GBP', 'SAR', 'CAD', 'AUD', 'INR'];
                    if (! in_array(strtoupper((string) $value), $allowed, true)) {
                        $fail('The selected currency is invalid.');
                    }
                },
            ],
            'timezone' => [
                'sometimes',
                'string',
                'max:100',
                function ($attribute, $value, $fail) {
                    if (! in_array($value, \DateTimeZone::listIdentifiers(), true)) {
                        $fail('The selected timezone is invalid.');
                    }
                },
            ],
            'prep_time_minutes' => 'sometimes|integer|min:1|max:480',
            'prep_time' => 'sometimes|integer|min:1|max:480',
            'delivery_enabled' => 'sometimes|boolean',
            'takeaway_enabled' => 'sometimes|boolean',
            'dine_in_enabled' => 'sometimes|boolean',
            'address' => 'sometimes|nullable|string',
            'city' => 'sometimes|nullable|string',
            'area' => 'sometimes|nullable|string',
            'delivery_fee' => 'sometimes|nullable|numeric|min:0',
            'min_order' => 'sometimes|nullable|numeric|min:0',
            'payment_methods' => 'sometimes|array',
            'payment_settings' => 'sometimes|array',
            'payment_settings.cod_enabled' => 'sometimes|boolean',
            'payment_settings.web_online_payments_enabled' => 'sometimes|boolean',
            'payment_settings.jazzcash' => 'sometimes|array',
            'payment_settings.jazzcash.enabled' => 'sometimes|boolean',
            'payment_settings.jazzcash.account_title' => 'nullable|string|max:255',
            'payment_settings.jazzcash.account_number' => 'nullable|string|max:50',
            'payment_settings.easypaisa' => 'sometimes|array',
            'payment_settings.easypaisa.enabled' => 'sometimes|boolean',
            'payment_settings.easypaisa.account_title' => 'nullable|string|max:255',
            'payment_settings.easypaisa.account_number' => 'nullable|string|max:50',
            'payment_settings.bank_transfer' => 'sometimes|array',
            'payment_settings.bank_transfer.enabled' => 'sometimes|boolean',
            'payment_settings.bank_transfer.bank_name' => 'nullable|string|max:255',
            'payment_settings.bank_transfer.account_title' => 'nullable|string|max:255',
            'payment_settings.bank_transfer.account_number' => 'nullable|string|max:50',
            'payment_settings.bank_transfer.iban' => 'nullable|string|max:50',
            'payment_settings.instructions' => 'nullable|string',
            'payment_settings.default_payment_method' => 'nullable|string|in:cod,jazzcash,easypaisa,bank_transfer',
            'ai_instructions' => 'sometimes|nullable|string|max:2000',
            'delivery_zones' => 'sometimes|array|max:50',
            'delivery_zones.*.id' => 'sometimes|nullable|string|max:100',
            'delivery_zones.*.name' => 'required_with:delivery_zones|string|max:100',
            'delivery_zones.*.fee' => 'required_with:delivery_zones|numeric|min:0',
            'delivery_zones.*.min_order' => 'sometimes|nullable|numeric|min:0',
            'delivery_zones.*.keywords' => 'sometimes|array|max:50',
            'delivery_zones.*.keywords.*' => 'string|max:50',
            'ai_reply_style' => 'sometimes|string|in:professional,friendly,casual,enthusiastic',
            'ai_response_length' => 'sometimes|string|in:short,balanced',
            'ai_languages' => 'sometimes|array',
            'ai_languages.english' => 'sometimes|boolean',
            'ai_languages.urdu' => 'sometimes|boolean',
            'ai_languages.romanUrdu' => 'sometimes|boolean',
            'ai_languages.roman_urdu' => 'sometimes|boolean',
            'ai_languages.sindhi' => 'sometimes|boolean',
            'ai_active' => 'sometimes|boolean',
            'allow_human_takeover' => 'sometimes|boolean',
            'ai_only_during_open_hours' => 'sometimes|boolean',
            'fallback_message' => 'sometimes|nullable|string',
            'voice_note_message' => 'sometimes|nullable|string|max:500',
            'logo_url' => 'sometimes|nullable|string',
            'hours' => ['sometimes', 'array', 'max:7', function ($attribute, $value, $fail) {
                // A full week with every day closed would make the restaurant closed forever (orders refused).
                if (is_array($value) && count($value) === 7 && collect($value)->every(fn ($day) => ! empty($day['is_closed']))) {
                    $fail('At least one day must be open.');
                }
            }],
            'hours.*.day_of_week' => 'required_with:hours|integer|between:0,6|distinct',
            'hours.*.open_time' => 'required_with:hours|date_format:H:i,H:i:s',
            'hours.*.close_time' => 'required_with:hours|date_format:H:i,H:i:s',
            'hours.*.is_closed' => 'required_with:hours|boolean',
        ]);

        if ($request->has('ai_languages')) {
            $langs = $request->input('ai_languages');
            if (! is_array($langs)) {
                return ApiResponse::error('VALIDATION_ERROR', 'ai_languages must be an array.', 422);
            }

            // Detect conflicting values for romanUrdu and roman_urdu
            if (array_key_exists('romanUrdu', $langs) && array_key_exists('roman_urdu', $langs)) {
                $val1 = filter_var($langs['romanUrdu'], FILTER_VALIDATE_BOOLEAN);
                $val2 = filter_var($langs['roman_urdu'], FILTER_VALIDATE_BOOLEAN);
                if ($val1 !== $val2) {
                    return ApiResponse::error('VALIDATION_ERROR', 'Conflicting values for romanUrdu and roman_urdu.', 422);
                }
            }

            // Check raw input for unsupported keys before canonicalization
            $rawAllowedKeys = ['english', 'urdu', 'romanUrdu', 'roman_urdu', 'sindhi'];
            foreach (array_keys($langs) as $key) {
                if (! in_array($key, $rawAllowedKeys, true)) {
                    return ApiResponse::error('VALIDATION_ERROR', "Unsupported language key '{$key}'.", 422);
                }
            }

            // Canonicalize keys to standard 'romanUrdu'
            $canonicalLangs = [];
            foreach ($langs as $k => $v) {
                $keyStr = (string) $k;
                $normKey = strtolower($keyStr) === 'roman_urdu' ? 'romanUrdu' : $keyStr;
                $canonicalLangs[$normKey] = filter_var($v, FILTER_VALIDATE_BOOLEAN);
            }

            $hasOneEnabled = false;
            foreach ($canonicalLangs as $enabled) {
                if ($enabled === true) {
                    $hasOneEnabled = true;
                    break;
                }
            }

            if (! $hasOneEnabled) {
                return ApiResponse::error('VALIDATION_ERROR', 'At least one communication language must be enabled.', 422);
            }

            $validated['ai_languages'] = $canonicalLangs;
        }

        $business = CurrentBusinessResolver::get();

        $user = $request->user();
        $member = $request->attributes->get('business_member');
        $userRole = ($user && $user->isSuperAdmin())
            ? 'owner'
            : ($member?->role instanceof BusinessMemberRole ? $member->role->value : (string) ($member?->role ?? 'operator'));

        $fieldError = RestaurantRbacService::validateWorkspaceUpdateFields($userRole, array_keys($validated));
        if ($fieldError !== null) {
            return ApiResponse::error('FORBIDDEN_ACTION', $fieldError, 403);
        }

        $this->workspaceService->updateWorkspace($business, $validated);
        $updatedWorkspace = $this->workspaceService->getCurrentWorkspace($request->user());

        return ApiResponse::success($updatedWorkspace);
    }

    public function uploadLogo(Request $request): JsonResponse
    {
        $request->validate([
            'logo' => [
                'required',
                'file',
                'image',
                'mimes:png,jpg,jpeg,webp,svg',
                'max:2048', // 2 MB
            ],
        ], [
            'logo.required' => 'Please select a logo to upload.',
            'logo.image' => 'The file must be an image.',
            'logo.mimes' => 'Supported formats are PNG, JPG, JPEG, WEBP, and SVG.',
            'logo.max' => 'Logo size must not exceed 2 MB.',
        ]);

        $business = CurrentBusinessResolver::get();
        // Kept in our storage (not the server's own disk, which is wiped on deploy) and served from one stable address.
        $logoUrl = app(BusinessLogoService::class)->store($business, $request->file('logo'));
        $this->workspaceService->updateWorkspace($business->refresh(), ['logo_url' => $logoUrl]);
        $updatedWorkspace = $this->workspaceService->getCurrentWorkspace($request->user());

        return ApiResponse::success([
            'logo_url' => $logoUrl,
            'workspace' => $updatedWorkspace,
        ]);
    }
}
