<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** An address OrderPilot must stop sending notices to (see the migration). Reads and writes are by lower-cased address. */
class EmailSuppression extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
    }

    public static function blocks(string $email): bool
    {
        return static::query()->where('email', strtolower(trim($email)))->exists();
    }

    public static function remember(string $email, string $reason, ?string $detail): void
    {
        $email = strtolower(trim($email));
        $row = static::query()->where('email', $email)->first();
        if ($row === null) {
            static::create(['email' => $email, 'reason' => $reason, 'detail' => $detail !== null ? mb_substr($detail, 0, 300) : null, 'first_seen_at' => now(), 'last_seen_at' => now()]);

            return;
        }
        $row->update(['reason' => $reason, 'detail' => $detail !== null ? mb_substr($detail, 0, 300) : $row->detail, 'last_seen_at' => now()]);
    }
}
