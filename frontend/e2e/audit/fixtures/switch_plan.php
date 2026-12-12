<?php
// LOCAL fixture only: moves the 'lock' restaurant to the plan named in PLAN_NAME (a published local package version).
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Illuminate\Support\Str;

abort_unless(app()->environment('local'), 1, 'local only');
$name = getenv('PLAN_NAME') ?: 'WhatsApp only';
$v = SubscriptionPlanVersion::query()->where('plan_id', SubscriptionPlan::query()->where('slug', 'pkg-'.Str::slug($name))->value('id'))->firstOrFail();
$b = Business::withoutGlobalScopes()->where('slug', 'like', 'int-loc-lock-%')->firstOrFail();
$s = BusinessSubscription::query()->where('business_id', $b->id)->where('current_guard', BusinessSubscription::GUARD_CURRENT)->firstOrFail();
$s->forceFill(['plan_id' => $v->plan_id, 'plan_version_id' => $v->id])->save();
$saved = [];
foreach (\DB::select("select name, sql from sqlite_master where type='trigger' and tbl_name='subscription_periods'") as $t) { \DB::statement("drop trigger \"{$t->name}\""); $saved[] = $t->sql; }
SubscriptionPeriod::query()->where('subscription_id', $s->id)->update(['plan_version_id' => $v->id]);
foreach ($saved as $sql) { \DB::unprepared($sql); }
\Illuminate\Support\Facades\Cache::flush();
echo "lock -> {$name}\n";
