<?php

namespace App\Services;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Events\WhatsAppConnectionUpdated;
use App\Models\Business;
use App\Models\WhatsAppConnection;
use Illuminate\Support\Str;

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
        $connection->update(['status' => 'reconnecting']);

        $res = $this->gateway->reconnect($connection);

        event(new WhatsAppConnectionUpdated($connection));

        return $res;
    }

    public function disconnect(Business $business): bool
    {
        $connection = $this->getConnection($business);

        $success = $this->gateway->disconnect($connection);

        $connection->update([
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
        ]);

        event(new WhatsAppConnectionUpdated($connection));

        return $success;
    }
}
