<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Events\WhatsAppConnectionUpdated;
use App\Http\Controllers\Controller;
use App\Models\WhatsAppConnection;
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
            'waba_id' => 'required|string',
            'phone_number_id' => 'required|string',
        ]);

        $business = CurrentBusinessResolver::get();
        if (!$business) {
            return response()->json(['error' => 'No active business context'], 400);
        }

        if (!$business->hasFeature('meta_cloud_api')) {
            return response()->json(['error' => 'WhatsApp Cloud API (Meta) is not enabled for this workspace. Please contact administrator.'], 403);
        }

        $appId = config('services.meta.app_id', env('META_APP_ID', '1290604882561765'));
        $appSecret = config('services.meta.app_secret', env('META_APP_SECRET'));
        $graphApiVersion = env('META_GRAPH_API_VERSION', 'v21.0');

        $accessToken = $validated['access_token'] ?? null;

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

        // Fallback to configured system user token if no direct token provided
        if (empty($accessToken)) {
            $accessToken = env('META_SYSTEM_USER_TOKEN');
        }

        if (empty($accessToken)) {
            return response()->json([
                'error' => 'Meta access token is required. Please provide a valid access token or complete the OAuth connection.',
            ], 422);
        }

        // 2. Fetch and Validate Phone Number details from Meta Graph API
        $displayPhoneNumber = null;
        try {
            $phoneRes = Http::timeout(8)
                ->withToken($accessToken)
                ->get("https://graph.facebook.com/{$graphApiVersion}/{$validated['phone_number_id']}");

            if ($phoneRes->successful()) {
                $displayPhoneNumber = $phoneRes->json('display_phone_number') ?? $phoneRes->json('verified_name');
            } else {
                $errorMessage = $phoneRes->json('error.message') ?? 'Invalid Meta Cloud credentials or phone number ID';
                Log::error('Meta Cloud API phone number validation failed', [
                    'phone_number_id' => $validated['phone_number_id'],
                    'status' => $phoneRes->status(),
                    'error' => $phoneRes->json(),
                ]);

                return response()->json([
                    'error' => "Meta connection validation failed: {$errorMessage}",
                ], 422);
            }
        } catch (\Throwable $e) {
            Log::error('Meta phone number validation exception', ['error' => $e->getMessage()]);
            return response()->json([
                'error' => 'Could not connect to Meta Graph API: ' . $e->getMessage(),
            ], 422);
        }

        // 3. Save or update WhatsAppConnection model
        $connection = WhatsAppConnection::firstOrCreate(
            ['business_id' => $business->id],
            [
                'session_id' => $business->id,
                'status' => 'disconnected',
            ]
        );

        $connection->update([
            'transport' => 'meta_cloud',
            'meta_waba_id' => $validated['waba_id'],
            'meta_phone_number_id' => $validated['phone_number_id'],
            'meta_access_token' => $accessToken,
            'phone_number_id' => $validated['phone_number_id'],
            'display_phone_number' => $displayPhoneNumber ?? 'Meta Cloud Number',
            'coex_enabled' => true,
            'coex_status' => 'linked',
            'status' => 'connected',
            'qr_code' => null,
            'connected_at' => now(),
            'last_connected_at' => now(),
        ]);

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
                'coex_enabled' => false,
                'coex_status' => null,
            ]);

            event(new WhatsAppConnectionUpdated($connection));
        }

        return response()->json([
            'message' => 'Switched transport to Baileys Web Gateway',
            'transport' => 'baileys',
        ]);
    }
}
