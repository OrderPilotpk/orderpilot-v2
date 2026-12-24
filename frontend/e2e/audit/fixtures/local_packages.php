<?php
// LOCAL fixture only (sqlite dev database): publishes the four packages of the brief and moves three local restaurants onto them.
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Illuminate\Support\Str;

abort_unless(app()->environment('local'), 1, 'local only');
$mk = function (string $name, int $order, array $features, int $price) {
    if ($old = SubscriptionPlan::query()->where('slug', 'pkg-'.Str::slug($name))->first()) { return SubscriptionPlanVersion::query()->find($old->current_version_id); }
    $plan = SubscriptionPlan::query()->create(['slug' => 'pkg-'.Str::slug($name), 'internal_name' => 'PKG '.$name, 'status' => 'published', 'visibility' => 'public', 'display_order' => $order, 'is_recommended' => false, 'ever_published' => true]);
    $v = SubscriptionPlanVersion::query()->create(['plan_id' => $plan->id, 'version' => 1, 'name' => $name, 'description' => $name.' package', 'price_minor' => $price, 'currency' => 'PKR', 'interval' => 'month', 'features' => $features, 'limits' => ['ai_daily_runs' => 100], 'status' => 'published', 'published_at' => now()]);
    $plan->update(['current_version_id' => $v->id]);

    return $v;
};
$wa = ['meta_cloud_api', 'whatsapp_gateway', 'ai_bot', 'order_placement', 'knowledge_faqs', 'menu_flyer_processing'];
$pk = ['WhatsApp only' => $mk('WhatsApp only', 11, $wa, 500000), 'QR and Web' => $mk('QR and Web', 12, ['public_storefront', 'web_ordering', 'table_ordering', 'website_customization'], 600000), 'Branded menu' => $mk('Branded menu', 13, ['public_storefront', 'website_customization'], 250000), 'Premium' => $mk('Premium', 14, array_merge($wa, ['analytics', 'public_storefront', 'web_ordering', 'table_ordering', 'website_customization']), 1200000)];
foreach (['lock' => 'WhatsApp only', 'svc' => 'Branded menu', 'svcpend' => 'QR and Web'] as $scenario => $name) {
    $b = Business::withoutGlobalScopes()->where('slug', 'like', "int-loc-{$scenario}-%")->firstOrFail();
    $v = $pk[$name];
    $s = BusinessSubscription::query()->where('business_id', $b->id)->where('current_guard', BusinessSubscription::GUARD_CURRENT)->firstOrFail();
    $s->forceFill(['plan_id' => $v->plan_id, 'plan_version_id' => $v->id])->save();
    foreach (\DB::select("select name, sql from sqlite_master where type='trigger' and tbl_name='subscription_periods'") as $t) { \DB::statement("drop trigger \"{$t->name}\""); $saved[] = $t->sql; }
    SubscriptionPeriod::query()->where('subscription_id', $s->id)->update(['plan_version_id' => $v->id]);
    foreach ($saved ?? [] as $sql) { \DB::unprepared($sql); } $saved = [];
    echo "{$scenario} -> {$name}\n";
}
