<?php

namespace App\Services;
use App\Support\LikeSearch;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Models\Customer;
use App\Support\PhoneNormalizer;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class CustomerService
{
    public function baseCustomerQuery(bool $includeTest = false): Builder
    {
        $query = Customer::query();

        // 1. Exclude test profiles by default
        if (! $includeTest) {
            $query->where('is_test', false);
        }

        // 2. Exclude non-person / newsletter entities
        $query->where(function ($q) {
            $q->whereNull('whatsapp_jid')
                ->orWhere('whatsapp_jid', 'not like', '%@newsletter%');
        })->where(function ($q) {
            $q->whereNull('phone')
                ->orWhere('phone', 'not like', '%newsletter%');
        });

        return $query;
    }

    private function applyDateRange(Builder $query, ?string $startDate, ?string $endDate): void
    {
        if (! $startDate && ! $endDate) {
            return;
        }

        try {
            $start = $startDate ? Carbon::parse($startDate)->startOfDay() : null;
            $end = $endDate ? Carbon::parse($endDate)->endOfDay() : null;
        } catch (\Throwable) {
            return;
        }

        $query->where(function (Builder $q) use ($start, $end) {
            $q->where(function (Builder $lq) use ($start, $end) {
                $lq->whereNotNull('last_active_at');
                if ($start) {
                    $lq->where('last_active_at', '>=', $start);
                }
                if ($end) {
                    $lq->where('last_active_at', '<=', $end);
                }
            })->orWhere(function (Builder $cq) use ($start, $end) {
                $cq->whereNull('last_active_at');
                if ($start) {
                    $cq->where('created_at', '>=', $start);
                }
                if ($end) {
                    $cq->where('created_at', '<=', $end);
                }
            });
        });
    }

    /**
     * Canonical single-query SQL segment counts for the customer summary strip.
     *
     * @return array{vip: int, regulars: int, new: int, at_risk: int, enquired: int}
     */
    public function getSegmentCounts(bool $includeTest = false, ?string $startDate = null, ?string $endDate = null): array
    {
        $cutoff = now()->subDays(30)->toDateTimeString();
        $convTable = (new \App\Models\Conversation)->getTable();
        $custTable = (new Customer)->getTable();

        $query = $this->baseCustomerQuery($includeTest);
        $this->applyDateRange($query, $startDate, $endDate);

        $row = $query
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN total_orders >= 5 OR total_spend >= 5000 THEN 1 ELSE 0 END), 0) as vip_count,
                 COALESCE(SUM(CASE WHEN total_orders BETWEEN 2 AND 4 THEN 1 ELSE 0 END), 0) as regulars_count,
                 COALESCE(SUM(CASE WHEN total_orders = 1 THEN 1 ELSE 0 END), 0) as new_count,
                 COALESCE(SUM(CASE WHEN total_orders >= 1 AND (last_active_at IS NULL OR last_active_at < ?) THEN 1 ELSE 0 END), 0) as at_risk_count,
                 COALESCE(SUM(CASE WHEN total_orders = 0 AND EXISTS (SELECT 1 FROM {$convTable} WHERE {$convTable}.customer_id = {$custTable}.id AND {$convTable}.channel != 'test') THEN 1 ELSE 0 END), 0) as enquired_count",
                [$cutoff]
            )
            ->first();

        return [
            'vip' => (int) ($row->vip_count ?? 0),
            'regulars' => (int) ($row->regulars_count ?? 0),
            'new' => (int) ($row->new_count ?? 0),
            'at_risk' => (int) ($row->at_risk_count ?? 0),
            'enquired' => (int) ($row->enquired_count ?? 0),
        ];
    }

    public function listCustomers(array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $clampedPerPage = max(1, min(100, $perPage));
        $query = $this->baseCustomerQuery(! empty($filters['include_test']));

        // 3. Search query
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                LikeSearch::where($q, 'name', $search);
                foreach (['phone', 'email', 'delivery_area', 'delivery_address'] as $column) {
                    LikeSearch::where($q, $column, $search, 'or');
                }
            });
        }

        // 4. Tag / segment filtering
        if (! empty($filters['filter'])) {
            $filter = strtolower(trim((string) $filters['filter']));
            $cutoff = now()->subDays(30);
            if ($filter === 'vip') {
                $query->where(function ($q) {
                    $q->where('total_orders', '>=', 5)
                        ->orWhere('total_spend', '>=', 5000);
                });
            } elseif ($filter === 'frequent') {
                $query->where('total_orders', '>=', 2);
            } elseif ($filter === 'regulars') {
                $query->whereBetween('total_orders', [2, 4]);
            } elseif ($filter === 'new') {
                $query->where('total_orders', 1);
            } elseif ($filter === 'enquired') {
                $query->where('total_orders', 0)
                    ->whereHas('conversations', fn ($q) => $q->where('channel', '!=', 'test'));
            } elseif ($filter === 'at_risk') {
                $query->where('total_orders', '>=', 1)
                    ->where(function ($q) use ($cutoff) {
                        $q->whereNull('last_active_at')
                            ->orWhere('last_active_at', '<', $cutoff);
                    });
            }
        }

        // 5. Channel filter (orders source or WhatsApp conversation)
        if (! empty($filters['channel']) && $filters['channel'] !== 'all') {
            $channel = strtolower(trim((string) $filters['channel']));
            if (in_array($channel, ['whatsapp', 'web', 'qr_menu', 'manual'], true)) {
                if ($channel === 'whatsapp') {
                    $query->where(function ($q) {
                        $q->whereHas('orders', fn ($oq) => $oq->where('is_test', false)->where('source', 'whatsapp'))
                            ->orWhereHas('conversations', fn ($cq) => $cq->where('channel', '!=', 'test'));
                    });
                } else {
                    $query->whereHas('orders', fn ($oq) => $oq->where('is_test', false)->where('source', $channel));
                }
            }
        }

        // 6. Order type (fulfillment_type) filter
        if (! empty($filters['order_type']) && $filters['order_type'] !== 'all') {
            $orderType = strtolower(trim((string) $filters['order_type']));
            if (in_array($orderType, ['delivery', 'pickup', 'dine_in'], true)) {
                $query->whereHas('orders', fn ($oq) => $oq->where('is_test', false)->where('fulfillment_type', $orderType));
            }
        }

        // 7. Header date range filter
        $this->applyDateRange(
            $query,
            isset($filters['start_date']) ? (string) $filters['start_date'] : null,
            isset($filters['end_date']) ? (string) $filters['end_date'] : null
        );

        // 8. Eager load conversations (non-test) to avoid N+1 query loops
        $query->with(['conversations' => function ($q) {
            $q->where('channel', '!=', 'test')
                ->latest('last_message_at');
        }]);

        // 9. Sort order
        $sort = strtolower(trim((string) ($filters['sort'] ?? 'last_active')));
        if ($sort === 'top_spent') {
            $query->orderByDesc('total_spend')->latest('last_active_at');
        } elseif ($sort === 'most_orders') {
            $query->orderByDesc('total_orders')->orderByDesc('total_spend');
        } else {
            $query->latest('last_active_at');
        }

        return $query->paginate($clampedPerPage);
    }

    public function getCustomer(string $id): Customer
    {
        return Customer::with(['conversations' => function ($q) {
            $q->where('channel', '!=', 'test')
                ->latest('last_message_at');
        }])->findOrFail($id);
    }

    public function createCustomer(array $data): Customer
    {
        if (isset($data['phone']) && $data['phone'] !== null && trim((string) $data['phone']) !== '') {
            $normalizedPhone = PhoneNormalizer::normalize(trim((string) $data['phone'])) ?? trim((string) $data['phone']);
            $data['phone'] = $normalizedPhone;

            $businessId = $data['business_id'] ?? CurrentBusinessResolver::id() ?? request()->attributes->get('business')?->id ?? request()->header('X-Business-Id');
            if ($businessId) {
                $exists = Customer::where('business_id', $businessId)
                    ->where('phone', $normalizedPhone)
                    ->exists();
                if ($exists) {
                    throw ValidationException::withMessages([
                        'phone' => ["A customer with phone {$normalizedPhone} already exists for this business."],
                    ]);
                }
            }
        } else {
            $data['phone'] = null;
        }

        return Customer::create($data);
    }

    public function updateCustomer(Customer $customer, array $data): Customer
    {
        $fieldsToUpdate = [];
        $allowed = ['name', 'phone', 'email', 'notes', 'delivery_address', 'delivery_area', 'area', 'address'];

        foreach ($allowed as $field) {
            if (array_key_exists($field, $data)) {
                $val = $data[$field];
                if ($field === 'phone') {
                    $normalizedPhone = ! empty($val) && trim((string) $val) !== ''
                        ? (PhoneNormalizer::normalize(trim((string) $val)) ?? trim((string) $val))
                        : null;

                    if ($normalizedPhone !== null) {
                        $duplicate = Customer::where('business_id', $customer->business_id)
                            ->where('phone', $normalizedPhone)
                            ->where('id', '!=', $customer->id)
                            ->exists();
                        if ($duplicate) {
                            throw ValidationException::withMessages([
                                'phone' => ["A customer with phone {$normalizedPhone} already exists for this business."],
                            ]);
                        }
                    }
                    $fieldsToUpdate['phone'] = $normalizedPhone;
                } elseif ($field === 'delivery_address' || $field === 'address') {
                    $fieldsToUpdate['delivery_address'] = ! empty($val) && trim((string) $val) !== '' ? trim((string) $val) : null;
                } elseif ($field === 'delivery_area' || $field === 'area') {
                    $fieldsToUpdate['delivery_area'] = ! empty($val) && trim((string) $val) !== '' ? trim((string) $val) : null;
                } elseif ($field === 'email') {
                    $fieldsToUpdate['email'] = ! empty($val) && trim((string) $val) !== '' ? trim((string) $val) : null;
                } elseif ($field === 'notes') {
                    $fieldsToUpdate['notes'] = ! empty($val) && trim((string) $val) !== '' ? trim((string) $val) : null;
                } elseif ($field === 'name') {
                    $fieldsToUpdate['name'] = trim((string) $val);
                }
            }
        }

        if (! empty($fieldsToUpdate)) {
            $customer->update($fieldsToUpdate);
        }

        return $customer->fresh(['conversations' => function ($q) {
            $q->where('channel', '!=', 'test')
                ->latest('last_message_at');
        }]);
    }
}
