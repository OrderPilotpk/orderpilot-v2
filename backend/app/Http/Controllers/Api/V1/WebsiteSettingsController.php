<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\StorefrontUrlResolver;
use App\Services\WebsiteBannerService;
use App\Services\WebsiteSettingsService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/** The Website tab of the dashboard: colour, fonts, slider banners and announcement bar of the public storefront. */
class WebsiteSettingsController extends Controller
{
    public function __construct(
        private readonly WebsiteSettingsService $settings,
        private readonly WebsiteBannerService $banners,
    ) {}

    public function show(): JsonResponse
    {
        return ApiResponse::success($this->payload(CurrentBusinessResolver::get()));
    }

    public function update(Request $request): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $this->settings->save($business, $request->all());

        return ApiResponse::success($this->payload($business->refresh()));
    }

    public function uploadBanner(Request $request): JsonResponse
    {
        $request->validate([
            'banner' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], [
            'banner.required' => 'Please select a banner image.',
            'banner.image' => 'The file must be an image.',
            'banner.mimes' => 'Supported formats are JPG, PNG and WebP.',
            'banner.max' => 'A banner must not be larger than 2 MB.',
        ]);

        $business = CurrentBusinessResolver::get();
        if (count($this->settings->get($business)['banners']) >= WebsiteSettingsService::MAX_BANNERS) {
            throw ValidationException::withMessages(['banner' => ['You can have at most '.WebsiteSettingsService::MAX_BANNERS.' banners.']]);
        }

        return ApiResponse::success($this->banners->store($business, $request->file('banner')));
    }

    public function deleteBanner(string $id): Response|JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $saved = $this->settings->get($business);
        $remaining = array_values(array_filter($saved['banners'], fn ($banner) => $banner['id'] !== $id));
        $isSaved = count($remaining) !== count($saved['banners']);

        // Only this business's own banners exist here: anyone else's id (or an unknown one) is "not found".
        if (! $isSaved && ! $this->banners->exists($business, $id)) {
            return response()->json(['error' => ['code' => 'NOT_FOUND', 'message' => 'Banner not found.']], 404);
        }

        if ($isSaved) {
            $business->forceFill(['metadata' => array_merge($business->metadata ?? [], ['website' => array_merge($saved, ['banners' => $remaining])])])->save();
        }
        $this->banners->delete($business, $id);

        return response()->noContent();
    }

    private function payload(Business $business): array
    {
        try {
            $storefrontUrl = app(StorefrontUrlResolver::class)->baseUrl($business);
        } catch (\InvalidArgumentException) {
            $storefrontUrl = null;
        }

        return [
            'settings' => $this->settings->forDashboard($business),
            'defaults' => WebsiteSettingsService::DEFAULTS,
            'storefrontUrl' => $storefrontUrl,
        ];
    }
}
