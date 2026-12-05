<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Mail\Events\MessageSent;
use Throwable;

/**
 * A line in the e-mail log (SuperAdmin only): which mail went to which address, and whether it left. Never the body, link or code.
 * Writing a line must never break sending a mail, so every writer here swallows its own failure.
 */
class EmailLog extends Model
{
    use HasUuids, Prunable;

    public const RETENTION_DAYS = 90;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::RETENTION_DAYS));
    }

    /** A mail that left (the transport accepted it). Called from the MessageSent event. */
    public static function recordSent(MessageSent $event): void
    {
        try {
            $mailable = (string) ($event->data['__laravel_mailable'] ?? 'unknown');
            $id = $event->sent->getMessageId();
            foreach ($event->message->getTo() as $to) {
                static::create([
                    'mailable' => class_basename($mailable), 'to_email' => strtolower($to->getAddress()),
                    'subject' => mb_substr((string) $event->message->getSubject(), 0, 255), 'status' => 'sent',
                    'message_id' => $id !== null ? mb_substr($id, 0, 255) : null, 'created_at' => now(),
                ]);
            }
        } catch (Throwable) {
            // logging is best effort
        }
    }

    /** A queued mail that gave up after its last try. The error is the exception class and a short message, never a body. */
    public static function recordFailed(string $mailable, string $toEmail, Throwable $e): void
    {
        try {
            static::create([
                'mailable' => class_basename($mailable), 'to_email' => strtolower($toEmail), 'status' => 'failed',
                'error' => mb_substr(class_basename($e).': '.$e->getMessage(), 0, 300), 'created_at' => now(),
            ]);
        } catch (Throwable) {
            // logging is best effort
        }
    }
}
