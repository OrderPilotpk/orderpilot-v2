<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Onboarding\PublicPaygOffer;
use App\Domain\CommercialBilling\Plans\PlanCatalogRevision;
use App\Domain\CommercialBilling\Plans\PlanPresenter;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The public published-plans API: published + public plans only, revision-based ETag, short public cache. Read-only, unauthenticated.
 * It is deliberately not wired into any signup or marketing site in Phase 2.
 */
class PublicSubscriptionPlanController extends Controller
{
    public function __construct(private readonly PlanCatalogRevision $revision, private readonly PublicPaygOffer $payg) {}

    public function index(Request $request): JsonResponse|Response
    {
        // The revision is read BEFORE the plans: a concurrent publish can only make the body newer than its ETag, never older.
        $revision = $this->revision->current();
        // The ETag also follows the PAYG terms, so a changed commission or top-up rule can never hide behind a 304.
        $etag = '"'.trim($this->revision->etag($revision), '"').'-'.$this->payg->fingerprint().'"';
        $headers = ['ETag' => $etag, 'Cache-Control' => 'public, max-age=300', 'Vary' => 'Accept-Encoding'];

        if ($this->matches($request->header('If-None-Match'), $etag)) {
            return response('', 304, $headers);
        }

        if (! (bool) config('commercial_billing.monthly.plan_publication_enabled')) {
            // Rollout control off: nothing is public, whatever the tables hold. The ETag still follows the revision.
            return response()->json(['data' => ['currency' => 'PKR', 'revision' => $revision, 'plans' => [], 'payg' => $this->payg->terms()]], 200, $headers);
        }

        $plans = SubscriptionPlan::query()
            ->where('status', SubscriptionPlan::STATUS_PUBLISHED)->where('visibility', SubscriptionPlan::VISIBILITY_PUBLIC)
            ->orderBy('display_order')->orderBy('slug')->get();
        $versions = SubscriptionPlanVersion::query()->whereIn('id', $plans->pluck('current_version_id')->filter())
            ->where('status', SubscriptionPlanVersion::STATUS_PUBLISHED)->get()->keyBy('id');

        $payload = $plans->filter(fn (SubscriptionPlan $p) => $versions->has($p->current_version_id))
            ->map(fn (SubscriptionPlan $p) => PlanPresenter::publicPlan($p, $versions->get($p->current_version_id)))->values()->all();

        return response()->json(['data' => ['currency' => 'PKR', 'revision' => $revision, 'plans' => $payload, 'payg' => $this->payg->terms()]], 200, $headers);
    }

    private function matches(?string $header, string $etag): bool
    {
        if ($header === null || $header === '') {
            return false;
        }
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || $candidate === $etag || $candidate === 'W/'.$etag) {
                return true;
            }
        }

        return false;
    }
}
