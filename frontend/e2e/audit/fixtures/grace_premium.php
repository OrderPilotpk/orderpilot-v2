<?php
// LOCAL fixture only (sqlite dev database): moves 'entitled' onto Premium and puts 'excactive' inside its 3-day grace window.
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;

abort_unless(app()->environment('local'), 1, 'local only');
$premium = SubscriptionPlanVersion::query()->where('plan_id', SubscriptionPlan::query()->where('slug', 'pkg-premium')->value('id'))->firstOrFail();
$rewrite = function (string $scenario, callable $fn) {
    $b = Business::withoutGlobalScopes()->where('slug', 'like', "int-loc-{$scenario}-%")->firstOrFail();
    $s = BusinessSubscription::query()->where('business_id', $b->id)->where('current_guard', BusinessSubscription::GUARD_CURRENT)->firstOrFail();
    $saved = [];
    foreach (\DB::select("select name, sql from sqlite_master where type='trigger' and tbl_name='subscription_periods'") as $t) { \DB::statement("drop trigger \"{$t->name}\""); $saved[] = $t->sql; }
    $fn($s);
    foreach ($saved as $sql) { \DB::unprepared($sql); }
};
$rewrite('entitled', function ($s) use ($premium) {
    $s->forceFill(['plan_id' => $premium->plan_id, 'plan_version_id' => $premium->id])->save();
    SubscriptionPeriod::query()->where('subscription_id', $s->id)->update(['plan_version_id' => $premium->id]);
    echo "entitled -> Premium\n";
});
$rewrite('excactive', function ($s) {
    $end = now()->subHours(30);
    SubscriptionPeriod::query()->where('subscription_id', $s->id)->update(['starts_at' => $end->copy()->subDays(30), 'ends_at' => $end]);
    echo "excactive -> grace, period ended {$end}\n";
});
