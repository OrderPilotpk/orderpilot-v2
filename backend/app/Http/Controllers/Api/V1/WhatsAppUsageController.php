<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\WhatsApp\Billing\MetaReportedUsage;
use App\Domain\WhatsApp\Billing\WhatsAppUsageLedger;
use App\Http\Controllers\Controller;
use App\Models\WhatsAppNumberBillingOwner;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The restaurant's own WhatsApp usage (plan §6.4): per business number, delivered messages by category, free vs billable,
 * the free service allowance used, and ESTIMATED Meta charges with who Meta bills. Only its own numbers; never OrderPilot's
 * costs or margin; nothing is charged to its wallet.
 */
class WhatsAppUsageController extends Controller
{
    public function __construct(private readonly WhatsAppUsageLedger $usage, private readonly MetaReportedUsage $meta) {}

    public function show(Request $request): JsonResponse
    {
        $businessId = (string) CurrentBusinessResolver::id();
        $request->validate(['period_start' => ['nullable', 'date'], 'period_end' => ['nullable', 'date']]);
        $start = $request->filled('period_start') ? Carbon::parse((string) $request->query('period_start'))->utc() : Carbon::now('UTC')->startOfMonth();
        $end = $request->filled('period_end') ? Carbon::parse((string) $request->query('period_end'))->utc() : $start->copy()->addMonth();
        abort_if(! $end->greaterThan($start) || $start->diffInDays($end) > 366, 422, 'The period must end after it starts and be at most 366 days.');

        $row = $this->usage->summarize($start, $end, $businessId)[$businessId] ?? $this->usage->emptySummary($this->usage->coverage($start, $end));
        $numbers = array_map(fn (array $n) => [
            'phone_number_id' => $n['phone_number_id'],
            'delivered' => $n['delivered'], 'delivered_by_category' => $n['delivered_by_category'],
            'free' => $n['free'], 'free_by_reason' => $n['free_by_reason'],
            'billable' => $n['billable'], 'billable_by_category' => $n['billable_by_category'],
            'unknown_pricing' => $n['unknown_pricing'], 'conflicting_pricing' => $n['conflicting_pricing'], 'failed_not_delivered' => $n['failed_not_delivered'],
            'free_service_allowance' => $n['months'],
            'estimated_meta_charges' => $n['cost']['by_currency'],
            'estimated_complete' => $n['cost']['estimated_complete'],
            'meta_bills' => $this->whoPays($n['owners_seen']),
        ], $row['numbers']);
        // Meta's own counts (pricing analytics) fill in what the delivery-report webhooks did not see, e.g. messages sent before
        // capture was switched on; per category the larger figure wins, so nothing is counted twice.
        $numbers = $this->meta->merge($numbers, $businessId, $start, $end, $this->usage->allowancePerNumberMonth());

        return ApiResponse::success([
            'period' => ['start' => $start->toIso8601String(), 'end' => $end->toIso8601String(), 'semantics' => '[start,end)'],
            'numbers' => $numbers,
            'evidence_coverage' => ['status' => $row['evidence_coverage']['status'], 'complete' => $row['evidence_coverage']['complete'], 'note' => $row['evidence_coverage']['note']],
            'charged_to_wallet' => false,
            'note' => 'Estimates from Meta\'s published rates and Meta\'s delivery reports; Meta\'s invoice is the final amount. Nothing here is charged to your OrderPilot wallet.',
        ]);
    }

    /** @param  list<string>  $owners */
    private function whoPays(array $owners): string
    {
        return match (true) {
            $owners === [WhatsAppNumberBillingOwner::OWNER_RESTAURANT_DIRECT] => 'you_directly',
            $owners === [WhatsAppNumberBillingOwner::OWNER_ORDERPILOT] => 'orderpilot',
            default => 'not_confirmed',
        };
    }
}
