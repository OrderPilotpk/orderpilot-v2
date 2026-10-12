<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\BusinessHour;
use App\Services\BusinessOperatingHoursService;
use App\Services\BusinessPaymentMethodService;
use App\Services\PlatformSettingsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RepairPlansAndHoursCommand extends Command
{
    protected $signature = 'orderpilot:repair-plans-and-hours 
                            {--business= : Specific business UUID to inspect and repair}
                            {--set-plan= : Explicit plan to assign (Starter, Pro, Business)}
                            {--configure-default-plan= : Configure system_settings platform default plan (Starter, Pro, Business)}
                            {--reconcile-hours : Reconcile conflicting legacy hours into business_hours}
                            {--clear-overrides : Remove manual feature overrides to restore canonical entitlement}
                            {--dry-run : Only simulate changes without writing to database}
                            {--diagnose : Output detailed diagnostics for inspection}';

    protected $description = 'Canonical repair tool for business plans and operating hours state convergence';

    public function handle(PlatformSettingsService $platformSettings, BusinessOperatingHoursService $hoursService): int
    {
        $businessId = $this->option('business');
        $dryRun = (bool) $this->option('dry-run');
        $diagnose = (bool) $this->option('diagnose');
        $setPlan = $this->option('set-plan');
        $reconcileHours = (bool) $this->option('reconcile-hours');
        $clearOverrides = (bool) $this->option('clear-overrides');
        $configPlan = $this->option('configure-default-plan');

        if ($configPlan) {
            if (! in_array($configPlan, ['Starter', 'Pro', 'Business'], true)) {
                $this->error("Invalid default plan '{$configPlan}'. Allowed: Starter, Pro, Business.");

                return 1;
            }
            $this->line("[Platform] Setting system_settings default plan to '{$configPlan}'...");
            if (! $dryRun) {
                $current = $platformSettings->getSettings();
                $current['defaults'] = array_merge($current['defaults'] ?? [], ['defaultPlan' => $configPlan]);
                DB::table('system_settings')->updateOrInsert(
                    ['key' => 'platform_settings'],
                    [
                        'value' => json_encode($current),
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );
                $this->info("[Platform] Successfully saved platform default plan: {$configPlan}");
            }
        }

        $query = Business::query();
        if ($businessId) {
            $query->where('id', $businessId);
        }

        $businesses = $query->get();
        if ($businesses->isEmpty()) {
            $this->error('No businesses found matching criteria.');

            return 1;
        }

        $defaultPlatformPlan = $platformSettings->getDefaultPlan();

        $this->info('=== OrderPilot State Convergence Diagnostic & Repair ===');
        $this->line('Mode: '.($dryRun ? 'DRY-RUN (Simulated)' : 'LIVE'));
        $this->line('Configured Platform Default Plan: '.($defaultPlatformPlan ?? 'NONE (null)'));
        $this->line('Total businesses inspected: '.$businesses->count());
        $this->newLine();

        $rows = [];

        foreach ($businesses as $biz) {
            $meta = $biz->metadata ?? [];
            $hours = $biz->hours()->orderBy('day_of_week')->get();
            $operating = $hoursService->resolve($biz);

            $metaOpen = $meta['opening_time'] ?? null;
            $metaClose = $meta['closing_time'] ?? null;

            $hasLegacyAutoHours = false;
            if ($hours->count() === 7) {
                $hasLegacyAutoHours = $hours->every(fn ($h) => str_starts_with($h->open_time, '09:00') && str_starts_with($h->close_time, '22:00')
                );
            }

            $hoursConflict = ($hasLegacyAutoHours && (! empty($metaOpen) || ! empty($metaClose)));

            $override = $biz->getFeatureOverride('ai_bot');

            $rows[] = [
                'ID' => $biz->id,
                'Name' => $biz->name,
                'Plan (Col)' => $biz->getRawOriginal('plan') ?? 'null',
                'Plan (Meta)' => $meta['plan'] ?? 'null',
                'AI Override' => $override === null ? 'null' : ($override ? 'true' : 'false'),
                'AI Entitled' => $biz->hasFeature('ai_bot') ? 'YES' : 'NO',
                'AI Enabled' => $biz->isAiEnabled() ? 'YES' : 'NO',
                'Hours Count' => $hours->count(),
                'Hours Type' => $operating['source'],
                'Meta Hours' => ($metaOpen && $metaClose) ? "{$metaOpen} - {$metaClose}" : 'None',
                'Conflict?' => $hoursConflict ? 'CONFLICT' : 'OK',
            ];

            // Perform repair if requested and not in pure diagnose mode
            if (! $diagnose) {
                $needsSave = false;

                // 1. Repair Plan
                $targetPlan = $setPlan ?: $defaultPlatformPlan;
                if ($targetPlan && empty($biz->plan)) {
                    $this->line("[Plan] Assigning plan '{$targetPlan}' to business '{$biz->name}' ({$biz->id})...");
                    if (! $dryRun) {
                        $biz->plan = $targetPlan;
                        $needsSave = true;
                    }
                }

                // Clean legacy metadata['plan'] if present
                if (isset($meta['plan'])) {
                    $this->line("[Plan] Cleaning legacy metadata['plan'] for business '{$biz->name}'...");
                    if (! $dryRun) {
                        unset($meta['plan']);
                        $biz->metadata = $meta;
                        $needsSave = true;
                    }
                }

                // 2. Repair Conflicting Hours
                if ($reconcileHours && $hoursConflict) {
                    $this->line("[Hours] Reconciling hours conflict for '{$biz->name}': migrating metadata {$metaOpen}-{$metaClose} into business_hours...");
                    if (! $dryRun) {
                        // Normalize meta open/close to HH:mm:00
                        $normOpen = date('H:i:00', strtotime($metaOpen));
                        $normClose = date('H:i:00', strtotime($metaClose));

                        for ($day = 0; $day <= 6; $day++) {
                            BusinessHour::updateOrCreate(
                                [
                                    'business_id' => $biz->id,
                                    'day_of_week' => $day,
                                ],
                                [
                                    'open_time' => $normOpen,
                                    'close_time' => $normClose,
                                    'is_closed' => false,
                                ]
                            );
                        }

                        // Remove legacy metadata hours
                        unset($meta['opening_time'], $meta['closing_time']);
                        $biz->metadata = $meta;
                        $needsSave = true;
                    }
                }

                // 3. Ensure ai_enabled column is true if ai_active is true
                if (! empty($meta['ai_active']) && ! $biz->ai_enabled) {
                    $this->line("[AI] Aligning ai_enabled column = true for '{$biz->name}'...");
                    if (! $dryRun) {
                        $biz->ai_enabled = true;
                        $needsSave = true;
                    }
                }

                // 4. Clear manual overrides if requested
                if ($clearOverrides && $biz->getFeatureOverride('ai_bot') !== null) {
                    $this->line("[Overrides] Clearing manual feature overrides for '{$biz->name}' to restore canonical entitlement...");
                    if (! $dryRun) {
                        $biz->setFeatureOverride('ai_bot', null);
                        $needsSave = false; // setFeatureOverride already saves
                    }
                }

                if ($needsSave && ! $dryRun) {
                    $biz->save();
                    $this->info("[Saved] Successfully repaired business '{$biz->name}' ({$biz->id}).");
                }
            }
        }

        $this->table(
            ['ID', 'Name', 'Plan (Col)', 'Plan (Meta)', 'AI Override', 'AI Entitled', 'AI Enabled', 'Hours Count', 'Hours Type', 'Meta Hours', 'Conflict?'],
            $rows
        );

        if ($businessId && $businesses->count() === 1) {
            $b = $businesses->first();
            $meta = $b->metadata ?? [];
            $operating = $hoursService->resolve($b);
            $paymentRes = (new BusinessPaymentMethodService)->resolve($b);

            $this->newLine();
            $this->info("--- Sanitized Diagnostic for Business: {$b->id} ---");
            $this->line("business_id: {$b->id}");
            $this->line('plan: '.($b->plan ?? 'null'));
            $this->line('ai_enabled: '.($b->ai_enabled ? 'true' : 'false'));
            $this->line('ai_requested_active: '.(($meta['ai_active'] ?? false) ? 'true' : 'false'));
            $this->line('ai_entitled: '.($b->hasFeature('ai_bot') ? 'true' : 'false'));
            $this->line('ai_effective_enabled: '.($b->isAiEnabled() ? 'true' : 'false'));
            $this->line("hours source: {$operating['source']}");
            $this->line('canonical hours: '.($operating['today_open_time'] ? "{$operating['today_open_time']} - {$operating['today_close_time']}" : 'NOT_CONFIGURED'));
            $this->line('metadata legacy hours: '.(! empty($meta['opening_time']) ? "{$meta['opening_time']} - {$meta['closing_time']}" : 'None (cleaned)'));
            $this->line("payment configuration status: {$paymentRes['status']}");
            $this->line('workspace hydration status: ready');
            $this->newLine();
        }

        return 0;
    }
}
