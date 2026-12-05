<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\EmailLog;
use App\Models\EmailSuppression;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Brevo's transactional webhook (Phase 2c): what happened to a mail after we handed it over (bounced, blocked, spam complaint,
 * unsubscribed). Each event becomes a line in the e-mail log; a hard bounce, invalid address, block, spam complaint or unsubscribe
 * also puts the address on the suppression list so notices stop going to it. A soft bounce is only logged.
 *
 * Authentication: the shared secret configured in services.brevo.webhook_secret, sent by Brevo as a custom header
 * (`X-Webhook-Secret`) or as `Authorization: Bearer`. Without a configured secret the route answers 404, so it cannot be used by anyone.
 * Event names and field names are from Brevo's documentation (event, email, message-id, reason, subject).
 */
class BrevoWebhookController extends Controller
{
    /** Brevo event name => [status in the e-mail log (max 12 characters), suppression reason or null]. */
    private const EVENTS = [
        'hard_bounce' => ['hard_bounce', 'hard_bounce'],
        'soft_bounce' => ['soft_bounce', null],
        'invalid_email' => ['invalid', 'invalid_email'],
        'blocked' => ['blocked', 'blocked'],
        'spam' => ['spam', 'spam'],
        'unsubscribed' => ['unsubscribed', 'unsubscribed'],
        'error' => ['error', null],
    ];

    public function handle(Request $request): JsonResponse
    {
        $secret = (string) config('services.brevo.webhook_secret');
        if ($secret === '') {
            abort(404);
        }
        $given = (string) ($request->header('X-Webhook-Secret') ?: preg_replace('/^Bearer\s+/i', '', (string) $request->header('Authorization')));
        if ($given === '' || ! hash_equals($secret, $given)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $payload = $request->json()->all();
        $events = isset($payload['event']) ? [$payload] : array_values(array_filter($payload, 'is_array'));
        $handled = 0;
        foreach ($events as $event) {
            $handled += $this->one($event) ? 1 : 0;
        }

        return response()->json(['handled' => $handled]);
    }

    /** @param  array<string, mixed>  $event */
    private function one(array $event): bool
    {
        $map = self::EVENTS[(string) ($event['event'] ?? '')] ?? null;
        $email = strtolower(trim((string) ($event['email'] ?? '')));
        if ($map === null || $email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;   // delivered / opened / clicked and anything unknown are not kept
        }
        $reason = isset($event['reason']) ? mb_substr((string) $event['reason'], 0, 300) : null;
        EmailLog::create([
            'mailable' => 'Brevo', 'to_email' => $email, 'subject' => isset($event['subject']) ? mb_substr((string) $event['subject'], 0, 255) : null,
            'status' => $map[0], 'message_id' => isset($event['message-id']) ? mb_substr((string) $event['message-id'], 0, 255) : null,
            'error' => $reason, 'created_at' => now(),
        ]);
        if ($map[1] !== null) {
            EmailSuppression::remember($email, $map[1], $reason);
        }

        return true;
    }
}
