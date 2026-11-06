<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Agent\BusinessIncidentService;
use App\Domain\WhatsApp\Services\MetaCloudGateway;
use App\Http\Controllers\Controller;
use App\Models\BusinessIncident;
use App\Models\WhatsAppConnection;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SuperAdmin > Business Issues: which restaurant has which problem right now. The restaurant only ever sees a generic
 * message; the technical detail is here.
 */
class BusinessIssueController extends Controller
{
    private const RECENTLY_RESOLVED_DAYS = 7;

    public function index(Request $request): JsonResponse
    {
        $open = BusinessIncident::with('business:id,name,slug')
            ->whereNull('resolved_at')
            ->orderByDesc('last_seen_at')
            ->limit(200)
            ->get()
            ->map(fn (BusinessIncident $i) => $this->present($i));

        // A restaurant whose WhatsApp access was refused cannot receive anything: always an issue while it lasts.
        $whatsapp = WhatsAppConnection::withoutGlobalScopes()
            ->where('last_error', 'like', MetaCloudGateway::TOKEN_INVALID_PREFIX.'%')
            ->with('business:id,name,slug')
            ->get()
            ->map(fn (WhatsAppConnection $c) => [
                'id' => 'wa-'.$c->id,
                'business_id' => (string) $c->business_id,
                'business_name' => (string) ($c->business?->name ?? 'Unknown restaurant'),
                'kind' => 'whatsapp_token_invalid',
                'title' => 'WhatsApp access was refused: customers get no replies',
                'technical_detail' => mb_substr((string) $c->last_error, 0, 400),
                'occurrences' => 1,
                'first_seen_at' => $c->updated_at?->toIso8601String(),
                'last_seen_at' => $c->updated_at?->toIso8601String(),
                'resolvable' => false,
            ]);

        $resolved = BusinessIncident::with('business:id,name,slug')
            ->whereNotNull('resolved_at')
            ->where('resolved_at', '>=', now()->subDays(self::RECENTLY_RESOLVED_DAYS))
            ->orderByDesc('resolved_at')
            ->limit(50)
            ->get()
            ->map(fn (BusinessIncident $i) => $this->present($i) + ['resolved_at' => $i->resolved_at?->toIso8601String(), 'resolved_by' => $i->resolved_by]);

        $items = $whatsapp->concat($open)->values();

        return ApiResponse::success([
            'open_count' => $items->count(),
            'businesses_affected' => $items->pluck('business_id')->unique()->count(),
            'open' => $items,
            'recently_resolved' => $resolved->values(),
        ]);
    }

    public function resolve(string $incident): JsonResponse
    {
        $row = BusinessIncident::findOrFail($incident);
        if ($row->resolved_at === null) {
            $row->update(['resolved_at' => now(), 'resolved_by' => 'admin']);
        }

        return ApiResponse::success(['resolved' => true]);
    }

    /** @return array<string, mixed> */
    private function present(BusinessIncident $i): array
    {
        return [
            'id' => (string) $i->id,
            'business_id' => (string) $i->business_id,
            'business_name' => (string) ($i->business?->name ?? 'Unknown restaurant'),
            'kind' => $i->kind,
            'title' => BusinessIncidentService::title($i->kind),
            'technical_detail' => $i->technical_detail,
            'occurrences' => $i->occurrences,
            'first_seen_at' => $i->first_seen_at?->toIso8601String(),
            'last_seen_at' => $i->last_seen_at?->toIso8601String(),
            'resolvable' => true,
        ];
    }
}
