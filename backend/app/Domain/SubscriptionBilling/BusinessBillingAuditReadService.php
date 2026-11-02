<?php

namespace App\Domain\SubscriptionBilling;

use App\Models\Business;
use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionAuditRecord;
use App\Models\User;
use Carbon\CarbonImmutable;

/** Merges the two authoritative billing audit ledgers for one SuperAdmin business view. */
final class BusinessBillingAuditReadService
{
    /** @return array{data: array<int, array<string, mixed>>, meta: array<string, int>} */
    public function paginate(Business $business, int $page = 1, int $perPage = 20): array
    {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $total = CommercialAuditRecord::query()->where('business_id', $business->id)->count()
            + SubscriptionAuditRecord::query()->where('business_id', $business->id)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $needed = $page * $perPage;

        $commercial = CommercialAuditRecord::query()->where('business_id', $business->id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit($needed)->get();
        $subscription = SubscriptionAuditRecord::query()->where('business_id', $business->id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit($needed)->get();
        $actorIds = $commercial->where('actor_type', 'user')->pluck('actor_id')
            ->merge($subscription->pluck('actor_id'))->filter()->unique()->values();
        $actors = User::query()->whereIn('id', $actorIds)->get(['id', 'name', 'email'])->keyBy(fn (User $user) => (string) $user->id);

        $events = $commercial->map(fn (CommercialAuditRecord $row): array => [
            'id' => (string) $row->id, 'source' => 'commercial', 'action' => $row->action,
            'actor' => $actors->has((string) $row->actor_id) ? ['id' => $row->actor_id, 'name' => $actors[(string) $row->actor_id]->name, 'email' => $actors[(string) $row->actor_id]->email] : ['id' => $row->actor_id, 'name' => $row->actor_type === 'system' ? 'System' : null, 'email' => null],
            'reason' => $row->reason, 'effective_at' => data_get($row->new_values, 'effective_at') ?? data_get($row->new_values, 'effective_from'),
            'created_at' => $row->created_at?->toIso8601String(), 'before' => $row->old_values, 'after' => $row->new_values,
        ])->merge($subscription->map(fn (SubscriptionAuditRecord $row): array => [
            'id' => (string) $row->id, 'source' => 'subscription', 'action' => $row->event_type,
            'actor' => $actors->has((string) $row->actor_id) ? ['id' => $row->actor_id, 'name' => $actors[(string) $row->actor_id]->name, 'email' => $actors[(string) $row->actor_id]->email] : ['id' => $row->actor_id, 'name' => $row->actor_id === null ? 'System' : null, 'email' => null],
            'reason' => data_get($row->metadata, 'reason') ?? data_get($row->new_values, 'reason'),
            'effective_at' => data_get($row->new_values, 'effective_at') ?? data_get($row->new_values, 'trial_ends_at'),
            'created_at' => $row->created_at?->toIso8601String(), 'before' => $row->old_values, 'after' => $row->new_values,
        ]))->sort(function (array $a, array $b): int {
            $aDate = $a['created_at'] ? CarbonImmutable::parse($a['created_at'])->getTimestamp() : 0;
            $bDate = $b['created_at'] ? CarbonImmutable::parse($b['created_at'])->getTimestamp() : 0;
            $date = $bDate <=> $aDate;
            return $date !== 0 ? $date : strcmp($b['id'], $a['id']);
        })->values();

        return ['data' => $events->slice(($page - 1) * $perPage, $perPage)->values()->all(), 'meta' => [
            'current_page' => $page, 'last_page' => $lastPage, 'per_page' => $perPage, 'total' => $total,
        ]];
    }
}
