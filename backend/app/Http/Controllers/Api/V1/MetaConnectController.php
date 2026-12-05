<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Events\WhatsAppConnectionUpdated;
use App\Http\Controllers\Controller;
use App\Models\WhatsAppConnection;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Services\SensitiveDataRedactor;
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
            // Normally sent by the dashboard from Meta's "finished" message. If that message never arrived, it is
            // worked out from the sign-in code below, so a lost message does not lose the whole setup.
            'waba_id' => 'nullable|string',
            'phone_number_id' => 'nullable|string',
            // The owner agreed to MOVE a number that is connected to another OrderPilot workspace to this one. Honoured only
            // when Meta itself confirms that the signed-in person controls that WhatsApp account (see tokenGrantsWaba).
            'confirm_transfer' => 'nullable|boolean',
        ]);

        $business = CurrentBusinessResolver::get();
        if (! $business) {
            return ApiResponse::error('TENANT_NOT_FOUND', 'No active business context', 400);
        }

        if (! $business->hasFeature('meta_cloud_api')) {
            return ApiResponse::error('FEATURE_DISABLED', 'WhatsApp Cloud API (Meta) is not enabled for this workspace. Please contact administrator.', 403);
        }

        $appId = config('services.meta.app_id');
        $appSecret = config('services.meta.app_secret');
        $graphApiVersion = env('META_GRAPH_API_VERSION', 'v21.0');

        $accessToken = $validated['access_token'] ?? $validated['accessToken'] ?? null;
        $codeExchangeFailed = false;

        // 1. Exchange auth code for long-lived access token if code provided
        if (empty($accessToken) && ! empty($validated['code'])) {
            try {
                $tokenResponse = Http::connectTimeout(10)->timeout(25)->get("https://graph.facebook.com/{$graphApiVersion}/oauth/access_token", [
                    'client_id' => $appId,
                    'client_secret' => $appSecret,
                    'code' => $validated['code'],
                ]);

                if ($tokenResponse->successful()) {
                    $shortLivedToken = $tokenResponse->json('access_token');

                    // Exchange short-lived token for long-lived token (60-day token)
                    $longLivedRes = Http::connectTimeout(10)->timeout(25)->get("https://graph.facebook.com/{$graphApiVersion}/oauth/access_token", [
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
                    $codeExchangeFailed = true;
                    Log::error('Meta OAuth code exchange failed', [
                        'status' => $tokenResponse->status(),
                        'response' => SensitiveDataRedactor::metaBody($tokenResponse->json()),
                    ]);
                }
            } catch (\Throwable $e) {
                $codeExchangeFailed = true;
                Log::error('Meta OAuth code exchange exception', ['error' => SensitiveDataRedactor::forLog($e->getMessage())]);
            }
        }

        // The token of the person who just signed in (not the platform's own fallback token below).
        $tokenIsFromSignIn = ! empty($accessToken);

        // No token of the restaurant's own (a sign-in code that could not be used, or a manual entry without a token):
        // the platform's system user token is used to check and subscribe the account. It is NEVER saved on the
        // restaurant's connection (see below), so rotating it in the secret takes effect after a restart alone, and
        // disconnecting a restaurant can never touch it.
        $usesPlatformToken = false;
        if (empty($accessToken)) {
            $accessToken = config('services.meta.system_user_token');
            $usesPlatformToken = ! empty($accessToken);
            if ($usesPlatformToken && $codeExchangeFailed) {
                Log::warning('Meta sign-in code could not be exchanged; this connection runs on the platform system user token. '
                    .'Usually the dashboard and the server use different Meta apps: check META_APP_ID and META_EMBEDDED_SIGNUP_CONFIG_ID.', [
                    'server_app_id' => $appId,
                ]);
            }
        }

        if (empty($accessToken) && $codeExchangeFailed) {
            return ApiResponse::error(
                'META_CODE_UNUSABLE',
                "Meta's sign-in code could not be used (it may have expired or was already used). Please click Connect again.",
                422
            );
        }

        if (empty($accessToken)) {
            return ApiResponse::error(
                'INVALID_META_CREDENTIALS',
                'Valid Meta access token or OAuth authorization code is required to connect Meta Cloud API.',
                422
            );
        }

        // Meta's "finished" message did not reach the browser (slow or interrupted connection): ask Meta which WhatsApp
        // Business Account this sign-in was granted. Only for the signed-in person's own token, never the platform's.
        if (empty($validated['waba_id']) && $tokenIsFromSignIn) {
            $validated['waba_id'] = $this->resolveWabaFromToken($accessToken, $appId, $appSecret, $graphApiVersion);
        }

        if (empty($validated['waba_id'])) {
            return ApiResponse::error(
                'WABA_NOT_FOUND',
                'Could not find the WhatsApp Business account that was set up in Meta. Please click Connect again and finish all the steps.',
                422
            );
        }

        // Moving a number from another OrderPilot workspace: allowed only for the signed-in person's own token, only after the
        // owner agreed, and only when Meta says that token was granted this WhatsApp account.
        $canTransfer = $tokenIsFromSignIn && ! $usesPlatformToken;
        $transferConfirmed = $canTransfer && ! empty($validated['confirm_transfer'])
            && $this->tokenGrantsWaba($accessToken, $appId, $appSecret, $graphApiVersion, (string) $validated['waba_id']);

        // Fast-path Cross-Tenant Active Asset Ownership Check
        $activeWabaOwner = WhatsAppConnection::withoutGlobalScopes()
            ->where('meta_waba_id', $validated['waba_id'])
            ->where('business_id', '!=', $business->id)
            ->where('status', 'connected')
            ->first();
        if ($activeWabaOwner && ! $transferConfirmed) {
            return ApiResponse::error(
                'META_ASSET_ALREADY_LINKED',
                'This Meta WABA ID is already connected to another business workspace.',
                422,
                ['can_transfer' => $canTransfer]
            );
        }

        if (! empty($validated['phone_number_id'])) {
            $activePhoneOwner = WhatsAppConnection::withoutGlobalScopes()
                ->where('meta_phone_number_id', $validated['phone_number_id'])
                ->where('business_id', '!=', $business->id)
                ->where('status', 'connected')
                ->first();
            if ($activePhoneOwner && ! $transferConfirmed) {
                return ApiResponse::error(
                    'META_ASSET_ALREADY_LINKED',
                    'This Meta Phone Number ID is already connected to another business workspace.',
                    422,
                    ['can_transfer' => $canTransfer]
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

                if ($wabaPhoneRes->successful() && ! empty($wabaPhoneRes->json('data.0.id'))) {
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
                        'response' => SensitiveDataRedactor::metaBody($wabaPhoneRes->json()),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Meta WABA phone numbers query exception', ['error' => SensitiveDataRedactor::forLog($e->getMessage())]);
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
                        'error' => SensitiveDataRedactor::metaBody($phoneRes->json()),
                    ]);

                    return ApiResponse::error(
                        'META_VALIDATION_FAILED',
                        "Meta connection validation failed: {$errorMessage}",
                        422
                    );
                }
            } catch (\Throwable $e) {
                Log::error('Meta phone number validation exception', ['error' => SensitiveDataRedactor::forLog($e->getMessage())]);

                return ApiResponse::error(
                    'META_API_ERROR',
                    'Could not connect to Meta Graph API: '.$e->getMessage(),
                    422
                );
            }
        }

        // 3. Concurrency-Safe Asset Ownership Verification & Connection Persistence
        $movedAway = [];
        try {
            $connection = DB::transaction(function () use ($business, $validated, $phoneNumberId, $accessToken, $displayPhoneNumber, $usesPlatformToken, $transferConfirmed, &$movedAway) {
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
                    if ($other->status === 'connected' && $transferConfirmed) {
                        // The owner agreed and Meta confirmed they control this WhatsApp account: release it from the other workspace.
                        $other->update([
                            'status' => 'disconnected',
                            'meta_waba_id' => null,
                            'meta_phone_number_id' => null,
                            'phone_number_id' => null,
                            'meta_access_token' => null,
                            'coex_enabled' => false,
                            'coex_status' => null,
                            'qr_code' => null,
                            'disconnected_at' => now(),
                            'last_error' => 'This WhatsApp number was moved to another workspace by its owner.',
                        ]);
                        $movedAway[] = $other;
                        Log::warning('WhatsApp number moved between workspaces (owner confirmed, Meta confirmed control)', [
                            'waba_id' => $validated['waba_id'],
                            'from_business_id' => $other->business_id,
                            'to_business_id' => $business->id,
                            'user_id' => auth()->id(),
                        ]);

                        continue;
                    }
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

                if (! $conn) {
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
                    // Only a token that belongs to this restaurant is kept. The shared platform token is read live.
                    'meta_access_token' => $usesPlatformToken ? null : $accessToken,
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
                'response' => SensitiveDataRedactor::metaBody($subRes->json()),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Meta subscribed_apps call exception', ['error' => SensitiveDataRedactor::forLog($e->getMessage())]);
        }

        event(new WhatsAppConnectionUpdated($connection));
        foreach ($movedAway as $released) {
            event(new WhatsAppConnectionUpdated($released));
        }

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
     * Does Meta itself say that this token was granted that WhatsApp Business Account (debug_token, granular scopes)? Proof of
     * control for moving a number between workspaces: the browser's claim alone is never enough.
     */
    private function tokenGrantsWaba(string $accessToken, ?string $appId, ?string $appSecret, string $graphApiVersion, string $wabaId): bool
    {
        if (empty($appId) || empty($appSecret) || $wabaId === '') {
            return false;
        }

        try {
            $res = Http::connectTimeout(10)->timeout(20)->get("https://graph.facebook.com/{$graphApiVersion}/debug_token", [
                'input_token' => $accessToken,
                'access_token' => "{$appId}|{$appSecret}",
            ]);
            if (! $res->successful() || $res->json('data.is_valid') === false) {
                return false;
            }

            foreach ((array) ($res->json('data.granular_scopes') ?? []) as $scope) {
                if (in_array($scope['scope'] ?? '', ['whatsapp_business_management', 'whatsapp_business_messaging'], true)
                    && in_array($wabaId, array_map('strval', (array) ($scope['target_ids'] ?? [])), true)) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Meta debug_token exception while checking control of a WABA', ['error' => SensitiveDataRedactor::forLog($e->getMessage())]);
        }

        return false;
    }

    /**
     * The WhatsApp Business Account that the signed-in person granted to our app, read from the token itself
     * (Meta's debug_token lists it under the whatsapp_business_management permission). Null if it cannot be found.
     */
    private function resolveWabaFromToken(string $accessToken, ?string $appId, ?string $appSecret, string $graphApiVersion): ?string
    {
        if (empty($appId) || empty($appSecret)) {
            return null;
        }

        try {
            $res = Http::connectTimeout(10)->timeout(20)->get("https://graph.facebook.com/{$graphApiVersion}/debug_token", [
                'input_token' => $accessToken,
                'access_token' => "{$appId}|{$appSecret}",
            ]);
            if (! $res->successful()) {
                Log::warning('Meta debug_token failed', ['status' => $res->status(), 'response' => SensitiveDataRedactor::metaBody($res->json())]);

                return null;
            }

            $scopes = collect($res->json('data.granular_scopes') ?? []);
            foreach (['whatsapp_business_management', 'whatsapp_business_messaging'] as $scopeName) {
                $wabaId = $scopes->firstWhere('scope', $scopeName)['target_ids'][0] ?? null;
                if (! empty($wabaId)) {
                    Log::info('Meta Cloud API resolved waba_id from the sign-in token', ['waba_id' => $wabaId]);

                    return (string) $wabaId;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Meta debug_token exception', ['error' => SensitiveDataRedactor::forLog($e->getMessage())]);
        }

        return null;
    }

    /** The app and configuration the dashboard must use for Meta's sign-in window (kept on the server so it always matches). */
    private const LEGACY_APP_ID = '1290604882561765';

    private const LEGACY_CONFIG_ID = '1513176547271129';

    public function embeddedConfig(): JsonResponse
    {
        $appId = (string) config('services.meta.app_id');
        $configId = (string) config('services.meta.embedded_signup_config_id');
        // The original app used to be hard-coded in the dashboard with its configuration; keep it working unchanged.
        if ($configId === '' && $appId === self::LEGACY_APP_ID) {
            $configId = self::LEGACY_CONFIG_ID;
        }

        return ApiResponse::success([
            'app_id' => $appId !== '' ? $appId : null,
            'config_id' => $configId !== '' ? $configId : null,
        ]);
    }

    /**
     * Switch back to Baileys QR transport.
     */
    public function switchToBaileys(Request $request): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        if (! $business) {
            return response()->json(['error' => 'No active business context'], 400);
        }

        if (! $business->hasFeature('baileys_gateway')) {
            return response()->json(['error' => 'Baileys Web Gateway is not enabled for this workspace. Please contact administrator.'], 403);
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
