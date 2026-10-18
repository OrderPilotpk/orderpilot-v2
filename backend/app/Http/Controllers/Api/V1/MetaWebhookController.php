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
                    Log::info("Meta account uninstalled/removed event received for WABA: {$wabaId}, phone: {$phoneNumberId}");
                    $unsubConns = collect();

                    if ($phoneNumberId) {
                        $query = WhatsAppConnection::where('meta_phone_number_id', $phoneNumberId);
                        if ($wabaId) {
                            $query->where(function ($q) use ($wabaId) {
                                $q->whereNull('meta_waba_id')->orWhere('meta_waba_id', $wabaId);
                            });
                        }
                        $unsubConns = $query->get();
                    } elseif ($wabaId) {
                        $matching = WhatsAppConnection::where('meta_waba_id', $wabaId)->get();
                        if ($matching->count() === 1) {
                            $unsubConns = $matching;
                        } else {
                            Log::warning("Ambiguous shared-WABA uninstall event ignored to prevent wiping arbitrary connections", [
                                'waba_id' => $wabaId,
                                'matching_connections_count' => $matching->count(),
                            ]);
                            continue;
                        }
                    }

                    foreach ($unsubConns as $unsubConn) {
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

                // Resolve active WhatsApp Connection: prefer exact phone_number_id matching,
                // verify WABA consistency when present, and fail closed for ambiguous WABA-only events
                $connection = null;
                if ($phoneNumberId) {
                    $query = WhatsAppConnection::where('meta_phone_number_id', $phoneNumberId)
                        ->where('transport', 'meta_cloud')
                        ->where('status', '!=', 'disconnected');

                    if ($wabaId) {
                        $query->where(function ($q) use ($wabaId) {
                            $q->whereNull('meta_waba_id')->orWhere('meta_waba_id', $wabaId);
                        });
                    }

                    $matching = $query->get();
                    if ($matching->count() === 1) {
                        $connection = $matching->first();
                    } elseif ($matching->count() > 1) {
                        Log::warning("Ambiguous Meta webhook: multiple active connections match phone_number_id {$phoneNumberId}", [
                            'phone_number_id' => $phoneNumberId,
                            'waba_id' => $wabaId,
                        ]);
                        continue;
                    }
                } elseif ($wabaId) {
                    // Ambiguous WABA-only event: fail closed if shared across multiple connections
                    $wabaConnections = WhatsAppConnection::where('meta_waba_id', $wabaId)
                        ->where('transport', 'meta_cloud')
                        ->where('status', '!=', 'disconnected')
                        ->get();

                    if ($wabaConnections->count() === 1) {
                        $connection = $wabaConnections->first();
                    } else {
                        Log::warning("Ambiguous WABA-only Meta webhook ignored: found {$wabaConnections->count()} matching connections for WABA {$wabaId}", [
                            'waba_id' => $wabaId,
                        ]);
                        continue;
                    }
                }

                if (! $connection) {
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
                        $token = $connection->meta_access_token ?? env('META_SYSTEM_USER_TOKEN');
                        if ($token) {
                            try {
                                $phoneRes = \Illuminate\Support\Facades\Http::timeout(5)
                                    ->withToken($token)
                                    ->get("https://graph.facebook.com/v21.0/{$targetPhoneId}");
                                if ($phoneRes->successful()) {
                                    $displayPhone = $phoneRes->json('display_phone_number') ?? $phoneRes->json('verified_name');
                                }
                            } catch (\Throwable $e) {
                                Log::warning('Could not fetch display phone number in MetaWebhookController', ['error' => $e->getMessage()]);
                            }
                        }
                    }

                    $updateData = [
                        'status' => ($connection->status === 'paused') ? 'paused' : 'connected',
                        'coex_status' => 'linked',
                        'coex_enabled' => true,
                        'connected_at' => $connection->connected_at ?? now(),
                        'display_phone_number' => $displayPhone ?? $connection->display_phone_number ?? 'Meta Cloud Number',
                    ];
                    if ($wabaId) {
                        $updateData['meta_waba_id'] = $wabaId;
                    }
                    if ($phoneNumberId) {
                        $updateData['meta_phone_number_id'] = $phoneNumberId;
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

                        if ($msgType === 'text') {
                            $content = $msg['text']['body'] ?? '';
                        } elseif (isset($msg[$msgType]['caption'])) {
                            $content = $msg[$msgType]['caption'];
                        } elseif ($msgType === 'button') {
                            $content = $msg['button']['text'] ?? '';
                        } elseif ($msgType === 'interactive') {
                            $content = $msg['interactive']['button_reply']['title'] ?? $msg['interactive']['list_reply']['title'] ?? '';
                        }

                        $token = $connection->meta_access_token;
                        if (empty($token) || str_starts_with((string)$token, 'meta_access_token_')) {
                            $token = env('META_SYSTEM_USER_TOKEN');
                        }

                        $mediaStatus = null;
                        $resolvedMediaId = null;

                        if ($msgType === 'audio' || $msgType === 'voice') {
                            $mediaId = $msg['audio']['id'] ?? $msg['voice']['id'] ?? null;
                            $resolvedMediaId = $mediaId;
                            $mimeType = $msg['audio']['mime_type'] ?? $msg['voice']['mime_type'] ?? 'audio/ogg';

                            if ($mediaId) {
                                try {
                                    $downloaded = $this->metaCloudGateway->downloadMedia($mediaId, $token);
                                } catch (\Throwable $e) {
                                    Log::warning('Meta webhook audio download exception', ['media_id' => $mediaId, 'error' => $e->getMessage()]);
                                    $downloaded = null;
                                }
                                if ($downloaded) {
                                    $audioPayload = [
                                        'base64' => $downloaded['base64'],
                                        'mimeType' => $downloaded['mimeType'] ?? $mimeType,
                                        'seconds' => 0,
                                    ];
                                } else {
                                    $mediaStatus = 'download_failed';
                                }
                            }
                        } elseif ($msgType === 'image') {
                            $mediaId = $msg['image']['id'] ?? null;
                            $resolvedMediaId = $mediaId;
                            $mimeType = $msg['image']['mime_type'] ?? 'image/jpeg';

                            if ($mediaId) {
                                try {
                                    $downloaded = $this->metaCloudGateway->downloadMedia($mediaId, $token);
                                } catch (\Throwable $e) {
                                    Log::warning('Meta webhook image download exception', ['media_id' => $mediaId, 'error' => $e->getMessage()]);
                                    $downloaded = null;
                                }
                                if ($downloaded) {
                                    $imagePayload = [
                                        'base64' => $downloaded['base64'],
                                        'mimeType' => $downloaded['mimeType'] ?? $mimeType,
                                    ];
                                } else {
                                    $mediaStatus = 'download_failed';
                                }
                            }
                        } elseif ($msgType === 'document') {
                            $mediaId = $msg['document']['id'] ?? null;
                            $resolvedMediaId = $mediaId;
                            $mimeType = $msg['document']['mime_type'] ?? 'application/pdf';

                            if ($mediaId) {
                                try {
                                    $downloaded = $this->metaCloudGateway->downloadMedia($mediaId, $token);
                                } catch (\Throwable $e) {
                                    Log::warning('Meta webhook document download exception', ['media_id' => $mediaId, 'error' => $e->getMessage()]);
                                    $downloaded = null;
                                }
                                if ($downloaded) {
                                    $documentPayload = [
                                        'base64' => $downloaded['base64'],
                                        'mimeType' => $downloaded['mimeType'] ?? $mimeType,
                                    ];
                                } else {
                                    $mediaStatus = 'download_failed';
                                }
                            }
                        }

                        $canonicalEvent = [
                            'event_id' => $msg['id'],
                            'event_type' => 'message.received',
                            'connection_id' => (string) $connection->id,
                            'session_id' => $connection->session_id ?? (string) $connection->id,
                            'payload' => [
                                'connection_id' => (string) $connection->id,
                                'whatsapp_message_id' => $msg['id'],
                                'from_phone' => "+{$fromWaId}",
                                'remote_jid' => "{$fromWaId}@s.whatsapp.net",
                                'canonical_reply_jid' => "{$fromWaId}@s.whatsapp.net",
                                'content' => $content,
                                'push_name' => $pushName,
                                'message_type' => $msgType,
                                'media_url' => $msg[$msgType]['link'] ?? null,
                                'media_id' => $resolvedMediaId,
                                'media_status' => $mediaStatus,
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
                            'connection_id' => (string) $connection->id,
                            'session_id' => $connection->session_id ?? (string) $connection->id,
                            'payload' => [
                                'connection_id' => (string) $connection->id,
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
                        $canonicalEvent = [
                            'event_id' => $statusUpdate['id'] . '_' . ($statusUpdate['status'] ?? 'status'),
                            'event_type' => 'message.status',
                            'connection_id' => (string) $connection->id,
                            'session_id' => $connection->session_id ?? (string) $connection->id,
                            'payload' => [
                                'connection_id' => (string) $connection->id,
                                'whatsapp_message_id' => $statusUpdate['id'],
                                'status' => $statusUpdate['status'],
                                'recipient_id' => $statusUpdate['recipient_id'] ?? null,
                                'timestamp' => isset($statusUpdate['timestamp']) ? (int) $statusUpdate['timestamp'] : null,
                                'errors' => $statusUpdate['errors'] ?? null,
                                'error_code' => isset($statusUpdate['errors'][0]['code']) ? (int) $statusUpdate['errors'][0]['code'] : null,
                                'error' => isset($statusUpdate['errors'][0]['message']) ? $statusUpdate['errors'][0]['message'] : ($statusUpdate['errors'][0]['title'] ?? null),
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
}
