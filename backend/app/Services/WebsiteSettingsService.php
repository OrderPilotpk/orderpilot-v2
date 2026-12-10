<?php

namespace App\Services;

use App\Models\Business;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The look of a restaurant's public storefront that the owner can change in the dashboard (Website tab): brand colour,
 * heading and body fonts, up to five slider banners and an announcement bar. Stored in business.metadata.website.
 *
 * Reading is defensive: every field falls back to its default on its own, so odd or old data never breaks the menu.
 */
class WebsiteSettingsService
{
    public const FONTS = ['poppins', 'dm-sans', 'inter', 'lora', 'playfair-display', 'montserrat'];

    public const MAX_BANNERS = 5;

    public const MAX_ANNOUNCEMENT = 120;

    public const DEFAULTS = [
        'accent' => '#15803d',
        'headingFont' => 'poppins',
        'bodyFont' => 'dm-sans',
        'banners' => [],
        'announcement' => ['enabled' => false, 'text' => ''],
    ];

    /** The saved settings, normalized. Banners come back in their stored shape: [['id' => '…'], …]. */
    public function get(Business $business): array
    {
        $raw = ($business->metadata ?? [])['website'] ?? [];
        $raw = is_array($raw) ? $raw : [];
        $announcement = is_array($raw['announcement'] ?? null) ? $raw['announcement'] : [];
        $text = $announcement['text'] ?? '';

        return [
            'accent' => $this->accent($raw['accent'] ?? null),
            'headingFont' => $this->font($raw['headingFont'] ?? null, self::DEFAULTS['headingFont']),
            'bodyFont' => $this->font($raw['bodyFont'] ?? null, self::DEFAULTS['bodyFont']),
            'banners' => $this->banners($raw['banners'] ?? null),
            'announcement' => [
                'enabled' => ($announcement['enabled'] ?? false) === true,
                'text' => is_string($text) ? mb_substr(trim($text), 0, self::MAX_ANNOUNCEMENT) : '',
            ],
        ];
    }

    /**
     * Checks what the owner sent. Throws a ValidationException (422) on a bad value; returns the clean settings, with
     * banners in their stored shape. Whether a banner id really belongs to the business is checked by the caller.
     */
    public function validate(array $input): array
    {
        $data = Validator::make($input, [
            'accent' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'headingFont' => ['required', Rule::in(self::FONTS)],
            'bodyFont' => ['required', Rule::in(self::FONTS)],
            'banners' => ['present', 'array', 'max:'.self::MAX_BANNERS],
            'banners.*' => ['string', 'max:64'],
            'announcement' => ['required', 'array'],
            'announcement.enabled' => ['required', 'boolean'],
            'announcement.text' => ['present', 'nullable', 'string', 'max:'.self::MAX_ANNOUNCEMENT],
        ])->validate();

        return [
            'accent' => strtolower($data['accent']),
            'headingFont' => $data['headingFont'],
            'bodyFont' => $data['bodyFont'],
            'banners' => array_map(fn ($id) => ['id' => $id], array_values(array_unique($data['banners']))),
            'announcement' => [
                'enabled' => (bool) $data['announcement']['enabled'],
                'text' => trim((string) ($data['announcement']['text'] ?? '')),
            ],
        ];
    }

    /**
     * Validates and saves what the owner sent. Every banner id must be an uploaded banner of this business (422
     * otherwise, nothing saved). Banners that were removed from the list have their files deleted.
     */
    public function save(Business $business, array $input): array
    {
        $clean = $this->validate($input);
        $banners = app(WebsiteBannerService::class);

        foreach ($clean['banners'] as $banner) {
            if (! $banners->exists($business, $banner['id'])) {
                throw ValidationException::withMessages(['banners' => ['One of the banners could not be found. Please upload it again.']]);
            }
        }

        $previous = array_column($this->get($business)['banners'], 'id');
        $business->forceFill(['metadata' => array_merge($business->metadata ?? [], ['website' => $clean])])->save();

        foreach (array_diff($previous, array_column($clean['banners'], 'id')) as $removedId) {
            $banners->delete($business, $removedId);
        }

        return $this->get($business->refresh());
    }

    /** Settings with each banner's public address, for the dashboard: banners become [['id' => …, 'url' => …]]. */
    public function forDashboard(Business $business): array
    {
        $settings = $this->get($business);
        $banners = app(WebsiteBannerService::class);
        $settings['banners'] = array_map(fn ($b) => ['id' => $b['id'], 'url' => $banners->urlFor($business, $b['id'])], $settings['banners']);

        return $settings;
    }

    /** The restaurant's existing cover (metadata.banner_url) as a list of zero or one address: shown when there are no custom banners. */
    public function coverFallback(Business $business): array
    {
        $cover = ($business->metadata ?? [])['banner_url'] ?? null;

        return is_string($cover) && trim($cover) !== '' ? [trim($cover)] : [];
    }

    /**
     * What the public storefront needs. Banners are addresses: the owner's uploads, else the restaurant's existing cover
     * (metadata.banner_url, never removed), else none (the storefront shows its own default picture).
     *
     * @return array{theme: array, banners: list<string>, announcement: array|null}
     */
    public function publicPayload(Business $business): array
    {
        $settings = $this->get($business);
        // Phase 7: without the website_customization module the page shows the default look. Saved settings are kept untouched and come
        // back as soon as the module does. A lapsed subscription keeps the saved look (it only pauses ordering).
        $cause = app(\App\Domain\CommercialBilling\Access\BusinessAccessPolicy::class)->denialCause($business, 'website_customization');
        if ($cause !== null && $cause !== 'subscription_inactive') {
            $settings = $this->defaultsOnly($settings);
        }
        $service = app(WebsiteBannerService::class);
        $banners = array_map(fn ($b) => $service->urlFor($business, $b['id']), $settings['banners']);

        if ($banners === []) {
            $banners = $this->coverFallback($business);
        }

        $announcement = $settings['announcement'];

        return [
            'theme' => [
                'accent' => $settings['accent'],
                'headingFont' => $settings['headingFont'],
                'bodyFont' => $settings['bodyFont'],
            ],
            'banners' => $banners,
            'announcement' => $announcement['enabled'] && $announcement['text'] !== '' ? ['text' => $announcement['text']] : null,
        ];
    }

    /** @param array<string, mixed> $settings */
    private function defaultsOnly(array $settings): array
    {
        return self::DEFAULTS + $settings;
    }

    private function accent(mixed $value): string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtolower($value) : self::DEFAULTS['accent'];
    }

    private function font(mixed $value, string $default): string
    {
        return is_string($value) && in_array($value, self::FONTS, true) ? $value : $default;
    }

    private function banners(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $entry) {
            $id = is_array($entry) ? ($entry['id'] ?? null) : null;
            if (is_string($id) && $id !== '' && ! in_array($id, array_column($out, 'id'), true)) {
                $out[] = ['id' => $id];
            }
            if (count($out) === self::MAX_BANNERS) {
                break;
            }
        }

        return $out;
    }
}
