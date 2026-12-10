<?php

namespace App\Services;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Support\Str;

class WorkspaceService
{
    public function __construct(
        private readonly BusinessProfileService $profileService = new BusinessProfileService,
        private readonly BusinessOperatingHoursService $operatingHoursService = new BusinessOperatingHoursService
    ) {}

    /** The login email of the person who registered the restaurant (its earliest active owner), or null. */
    private function registeredEmail(Business $business): ?string
    {
        $owner = BusinessMember::query()
            ->where('business_id', $business->id)
            ->where('role', 'owner')
            ->where('is_active', true)
            ->orderBy('created_at')
            ->with('user:id,email')
            ->first();

        $email = $owner?->user?->email;

        return is_string($email) && $email !== '' ? $email : null;
    }

    public function getCurrentWorkspace(User $user): array
    {
        $business = CurrentBusinessResolver::get();

        $membership = $business->members()
            ->where('user_id', $user->id)
            ->first();

        $hours = $business->hours()
            ->orderBy('day_of_week')
            ->get();

        $whatsapp = $business->whatsappConnection;
        $metadata = $business->metadata ?? [];
        $profile = $this->profileService->resolve($business);
        $operatingStatus = $this->operatingHoursService->resolve($business);
        $paymentResolution = (new BusinessPaymentMethodService)->resolve($business);

        $paymentSettings = $metadata['payment_settings'] ?? null;
        $formattedPaymentSettings = null;
        if (is_array($paymentSettings)) {
            $formattedPaymentSettings = array_merge([
                'status' => $paymentResolution['status'],
                'cod_enabled' => ! empty($paymentSettings['cod_enabled']),
                'jazzcash' => $paymentSettings['jazzcash'] ?? ['enabled' => false, 'account_title' => '', 'account_number' => ''],
                'easypaisa' => $paymentSettings['easypaisa'] ?? ['enabled' => false, 'account_title' => '', 'account_number' => ''],
                'bank_transfer' => $paymentSettings['bank_transfer'] ?? ['enabled' => false, 'bank_name' => '', 'account_title' => '', 'account_number' => '', 'iban' => ''],
                'instructions' => $paymentSettings['instructions'] ?? '',
                'default_payment_method' => $paymentResolution['default_payment_method'],
            ], $paymentSettings);
            $formattedPaymentSettings['status'] = $paymentResolution['status'];
            // Cash on delivery is always on while the restaurant offers home delivery.
            $formattedPaymentSettings['cod_enabled'] = BusinessPaymentMethodService::codIsOn($business);
            // Web storefront switch for digital payments: absent means on.
            $formattedPaymentSettings['web_online_payments_enabled'] = BusinessPaymentMethodService::webOnlinePaymentsEnabled($business);
            // Receipts are no longer a setting (digital payments always need one); never echo a stale value.
            unset($formattedPaymentSettings['receipt_required']);
        } else {
            $formattedPaymentSettings = [
                'status' => $paymentResolution['status'],
                'cod_enabled' => BusinessPaymentMethodService::codIsOn($business),
                'web_online_payments_enabled' => true,
                'jazzcash' => ['enabled' => false, 'account_title' => '', 'account_number' => ''],
                'easypaisa' => ['enabled' => false, 'account_title' => '', 'account_number' => ''],
                'bank_transfer' => ['enabled' => false, 'bank_name' => '', 'account_title' => '', 'account_number' => '', 'iban' => ''],
                'instructions' => '',
                'default_payment_method' => null,
            ];
        }

        $aiRequestedActive = $business->aiRequestedActive(); // the bot's own switch rule (Business::isAiEnabled())
        $aiEntitled = $business->hasFeature('ai_bot');
        $aiEffectiveEnabled = $business->isAiEnabled();

        // Phase 6: one canonical entitlement decision. PAYG restaurants have no plan: their AI is core, and after the trial
        // only the wallet admission floor pauses NEW paid AI orders, which is reported as such (never as a plan problem).
        $resolver = app(EntitlementResolver::class);
        $payg = $resolver->isPaygCohort($business);
        $entitlements = $resolver->forBusiness($business);
        // Phase 8: the one explanation of the effective AI state (shared with /billing/summary). Same codes as before, except that
        // a PAYG restaurant whose pricing cannot be read now says PRICING_UNAVAILABLE instead of asking for a top-up.
        $aiDisabledReason = app(\App\Domain\CommercialBilling\Access\AiOrderStatusResolver::class)->resolve($business)['reason_code'];

        return [
            'id' => $business->id,
            'name' => $business->name,
            'slug' => $business->slug,
            'plan' => $payg ? 'payg' : $business->plan,
            'billing_model' => $payg ? 'payg' : (app(\App\Domain\CommercialBilling\Access\BusinessAccessPolicy::class)->isMonthly($business) ? 'monthly_subscription' : 'legacy_weekly'),
            'vertical' => $profile['vertical'],
            'business_type' => $profile['vertical'],
            'phone' => $profile['phone'],
            'whatsapp_phone' => $profile['whatsapp_phone'],
            // Shown (read-only) in the owner's dashboard. A restaurant that never set a business email shows the email it
            // registered with. Only here: the shared profile, which the AI assistant reads, never gets the login email.
            'email' => $profile['email'] ?? $this->registeredEmail($business),
            'description' => $profile['description'],
            'opening_time' => $operatingStatus['today_open_time'] ?? null,
            'closing_time' => $operatingStatus['today_close_time'] ?? null,
            // Same times as HH:MM, the only format <input type="time"> accepts.
            'opening_time_24h' => self::normalizeClockTime($operatingStatus['today_open_time'] ?? null, 'H:i'),
            'closing_time_24h' => self::normalizeClockTime($operatingStatus['today_close_time'] ?? null, 'H:i'),
            'currency' => $profile['currency'],
            'timezone' => $profile['timezone'],
            'prep_time_minutes' => isset($metadata['prep_time_minutes'])
                ? (int) $metadata['prep_time_minutes']
                : (isset($metadata['prep_time']) ? (int) $metadata['prep_time'] : 20),
            'delivery_enabled' => array_key_exists('delivery_enabled', $metadata)
                ? (bool) $metadata['delivery_enabled']
                : true,
            'takeaway_enabled' => array_key_exists('takeaway_enabled', $metadata)
                ? (bool) $metadata['takeaway_enabled']
                : true,
            'dine_in_enabled' => array_key_exists('dine_in_enabled', $metadata)
                ? (bool) $metadata['dine_in_enabled']
                : true,
            'logo_url' => $profile['logo_url'],
            'tagline' => $profile['tagline'],
            'capabilities' => $business->capabilities(),
            'features' => [
                'broadcast' => $business->hasFeature('broadcast'),
                'analytics' => app(\App\Domain\CommercialBilling\Access\BusinessAccessPolicy::class)->featureEnabled($business, 'analytics'),
                'knowledge_faqs' => app(\App\Domain\CommercialBilling\Access\BusinessAccessPolicy::class)->featureEnabled($business, 'knowledge_faqs'),
                'ai_bot' => $aiEntitled,
                'baileys_gateway' => $business->hasFeature('baileys_gateway'),
                'meta_cloud_api' => $business->hasFeature('meta_cloud_api'),
                'whatsapp_gateway' => $business->hasFeature('baileys_gateway') || $business->hasFeature('meta_cloud_api') || $business->hasFeature('whatsapp_gateway'),
                'catalog_sync' => $business->hasFeature('catalog_sync'),
                'order_placement' => $business->hasFeature('order_placement'),
                'voice_ordering' => $business->hasFeature('voice_ordering'),
                'table_ordering' => $entitlements['table_ordering']->allowed(),
            ],
            // The same decisions with their state (core / trial / paid_addon / not_purchased / administratively_denied / unavailable).
            'entitlements' => array_map(fn ($e) => $e->toArray(), $resolver->visibleTo($business)),
            // Phase 7: the commercial access dimension (healthy / grace / paused); display only, enforced in Laravel.
            'commercial_access' => app(\App\Domain\CommercialBilling\Access\CommercialAccessLifecycle::class)->decide($business)->toOwnerArray(),
            'role' => $membership?->role->value ?? 'operator',
            'whatsapp_status' => $whatsapp?->status ?? 'disconnected',
            'address' => $profile['address'],
            'city' => $profile['city'],
            'area' => $profile['area'],
            'delivery_fee' => $profile['delivery_fee'],
            'min_order' => $profile['min_order'],
            'payment_methods' => $paymentResolution['methods'],
            'payment_settings' => $formattedPaymentSettings,
            'ai_instructions' => $metadata['ai_instructions'] ?? null,
            'delivery_zones' => $profile['delivery_zones'],
            'ai_reply_style' => $metadata['ai_reply_style'] ?? 'friendly',
            'ai_response_length' => $metadata['ai_response_length'] ?? 'balanced',
            'ai_languages' => $metadata['ai_languages'] ?? ['english' => true, 'urdu' => false, 'romanUrdu' => true, 'sindhi' => true],
            'ai_active' => $aiRequestedActive,
            'ai_requested_active' => $aiRequestedActive,
            'ai_entitled' => $aiEntitled,
            'ai_effective_enabled' => $aiEffectiveEnabled,
            'ai_disabled_reason' => $aiDisabledReason,
            'allow_human_takeover' => (bool) ($metadata['allow_human_takeover'] ?? true),
            'fallback_message' => $metadata['fallback_message'] ?? null,
            'voice_note_message' => $metadata['voice_note_message'] ?? null,
            'ai_only_during_open_hours' => (bool) ($metadata['ai_only_during_open_hours'] ?? false),
            'hours_are_default' => (bool) ($metadata['hours_are_default'] ?? false),
            'operating_status' => $operatingStatus,
            'hours' => $hours->map(fn (BusinessHour $h) => [
                'day_of_week' => (int) $h->day_of_week,
                'open_time' => $h->open_time,
                'close_time' => $h->close_time,
                'is_closed' => (bool) $h->is_closed,
            ]),
        ];
    }

    public function updateWorkspace(Business $business, array $data): Business
    {
        $fillables = array_filter([
            'name' => $data['name'] ?? null,
            'phone' => $data['phone'] ?? null,
            'currency' => $data['currency'] ?? null,
            'timezone' => $data['timezone'] ?? null,
        ]);

        if (array_key_exists('plan', $data)) {
            $fillables['plan'] = $data['plan'];
        }

        if (array_key_exists('ai_active', $data)) {
            $fillables['ai_enabled'] = (bool) $data['ai_active'];
        }

        if (! empty($fillables)) {
            $business->update($fillables);
        }

        $currentMeta = $business->metadata ?? [];
        $updatedMeta = $currentMeta;

        if (array_key_exists('whatsapp_phone', $data)) {
            $updatedMeta['whatsapp_phone'] = $data['whatsapp_phone'];
        }
        if (array_key_exists('email', $data)) {
            $updatedMeta['email'] = $data['email'];
        }
        if (array_key_exists('description', $data)) {
            $updatedMeta['description'] = $data['description'];
        }
        if (array_key_exists('tagline', $data)) {
            $updatedMeta['tagline'] = $data['tagline'];
        }
        if (array_key_exists('address', $data)) {
            $updatedMeta['address'] = $data['address'];
        }
        if (array_key_exists('city', $data)) {
            $updatedMeta['city'] = $data['city'];
        }
        if (array_key_exists('area', $data)) {
            $updatedMeta['area'] = $data['area'];
        }
        if (array_key_exists('delivery_fee', $data)) {
            $updatedMeta['delivery_fee'] = $data['delivery_fee'] !== null && $data['delivery_fee'] !== '' ? (float) $data['delivery_fee'] : null;
        }
        if (array_key_exists('min_order', $data)) {
            $updatedMeta['min_order_amount'] = $data['min_order'] !== null && $data['min_order'] !== '' ? (float) $data['min_order'] : null;
        }
        if (array_key_exists('payment_methods', $data)) {
            $updatedMeta['payment_methods'] = $data['payment_methods'];
        }
        if (array_key_exists('payment_settings', $data)) {
            $newPaymentSettings = $data['payment_settings'];
            $existingPaymentSettings = $currentMeta['payment_settings'] ?? [];

            if (is_array($newPaymentSettings)) {
                $effectivePaymentSettings = is_array($existingPaymentSettings) ? $existingPaymentSettings : [];

                foreach ($newPaymentSettings as $key => $val) {
                    if (in_array($key, ['jazzcash', 'easypaisa', 'bank_transfer'], true) && is_array($val) && is_array($effectivePaymentSettings[$key] ?? null)) {
                        $effectivePaymentSettings[$key] = array_merge($effectivePaymentSettings[$key], $val);
                    } else {
                        $effectivePaymentSettings[$key] = $val;
                    }
                }

                // Obsolete: digital receipts are always required. Drop the key, whether sent now or stored earlier.
                unset($effectivePaymentSettings['receipt_required']);

                // A restaurant that offers home delivery always takes cash on delivery (this update's delivery switch counts).
                $deliveryOffered = array_key_exists('delivery_enabled', $data)
                    ? (bool) $data['delivery_enabled']
                    : (array_key_exists('delivery_enabled', $currentMeta) ? (bool) $currentMeta['delivery_enabled'] : true);
                if ($deliveryOffered) {
                    $effectivePaymentSettings['cod_enabled'] = true;
                }

                $defaultMethod = $effectivePaymentSettings['default_payment_method'] ?? null;
                if ($defaultMethod) {
                    $isStillEnabled = false;
                    if ($defaultMethod === 'cod' && ! empty($effectivePaymentSettings['cod_enabled'])) {
                        $isStillEnabled = true;
                    } elseif ($defaultMethod === 'jazzcash' && ! empty($effectivePaymentSettings['jazzcash']['enabled'])) {
                        $title = trim((string) ($effectivePaymentSettings['jazzcash']['account_title'] ?? ''));
                        $number = trim((string) ($effectivePaymentSettings['jazzcash']['account_number'] ?? ''));
                        if (! empty($title) || ! empty($number)) {
                            $isStillEnabled = true;
                        }
                    } elseif ($defaultMethod === 'easypaisa' && ! empty($effectivePaymentSettings['easypaisa']['enabled'])) {
                        $title = trim((string) ($effectivePaymentSettings['easypaisa']['account_title'] ?? ''));
                        $number = trim((string) ($effectivePaymentSettings['easypaisa']['account_number'] ?? ''));
                        if (! empty($title) || ! empty($number)) {
                            $isStillEnabled = true;
                        }
                    } elseif ($defaultMethod === 'bank_transfer' && ! empty($effectivePaymentSettings['bank_transfer']['enabled'])) {
                        $bank = trim((string) ($effectivePaymentSettings['bank_transfer']['bank_name'] ?? ''));
                        $number = trim((string) ($effectivePaymentSettings['bank_transfer']['account_number'] ?? ''));
                        $iban = trim((string) ($effectivePaymentSettings['bank_transfer']['iban'] ?? ''));
                        if (! empty($bank) && (! empty($number) || ! empty($iban))) {
                            $isStillEnabled = true;
                        }
                    }

                    if (! $isStillEnabled) {
                        $effectivePaymentSettings['default_payment_method'] = null;
                    }
                }

                $updatedMeta['payment_settings'] = $effectivePaymentSettings;
            } else {
                $updatedMeta['payment_settings'] = $newPaymentSettings;
            }
        }
        if (array_key_exists('ai_instructions', $data)) {
            $updatedMeta['ai_instructions'] = $data['ai_instructions'];
        }
        if (array_key_exists('delivery_zones', $data)) {
            $updatedMeta['delivery_zones'] = array_map(
                static function (array $zone): array {
                    $id = trim((string) ($zone['id'] ?? ''));
                    $zone['id'] = $id !== '' ? $id : 'zone_'.Str::uuid()->toString();
                    if (array_key_exists('min_order', $zone)) {
                        $zone['min_order'] = $zone['min_order'] !== null && $zone['min_order'] !== '' ? (float) $zone['min_order'] : null;
                    }
                    if (array_key_exists('fee', $zone)) {
                        $zone['fee'] = (float) $zone['fee'];
                    }

                    return $zone;
                },
                $data['delivery_zones']
            );
        }
        if (array_key_exists('ai_reply_style', $data)) {
            $updatedMeta['ai_reply_style'] = $data['ai_reply_style'];
        }
        if (array_key_exists('ai_response_length', $data)) {
            $updatedMeta['ai_response_length'] = $data['ai_response_length'];
        }
        if (array_key_exists('ai_languages', $data)) {
            $updatedMeta['ai_languages'] = $data['ai_languages'];
        }
        if (array_key_exists('ai_active', $data)) {
            $updatedMeta['ai_active'] = (bool) $data['ai_active'];
        }
        if (array_key_exists('allow_human_takeover', $data)) {
            $updatedMeta['allow_human_takeover'] = (bool) $data['allow_human_takeover'];
        }
        if (array_key_exists('ai_only_during_open_hours', $data)) {
            $updatedMeta['ai_only_during_open_hours'] = (bool) $data['ai_only_during_open_hours'];
        }
        if (array_key_exists('voice_note_message', $data)) {
            $updatedMeta['voice_note_message'] = filled(trim((string) $data['voice_note_message'])) ? trim((string) $data['voice_note_message']) : null;
        }
        if (array_key_exists('fallback_message', $data)) {
            $updatedMeta['fallback_message'] = $data['fallback_message'];
        }
        if (array_key_exists('logo_url', $data)) {
            $updatedMeta['logo_url'] = $data['logo_url'];
            if (blank($data['logo_url'])) {
                // The logo was removed: delete the stored file too.
                app(BusinessLogoService::class)->deleteStoredFile($updatedMeta);
                unset($updatedMeta['logo_path'], $updatedMeta['logo_disk']);
            }
        }
        if (array_key_exists('prep_time_minutes', $data)) {
            $updatedMeta['prep_time_minutes'] = $data['prep_time_minutes'] !== null ? (int) $data['prep_time_minutes'] : 20;
        } elseif (array_key_exists('prep_time', $data)) {
            $updatedMeta['prep_time_minutes'] = $data['prep_time'] !== null ? (int) $data['prep_time'] : 20;
        }
        if (array_key_exists('delivery_enabled', $data)) {
            $updatedMeta['delivery_enabled'] = (bool) $data['delivery_enabled'];
        }
        if (array_key_exists('takeaway_enabled', $data)) {
            $updatedMeta['takeaway_enabled'] = (bool) $data['takeaway_enabled'];
        }
        if (array_key_exists('dine_in_enabled', $data)) {
            $updatedMeta['dine_in_enabled'] = (bool) $data['dine_in_enabled'];
        }

        // Remove legacy metadata hours if still present
        unset($updatedMeta['opening_time'], $updatedMeta['closing_time']);

        // The owner has set the hours themselves: they are no longer the sign-up default.
        if (isset($data['hours']) || (($data['opening_time'] ?? null) !== null && ($data['closing_time'] ?? null) !== null)) {
            unset($updatedMeta['hours_are_default']);
        }

        $business->update(['metadata' => $updatedMeta]);

        $opening = self::normalizeClockTime($data['opening_time'] ?? null);
        $closing = self::normalizeClockTime($data['closing_time'] ?? null);
        if ($opening !== null && $closing !== null) {
            $this->applyDailyHours($business, $opening, $closing);
        }

        if (isset($data['hours']) && is_array($data['hours'])) {
            foreach ($data['hours'] as $hourData) {
                BusinessHour::updateOrCreate(
                    [
                        'business_id' => $business->id,
                        'day_of_week' => $hourData['day_of_week'],
                    ],
                    [
                        'open_time' => self::normalizeClockTime($hourData['open_time'] ?? null) ?? ($hourData['open_time'] ?? null),
                        'close_time' => self::normalizeClockTime($hourData['close_time'] ?? null) ?? ($hourData['close_time'] ?? null),
                        'is_closed' => (bool) ($hourData['is_closed'] ?? false),
                    ]
                );
            }
        }

        return $business->fresh();
    }

    /**
     * Opening and closing time from the profile form apply to every day of the week. A day the owner
     * has marked closed stays closed; a day with no row yet is created open.
     */
    private function applyDailyHours(Business $business, string $opening, string $closing): void
    {
        for ($day = 0; $day <= 6; $day++) {
            $row = BusinessHour::where('business_id', $business->id)->where('day_of_week', $day)->first();
            if ($row) {
                $row->update(['open_time' => $opening, 'close_time' => $closing]);

                continue;
            }
            BusinessHour::create([
                'business_id' => $business->id,
                'day_of_week' => $day,
                'open_time' => $opening,
                'close_time' => $closing,
                'is_closed' => false,
            ]);
        }
    }

    /**
     * "09:30", "9:30:00", "12:00 PM" and "3:00 am" all become one clock time ('H:i:s' by default);
     * anything else, including an empty value, is null.
     */
    public static function normalizeClockTime(mixed $value, string $format = 'H:i:s'): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        if (! preg_match('/^\s*(\d{1,2}):([0-5]\d)(?::([0-5]\d))?\s*(am|pm)?\s*$/i', $value, $m)) {
            return null;
        }
        $hour = (int) $m[1];
        $meridiem = strtolower($m[4] ?? '');
        if ($meridiem !== '') {
            if ($hour < 1 || $hour > 12) {
                return null;
            }
            $hour = ($hour % 12) + ($meridiem === 'pm' ? 12 : 0);
        } elseif ($hour > 23) {
            return null;
        }

        return \Carbon\Carbon::createFromTime($hour, (int) $m[2], (int) ($m[3] ?? 0))->format($format);
    }
}
