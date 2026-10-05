<?php

namespace App\Domain\AI\Runtime;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class ManagedGeminiCredentialService
{
    private const STATUS_KEY = 'ai.managed_credential_status';

    public function status(): array
    {
        $configured = trim((string) config('ai.gemini.api_key', '')) !== '';
        $record = DB::table('system_settings')->where('key', self::STATUS_KEY)->first();
        $metadata = $record ? json_decode((string) $record->value, true) : [];

        return [
            'configured' => $configured,
            'status' => $configured ? ($metadata['status'] ?? 'unverified') : 'missing',
            'source' => 'aws_secrets_manager',
            'last_four' => null,
            'last_verified_at' => $metadata['last_verified_at'] ?? null,
            'rotation_mode' => 'operator_managed',
        ];
    }

    public function test(): array
    {
        $key = trim((string) config('ai.gemini.api_key', ''));
        if ($key === '') {
            throw new \RuntimeException('The managed Gemini credential is not configured.');
        }
        $response = Http::timeout(10)->withHeaders(['x-goog-api-key' => $key, 'Accept' => 'application/json'])
            ->get('https://generativelanguage.googleapis.com/v1beta/models', ['pageSize' => 1]);
        $status = $response->successful() ? 'connected' : 'error';
        $metadata = ['status' => $status, 'last_verified_at' => now()->toIso8601String()];
        DB::table('system_settings')->updateOrInsert(['key' => self::STATUS_KEY], ['value' => json_encode($metadata), 'created_at' => now(), 'updated_at' => now()]);
        if (! $response->successful()) {
            throw new \RuntimeException('The managed Gemini connection test failed.');
        }

        return $this->status();
    }
}
