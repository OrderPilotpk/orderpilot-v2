<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Events\WhatsAppConnectionUpdated;
use App\Http\Controllers\Controller;
use App\Models\WhatsAppConnection;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MetaConnectController extends Controller
{
    /**
     * Connect or update Meta Cloud API Coexistence details via Embedded Signup callback.
     */
    public function connect(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => 'nullable|string',
            'access_token' => 'nullable|string',
            'accessToken' => 'nullable|string',
            'waba_id' => 'required|string',
            'phone_number_id' => 'nullable|string',
        ]);

        $business = CurrentBusinessResolver::get();
        if (!$business) {
            return ApiResponse::error('TENANT_NOT_FOUND', 'No active business context', 400);
        }

        if (!$business->hasFeature('meta_cloud_api')) {
            return ApiResponse::error('FEATURE_DISABLED', 'WhatsApp Cloud API (Meta) is not enabled for this workspace. Please contact administrator.', 403);
        }

        $appId = config('services.meta.app_id', env('META_APP_ID', '1290604882561765'));
        $appSecret = config('services.meta.app_secret', env('META_APP_SECRET'));
        $graphApiVersion = env('META_GRAPH_API_VERSION', 'v21.0');

        $accessToken = $validated['access_token'] ?? $validated['accessToken'] ?? null;

        // 1. Exchange auth code for long-lived access token if code provided
        if (empty($accessToken) && !empty($validated['code'])) {
            try {
                $tokenResponse = Http::timeout(10)->get("https://graph.facebook.com/{$graphApiVersion}/oauth/access_token", [
                    'client_id' => $appId,
                    'client_secret' => $appSecret,
                    'code' => $validated['code'],
                ]);

                if ($tokenResponse->successful()) {
                    $shortLivedToken = $tokenResponse->json('access_token');
                    
                    // Exchange short-lived token for long-lived token (60-day token)
                    $longLivedRes = Http::timeout(10)->get("https://graph.facebook.com/{$graphApiVersion}/oauth/access_token", [
                        'grant_type' => 'fb_exchange_token',
                        'client_id' => $appId,
                        'client_secret' => $appSecret,
                        'fb_exchange_token' => $shortLivedToken,
                    ]);

                    if ($longLivedRes->successful()) {
                        $accessToken = $longLivedRes->json('access_token');
                    } else {
                        $accessToken = $shortLivedToken;
                    }
                } else {
                    Log::error('Meta OAuth code exchange failed', [
                        'status' => $tokenResponse->status(),
                        'response' => $tokenResponse->json(),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Meta OAuth code exchange exception', ['error' => $e->getMessage()]);
            }
        }

        // Fallback to system user token if no direct token provided
        if (empty($accessToken)) {
            $accessToken = config('services.meta.system_user_token') ?: env('META_SYSTEM_USER_TOKEN');
        }

        if (empty($accessToken)) {
            return ApiResponse::error(
                'INVALID_META_CREDENTIALS',
                'Valid Meta access token or OAuth authorization code is required to connect Meta Cloud API.',
                422
            );
        }

        // Fast-path Cross-Tenant Active Asset Ownership Check
        $activeWabaOwner = WhatsAppConnection::withoutGlobalScopes()
            ->where('meta_waba_id', $validated['waba_id'])
            ->where('business_id', '!=', $business->id)
            ->where('status', 'connected')
            ->first();
        if ($activeWabaOwner) {
            return ApiResponse::error(
                'META_ASSET_ALREADY_LINKED',
                'This Meta WABA ID is already connected to another business workspace.',
                422
            );
        }

        if (!empty($validated['phone_number_id'])) {
            $activePhoneOwner = WhatsAppConnection::withoutGlobalScopes()
                ->where('meta_phone_number_id', $validated['phone_number_id'])
                ->where('business_id', '!=', $business->id)
                ->where('status', 'connected')
                ->first();
            if ($activePhoneOwner) {
                return ApiResponse::error(
                    'META_ASSET_ALREADY_LINKED',
                    'This Meta Phone Number ID is already connected to another business workspace.',
                    422
                );
            }
        }

        // 2. Resolve and Validate Phone Number details from Meta Graph API
        $phoneNumberId = $validated['phone_number_id'] ?? null;
        $displayPhoneNumber = null;

        // Auto-fetch phone_number_id from WABA if not provided
        if (empty($phoneNumberId)) {
            try {
                $wabaPhoneRes = Http::timeout(10)
                    ->withToken($accessToken)
                    ->get("https://graph.facebook.com/{$graphApiVersion}/{$validated['waba_id']}/phone_numbers");

                if ($wabaPhoneRes->successful() && !empty($wabaPhoneRes->json('data.0.id'))) {
                    $phoneNumberId = $wabaPhoneRes->json('data.0.id');
                    $displayPhoneNumber = $wabaPhoneRes->json('data.0.display_phone_number') ?? $wabaPhoneRes->json('data.0.verified_name');
                    Log::info('Meta Cloud API auto-resolved phone_number_id from WABA', [
                        'waba_id' => $validated['waba_id'],
                        'phone_number_id' => $phoneNumberId,
                        'phone' => $displayPhoneNumber,
                    ]);
                } else {
                    Log::warning('Meta WABA phone numbers query failed or returned empty', [
                        'waba_id' => $validated['waba_id'],
                        'status' => $wabaPhoneRes->status(),
                        'response' => $wabaPhoneRes->json(),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Meta WABA phone numbers query exception', ['error' => $e->getMessage()]);
            }
        }

        if (empty($phoneNumberId)) {
            return ApiResponse::error(
                'PHONE_NUMBER_RESOLUTION_FAILED',
                'Could not resolve phone number ID for WABA. Please ensure phone number is registered on Meta.',
                422
            );
        }

        // Validate phone number if display phone number not fetched yet
        if (empty($displayPhoneNumber)) {
            try {
                $phoneRes = Http::timeout(8)
                    ->withToken($accessToken)
                    ->get("https://graph.facebook.com/{$graphApiVersion}/{$phoneNumberId}");

                if ($phoneRes->successful()) {
                    $displayPhoneNumber = $phoneRes->json('display_phone_number') ?? $phoneRes->json('verified_name');
                } else {
                    $errorMessage = $phoneRes->json('error.message') ?? 'Invalid Meta Cloud credentials or phone number ID';
                    Log::error('Meta Cloud API phone number validation failed', [
                        'phone_number_id' => $phoneNumberId,
                        'status' => $phoneRes->status(),
                        'error' => $phoneRes->json(),
                    ]);

                    return ApiResponse::error(
                        'META_VALIDATION_FAILED',
                        "Meta connection validation failed: {$errorMessage}",
                        422
                    );
                }
            } catch (\Throwable $e) {
                Log::error('Meta phone number validation exception', ['error' => $e->getMessage()]);
                return ApiResponse::error(
                    'META_API_ERROR',
                    'Could not connect to Meta Graph API: ' . $e->getMessage(),
                    422
                );
            }
        }

        // 3. Concurrency-Safe Asset Ownership Verification & Connection Persistence
        try {
            $connection = \Illuminate\Support\Facades\DB::transaction(function () use ($business, $validated, $phoneNumberId, $accessToken, $displayPhoneNumber) {
                // Lock rows for this WABA or Phone ID across other business workspaces
                $otherConnections = WhatsAppConnection::withoutGlobalScopes()
                    ->where('business_id', '!=', $business->id)
                    ->where(function ($q) use ($validated, $phoneNumberId) {
                        $q->where('meta_waba_id', $validated['waba_id'])
                          ->orWhere('meta_phone_number_id', $phoneNumberId);
                    })
                    ->lockForUpdate()
                    ->get();

                // Reject if any OTHER business has an ACTIVE connection for this WABA or Phone Number ID
                foreach ($otherConnections as $other) {
                    if ($other->status === 'connected') {
                        if ($other->meta_waba_id === $validated['waba_id']) {
                            throw new \RuntimeException('META_WABA_ALREADY_LINKED');
                        }
                        if ($other->meta_phone_number_id === $phoneNumberId) {
                            throw new \RuntimeException('META_PHONE_ALREADY_LINKED');
                        }
                    }
                }

                // Safely reclaim stale disconnected rows of other businesses to release unique constraints
                foreach ($otherConnections as $stale) {
                    if ($stale->status !== 'connected') {
                        $stale->update([
                            'meta_waba_id' => null,
                            'meta_phone_number_id' => null,
                            'meta_access_token' => null,
                            'coex_enabled' => false,
                            'coex_status' => null,
                        ]);
                    }
                }

                // Lock and update or create connection for current business
                $conn = WhatsAppConnection::withoutGlobalScopes()
                    ->where('business_id', $business->id)
                    ->lockForUpdate()
                    ->first();

                if (!$conn) {
                    $conn = WhatsAppConnection::create([
                        'business_id' => $business->id,
                        'session_id' => $business->id,
                        'status' => 'disconnected',
                    ]);
                }

                $conn->update([
                    'transport' => 'meta_cloud',
                    'meta_waba_id' => $validated['waba_id'],
                    'meta_phone_number_id' => $phoneNumberId,
                    'meta_access_token' => $accessToken,
                    'phone_number_id' => $phoneNumberId,
                    'display_phone_number' => $displayPhoneNumber ?? 'Meta Cloud Number',
                    'coex_enabled' => true,
                    'coex_status' => 'linked',
                    'status' => 'connected',
                    'qr_code' => null,
                    'connected_at' => now(),
                    'last_connected_at' => now(),
                    'last_error' => null,
                ]);

                return $conn;
            });
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'META_WABA_ALREADY_LINKED') {
                return ApiResponse::error(
                    'META_ASSET_ALREADY_LINKED',
                    'This Meta WABA ID is already connected to another business workspace.',
                    422
                );
            }
            if ($e->getMessage() === 'META_PHONE_ALREADY_LINKED') {
                return ApiResponse::error(
                    'META_ASSET_ALREADY_LINKED',
                    'This Meta Phone Number ID is already connected to another business workspace.',
                    422
                );
            }
            throw $e;
        }

        // Auto-subscribe Meta App to WABA webhooks
        try {
            $subRes = Http::timeout(5)
                ->withToken($accessToken)
                ->post("https://graph.facebook.com/{$graphApiVersion}/{$validated['waba_id']}/subscribed_apps");
            Log::info('Meta subscribed_apps response', [
                'waba_id' => $validated['waba_id'],
                'status' => $subRes->status(),
                'response' => $subRes->json(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Meta subscribed_apps call exception', ['error' => $e->getMessage()]);
        }

        event(new WhatsAppConnectionUpdated($connection));

        return response()->json([
            'message' => 'Meta Cloud API Coexistence connected successfully',
            'data' => [
                'connection_id' => $connection->id,
                'transport' => $connection->transport,
                'status' => $connection->status,
                'coex_enabled' => $connection->coex_enabled,
                'display_phone_number' => $connection->display_phone_number,
                'meta_waba_id' => $connection->meta_waba_id,
                'meta_phone_number_id' => $connection->meta_phone_number_id,
            ],
        ]);
    }

    /**
     * Switch back to Baileys QR transport.
     */
    public function switchToBaileys(Request $request): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        if (!$business) {
            return response()->json(['error' => 'No active business context'], 400);
        }

        $connection = WhatsAppConnection::where('business_id', $business->id)->first();
        if ($connection) {
            $connection->update([
                'transport' => 'baileys',
                'status' => 'disconnected',
                'display_phone_number' => null,
                'phone_number_id' => null,
                'meta_waba_id' => null,
                'meta_phone_number_id' => null,
                'meta_access_token' => null,
                'coex_enabled' => false,
                'coex_status' => null,
                'qr_code' => null,
                'disconnected_at' => now(),
                'last_error' => null,
            ]);

            event(new WhatsAppConnectionUpdated($connection));
        }

        return response()->json([
            'message' => 'Switched transport to Baileys Web Gateway',
            'transport' => 'baileys',
        ]);
    }
}
