<?php

namespace App\Services;

use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Events\WhatsAppConnectionUpdated;
use App\Models\Business;
use App\Models\WhatsAppConnection;
use Illuminate\Support\Facades\Log;

class WhatsAppService
{
    public function __construct(
        private readonly WhatsAppGateway $gateway
    ) {}

    public function getConnection(Business $business): WhatsAppConnection
    {
        return WhatsAppConnection::firstOrCreate(
            ['business_id' => $business->id],
            [
                'session_id' => $business->id,
                'status' => 'disconnected',
                'transport' => 'baileys',
            ]
        );
    }

    public function connect(Business $business): array
    {
        $connection = $this->getConnection($business);

        if (empty($connection->session_id)) {
            $connection->session_id = $business->id;
            $connection->save();
        }

        $connection->update([
            'status' => 'connecting',
            'last_error' => null,
        ]);

        $gatewayResponse = $this->gateway->connect($connection);

        if (isset($gatewayResponse['status'])) {
            $connection->update([
                'status' => $gatewayResponse['status'],
                'qr_code' => $gatewayResponse['qr'] ?? $connection->qr_code,
            ]);
        }

        event(new WhatsAppConnectionUpdated($connection));

        return [
            'status' => $connection->status,
            'qr_code' => $connection->qr_code,
            'phone' => $connection->display_phone_number,
            'session_id' => $connection->session_id,
        ];
    }

    public function getQr(Business $business): ?string
    {
        $connection = $this->getConnection($business);

        if ($connection->status === 'connected') {
            return null;
        }

        // If not connecting, trigger connect to refresh QR
        if ($connection->status !== 'qr_ready' && $connection->status !== 'connecting') {
            $this->connect($business);
            $connection->refresh();
        }

        return $connection->qr_code;
    }

    public function reconnect(Business $business): array
    {
        $connection = $this->getConnection($business);
        $connection->update([
            'status' => 'reconnecting',
        ]);

        $res = $this->gateway->reconnect($connection);

        if (isset($res['status']) && $res['status'] === 'failed') {
            $connection->update([
                'status' => 'failed',
                'last_error' => $res['error'] ?? 'Reconnection failed',
            ]);
        } elseif (isset($res['status']) && $res['status'] === 'connected') {
            $connection->update([
                'status' => 'connected',
                'last_error' => null,
                'last_seen_at' => now(),
            ]);
        } elseif (isset($res['status'])) {
            $connection->update([
                'status' => $res['status'],
                'last_error' => null,
            ]);
        }

        event(new WhatsAppConnectionUpdated($connection));

        return $res;
    }

    public function resolveTargetConnection(Business $business, ?string $connectionId = null): ?WhatsAppConnection
    {
        if ($connectionId) {
            return WhatsAppConnection::where('business_id', $business->id)->find($connectionId);
        }

        $connections = WhatsAppConnection::where('business_id', $business->id)->get();
        if ($connections->count() === 1) {
            return $connections->first();
        }

        if ($connections->isEmpty()) {
            return $this->getConnection($business);
        }

        Log::warning("Ambiguous WhatsApp connection target for business {$business->id}: multiple connections exist without specified connection_id");

        return null;
    }

    public function disconnect(Business $business, ?string $connectionId = null): bool
    {
        $connection = $this->resolveTargetConnection($business, $connectionId);
        if (! $connection) {
            return false;
        }

        try {
            $this->gateway->disconnect($connection);
        } catch (\Throwable $e) {
            Log::warning('WhatsApp gateway disconnect call failed', ['error' => $e->getMessage()]);
        }

        if ($connection->isMetaCloud()) {
            $connection->update([
                'status' => 'disconnected',
                'coex_status' => 'disconnected',
                'disconnected_at' => now(),
                'last_error' => null,
            ]);
        } else {
            $connection->update([
                'status' => 'disconnected',
                'qr_code' => null,
                'disconnected_at' => now(),
                'last_error' => null,
            ]);
        }

        event(new WhatsAppConnectionUpdated($connection));

        return true;
    }

    public function pause(Business $business, ?string $connectionId = null): bool
    {
        $connection = $this->resolveTargetConnection($business, $connectionId);
        if (! $connection || $connection->status !== 'connected') {
            return false;
        }

        $connection->update([
            'status' => 'paused',
        ]);

        event(new WhatsAppConnectionUpdated($connection));

        return true;
    }

    public function resume(Business $business, ?string $connectionId = null): bool
    {
        $connection = $this->resolveTargetConnection($business, $connectionId);
        if (! $connection || $connection->status !== 'paused') {
            return false;
        }

        $connection->update([
            'status' => 'connected',
        ]);

        event(new WhatsAppConnectionUpdated($connection));

        return true;
    }
}
