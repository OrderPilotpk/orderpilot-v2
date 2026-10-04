<?php

namespace App\Domain\CommercialBilling;

use App\Models\CommercialPlatformPolicyAudit;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class CommercialPlatformPolicyAuditService
{
    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public function record(
        string $action,
        string $reason,
        ?string $actorId = null,
        ?array $oldValues = null,
        ?array $newValues = null
    ): CommercialPlatformPolicyAudit {
        return CommercialPlatformPolicyAudit::create([
            'actor_id' => $actorId,
            'action' => $action,
            'reason' => $reason,
            'old_values' => $oldValues,
            'new_values' => $newValues,
        ]);
    }

    /**
     * List paginated platform policy setup audit history newest-first.
     *
     * @param  array<string, mixed>  $filters
     */
    public function listPaginated(array $filters = []): LengthAwarePaginator
    {
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));
        $page = isset($filters['page']) ? max(1, (int) $filters['page']) : null;

        $paginator = CommercialPlatformPolicyAudit::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(perPage: $perPage, page: $page);

        $actorIds = $paginator->getCollection()
            ->pluck('actor_id')
            ->filter()
            ->unique()
            ->values();

        $actors = $actorIds->isNotEmpty()
            ? User::query()->whereIn('id', $actorIds)->get(['id', 'name', 'email'])->keyBy(fn (User $user): string => (string) $user->id)
            : collect();

        $paginator->setCollection($paginator->getCollection()->map(function (CommercialPlatformPolicyAudit $audit) use ($actors): array {
            $actor = null;
            if ($audit->actor_id !== null && $actors->has((string) $audit->actor_id)) {
                $user = $actors->get((string) $audit->actor_id);
                $actor = [
                    'name' => $user->name,
                    'email' => $user->email,
                ];
            }

            return [
                'id' => $audit->id,
                'action' => $audit->action,
                'reason' => $audit->reason,
                'actor_id' => $audit->actor_id,
                'actor' => $actor,
                'before' => $audit->old_values,
                'after' => $audit->new_values,
                'created_at' => $audit->created_at?->toIso8601String(),
            ];
        }));

        return $paginator;
    }
}
