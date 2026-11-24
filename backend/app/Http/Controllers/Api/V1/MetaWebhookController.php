<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\WhatsAppConnection;
use App\Services\GatewayEventProcessor;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class MetaWebhookController extends Controller
{
    public function __construct(
        private readonly GatewayEventProcessor $eventProcessor,
        private readonly \App\Domain\WhatsApp\Services\MetaCloudGateway $metaCloudGateway
    ) {}

    /**
     * The one active Meta Cloud connection an event can be attributed to, from authoritative identifiers only.
     *
     * - With a phone_number_id: the connection that owns exactly that number. A WABA never substitutes for it
     *   (a WABA can hold numbers this platform has not linked), and a stored WABA that disagrees with the
     *   event's WABA makes the event unattributable.
     * - Without one: only when exactly one active connection owns the WABA.
     * Anything ambiguous or unmatched yields null, so the event is ignored rather than guessed.
     */
    private function resolveConnection(?string $phoneNumberId, ?string $wabaId): ?WhatsAppConnection
    {
        $active = WhatsAppConnection::where('transport', 'meta_cloud')->where('status', '!=', 'disconnected');

        if ($phoneNumberId) {
            $matches = (clone $active)->where('meta_phone_number_id', $phoneNumberId)->limit(2)->get();
            if ($matches->count() !== 1) {
                return null;
            }
            $connection = $matches->first();
            if ($wabaId && ! empty($connection->meta_waba_id) && $connection->meta_waba_id !== $wabaId) {
                Log::warning('Meta webhook ignored: the event\'s WABA does not match the connection that owns the phone number.', [
                    'connection_id' => $connection->id,
                ]);

                return null;
            }

            return $connection;
        }

        if ($wabaId) {
            $matches = $active->where('meta_waba_id', $wabaId)->limit(2)->get();

            return $matches->count() === 1 ? $matches->first() : null;
        }

        return null;
    }

    /**
     * Handle Meta Webhook Verification (GET request).
     */
    public function verify(Request $request): Response
    {
        $mode = $request->query('hub_mode', $request->query('hub.mode'));
        $token = $request->query('hub_verify_token', $request->query('hub.verify_token'));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));

        $expectedToken = config('services.meta.webhook_verify_token');

        // Fail closed if verify token is not explicitly configured or token query is missing
        if (empty($expectedToken) || empty($token)) {
            Log::warning('Meta Webhook verification failed: verify token is not configured or missing');
            return response('Forbidden', 403);
        }

        if ($mode === 'subscribe' && hash_equals((string) $expectedToken, (string) $token)) {
            Log::info('Meta Webhook verified successfully');
            return response($challenge, 200)->header('Content-Type', 'text/plain');
        }

        Log::warning('Meta Webhook verification failed: token mismatch or invalid mode', [
            'mode' => $mode,
        ]);

        return response('Forbidden', 403);
    }

    /**
     * Handle Meta Incoming Webhook Events (POST request).
     * Cryptographically authenticated using X-Hub-Signature-256 over raw body.
     */
    public function handle(Request $request)
    {
        $appSecret = config('services.meta.app_secret');

        // Fail closed if app secret is not explicitly configured
        if (empty($appSecret)) {
            Log::warning('Meta Webhook rejected: META_APP_SECRET is not configured.');
            return response()->json(['error' => 'Webhook secret not configured'], 403);
        }

        $signature = $request->header('X-Hub-Signature-256');
        if (empty($signature)) {
            Log::warning('Meta Webhook rejected: Missing X-Hub-Signature-256 header.');
            return response()->json(['error' => 'Missing signature'], 403);
        }

        $rawBody = $request->getContent();
        $expectedSignature = 'sha256=' . hash_hmac('sha256', $rawBody, $appSecret);

        if (!hash_equals($expectedSignature, $signature)) {
            Log::warning('Meta Webhook rejected: Invalid signature.');
            return response()->json(['error' => 'Invalid signature'], 403);
        }

        // Parse payload after cryptographic signature validation
        $data = json_decode($rawBody, true);
        if (!is_array($data)) {
            $data = $request->all();
        }

        $requestId = (string) \Illuminate\Support\Str::uuid();
        $eventType = $data['object'] ?? 'unknown';

        Log::info('Meta Webhook authenticated', [
            'request_id' => $requestId,
            'event_type' => $eventType,
        ]);

        if (($data['object'] ?? '') !== 'whatsapp_business_account') {
            return response()->json(['status' => 'ignored', 'reason' => 'invalid_object']);
        }

        $entries = $data['entry'] ?? [];

        foreach ($entries as $entry) {
            $wabaId = $entry['id'] ?? null;
            $changes = $entry['changes'] ?? [];

            foreach ($changes as $change) {
                $field = $change['field'] ?? '';
                $value = $change['value'] ?? [];
                $phoneNumberId = $value['metadata']['phone_number_id'] ?? $value['phone_number_id'] ?? null;

                $accountEvent = $value['event'] ?? $value['event_type'] ?? null;
                if ($accountEvent === 'PARTNER_APP_UNINSTALLED' || $accountEvent === 'PARTNER_REMOVED') {
                    Log::info("Meta account uninstalled/removed event received for WABA: {$wabaId}");
                    $unsubConn = $this->resolveConnection($phoneNumberId, $wabaId);

                    if ($unsubConn) {
                        $unsubConn->update([
                            'status' => 'disconnected',
                            'coex_status' => 'disconnected',
                            'display_phone_number' => null,
                            'phone_number_id' => null,
                            'meta_waba_id' => null,
                            'meta_phone_number_id' => null,
                            'meta_access_token' => null,
                            'disconnected_at' => now(),
                        ]);
                        event(new \App\Events\WhatsAppConnectionUpdated($unsubConn));
                    }
                    continue;
                }

                // Resolve the one active connection this event is attributable to (see resolveConnection()).
                $connection = $this->resolveConnection($phoneNumberId, $wabaId);

                if (!$connection) {
                    Log::info("Meta webhook ignored for unlinked or disconnected phone_number_id: {$phoneNumberId} / waba_id: {$wabaId}");
                    continue;
                }

                Log::info("Meta webhook resolved connection", [
                    'request_id' => $requestId,
                    'connection_id' => $connection->id,
                    'business_id' => $connection->business_id,
                ]);

                if ($connection) {
                    $displayPhone = $connection->display_phone_number;
                    if (empty($displayPhone) && ($phoneNumberId || $connection->meta_phone_number_id)) {
                        $targetPhoneId = $phoneNumberId ?? $connection->meta_phone_number_id;
                        $token = $this->metaCloudGateway->tokenFor($connection);
                        if ($token) {
                            try {
                                $phoneRes = \Illuminate\Support\Facades\Http::timeout(5)
                                    ->withToken($token)
                                    ->get("https://graph.facebook.com/v21.0/{$targetPhoneId}");
                                if ($phoneRes->successful()) {
                                    $displayPhone = $phoneRes->json('display_phone_number') ?? $phoneRes->json('verified_name');
                                }
                            } catch (\Throwable $e) {
                                Log::warning('Could not fetch display phone number in MetaWebhookController', ['error' => \App\Services\SensitiveDataRedactor::forLog($e->getMessage())]);
                            }
                        }
                    }

                    $updateData = [
                        'status' => 'connected',
                        'coex_status' => 'linked',
                        'coex_enabled' => true,
                        'connected_at' => $connection->connected_at ?? now(),
                        'display_phone_number' => $displayPhone ?? $connection->display_phone_number ?? 'Meta Cloud Number',
                    ];
                    // Identifiers are fill-only. The connection was matched on them, so an event never
                    // changes a stored phone number or WABA (that would re-point the tenant's number).
                    if ($wabaId && empty($connection->meta_waba_id)) {
                        $updateData['meta_waba_id'] = $wabaId;
                    }
                    if ($phoneNumberId && empty($connection->phone_number_id)) {
                        $updateData['phone_number_id'] = $phoneNumberId;
                    }
                    $connection->update($updateData);

                    event(new \App\Events\WhatsAppConnectionUpdated($connection));
                }

                // Handle Inbound Customer Messages
                if (!empty($value['messages'])) {
                    $contacts = collect($value['contacts'] ?? []);

                    foreach ($value['messages'] as $msg) {
                        $fromWaId = $msg['from'] ?? null;
                        $contact = $contacts->firstWhere('wa_id', $fromWaId);
                        $pushName = $contact['profile']['name'] ?? '';

                        $content = '';
                        $msgType = $msg['type'] ?? 'text';
                        $audioPayload = null;
                        $imagePayload = null;
                        $documentPayload = null;

                        // A reaction or a sticker is a social gesture, not a request: nothing to store, answer or flag.
                        if (in_array($msgType, ['reaction', 'sticker'], true)) {
                            Log::info('Meta webhook: '.$msgType.' ignored.', ['connection_id' => $connection->id]);

                            continue;
                        }

                        if ($msgType === 'text') {
                            $content = $msg['text']['body'] ?? '';
                        } elseif ($msgType === 'location') {
                            // A shared pin is the customer's address: hand it over as text the bot can read and use.
                            $loc = (array) ($msg['location'] ?? []);
                            $label = trim(implode(', ', array_filter([trim((string) ($loc['name'] ?? '')), trim((string) ($loc['address'] ?? ''))])));
                            $lat = $loc['latitude'] ?? null;
                            $lng = $loc['longitude'] ?? null;
                            $link = is_numeric($lat) && is_numeric($lng) ? 'https://maps.google.com/?q='.$lat.','.$lng : '';
                            $content = trim('My location: '.($label !== '' ? $label.' ' : '').$link);
                        } elseif (isset($msg[$msgType]['caption'])) {
                            $content = $msg[$msgType]['caption'];
                        } elseif ($msgType === 'button') {
                            $content = $msg['button']['text'] ?? '';
                        } elseif ($msgType === 'interactive') {
                            $content = $msg['interactive']['button_reply']['title'] ?? $msg['interactive']['list_reply']['title'] ?? '';
                        }

                        $token = $this->metaCloudGateway->tokenFor($connection);

                        if ($msgType === 'audio' || $msgType === 'voice') {
                            $mediaId = $msg['audio']['id'] ?? $msg['voice']['id'] ?? null;
                            $mimeType = $msg['audio']['mime_type'] ?? $msg['voice']['mime_type'] ?? 'audio/ogg';

                            if ($mediaId) {
                                $downloaded = $this->metaCloudGateway->downloadMedia($mediaId, $token);
                                if ($downloaded) {
                                    $audioPayload = [
                                        'base64' => $downloaded['base64'],
                                        'mimeType' => $downloaded['mimeType'] ?? $mimeType,
                                        'seconds' => 0,
                                    ];
                                }
                            }
                        } elseif ($msgType === 'image') {
                            $mediaId = $msg['image']['id'] ?? null;
                            $mimeType = $msg['image']['mime_type'] ?? 'image/jpeg';

                            if ($mediaId) {
                                $downloaded = $this->metaCloudGateway->downloadMedia($mediaId, $token);
                                if ($downloaded) {
                                    $imagePayload = [
                                        'base64' => $downloaded['base64'],
                                        'mimeType' => $downloaded['mimeType'] ?? $mimeType,
                                    ];
                                }
                            }
                        } elseif ($msgType === 'document') {
                            $mediaId = $msg['document']['id'] ?? null;
                            $mimeType = $msg['document']['mime_type'] ?? 'application/pdf';

                            if ($mediaId) {
                                $downloaded = $this->metaCloudGateway->downloadMedia($mediaId, $token);
                                if ($downloaded) {
                                    $documentPayload = [
                                        'base64' => $downloaded['base64'],
                                        'mimeType' => $downloaded['mimeType'] ?? $mimeType,
                                    ];
                                }
                            }
                        }

                        $canonicalEvent = [
                            'event_id' => $msg['id'],
                            'event_type' => 'message.received',
                            'session_id' => $connection->session_id ?? $connection->business_id,
                            'payload' => [
                                'whatsapp_message_id' => $msg['id'],
                                'from_phone' => "+{$fromWaId}",
                                'remote_jid' => "{$fromWaId}@s.whatsapp.net",
                                'canonical_reply_jid' => "{$fromWaId}@s.whatsapp.net",
                                'content' => $content,
                                'push_name' => $pushName,
                                'message_type' => $msgType,
                                'media_url' => $msg[$msgType]['link'] ?? null,
                                'audio' => $audioPayload,
                                'image' => $imagePayload,
                                'document' => $documentPayload,
                                'direction' => 'inbound',
                                'raw' => $msg,
                            ],
                        ];

                        $this->eventProcessor->process($canonicalEvent);
                    }
                }

                // Handle Coexistence SMB Message Echoes (messages sent from mobile phone app)
                $echoes = $value['smb_message_echoes'] ?? $value['message_echoes'] ?? [];
                if (!empty($echoes)) {
                    foreach ($echoes as $echo) {
                        $toPhone = $echo['to'] ?? null;
                        $content = '';
                        $msgType = $echo['type'] ?? 'text';

                        if ($msgType === 'text') {
                            $content = $echo['text']['body'] ?? '';
                        } elseif (isset($echo[$msgType]['caption'])) {
                            $content = $echo[$msgType]['caption'];
                        }

                        $canonicalEvent = [
                            'event_id' => $echo['id'],
                            'event_type' => 'message.received',
                            'session_id' => $connection->session_id ?? $connection->business_id,
                            'payload' => [
                                'whatsapp_message_id' => $echo['id'],
                                'from_phone' => "+{$toPhone}",
                                'to_phone' => "+{$toPhone}",
                                'remote_jid' => "{$toPhone}@s.whatsapp.net",
                                'canonical_reply_jid' => "{$toPhone}@s.whatsapp.net",
                                'content' => $content,
                                'push_name' => 'Store Owner (Mobile App)',
                                'message_type' => $msgType,
                                'direction' => 'outbound',
                                'sender_type' => 'operator',
                                'from_me' => true,
                                'is_echo' => true,
                                'raw' => $echo,
                            ],
                        ];

                        $this->eventProcessor->process($canonicalEvent);
                    }
                }

                // Handle Delivery / Read Statuses
                if (!empty($value['statuses'])) {
                    foreach ($value['statuses'] as $statusUpdate) {
                        if (is_array($statusUpdate)) {
                            $this->captureBillingStatus($connection, $phoneNumberId, $statusUpdate);
                        }

                        $canonicalEvent = [
                            'event_id' => $statusUpdate['id'] . '_' . ($statusUpdate['status'] ?? 'status'),
                            'event_type' => 'message.status',
                            'session_id' => $connection->session_id ?? $connection->business_id,
                            'payload' => [
                                'whatsapp_message_id' => $statusUpdate['id'],
                                'status' => $statusUpdate['status'],
                                'recipient_id' => $statusUpdate['recipient_id'] ?? null,
                                'raw' => $statusUpdate,
                            ],
                        ];

                        $this->eventProcessor->process($canonicalEvent);
                    }
                }
            }
        }

        return response()->json(['status' => 'success']);
    }

    /**
     * Keeps the billing facts of one status (capture only, see MetaBillingStatusRecorder). It must never change how the
     * webhook is processed: a failure is logged without customer data and the status is still handled as before.
     */
    private function captureBillingStatus(WhatsAppConnection $connection, ?string $phoneNumberId, array $statusUpdate): void
    {
        try {
            app(\App\Domain\WhatsApp\Services\MetaBillingStatusRecorder::class)->record($connection, $phoneNumberId, $statusUpdate);
        } catch (\Throwable $e) {
            Log::warning('META_BILLING_CAPTURE_FAILED: a Meta status billing fact could not be stored.', [
                'business_id' => $connection->business_id,
                'connection_id' => $connection->id,
                'error' => class_basename($e),
            ]);
        }
    }
}
