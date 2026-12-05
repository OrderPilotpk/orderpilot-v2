<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A person who switched off an optional e-mail category. A row means "do not send"; no row means "send". */
class EmailPreference extends Model
{
    use HasUuids;

    public const ONBOARDING = 'onboarding';

    protected $fillable = ['user_id', 'category', 'opted_out_at'];

    protected $casts = ['opted_out_at' => 'datetime'];

    public static function optedOut(string $userId, string $category): bool
    {
        return static::query()->where('user_id', $userId)->where('category', $category)->exists();
    }

    public static function optOut(string $userId, string $category): void
    {
        static::query()->firstOrCreate(['user_id' => $userId, 'category' => $category], ['opted_out_at' => now()]);
    }

    public static function optIn(string $userId, string $category): void
    {
        static::query()->where('user_id', $userId)->where('category', $category)->delete();
    }
}
