<?php

namespace App\Services;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Models\Customer;
use App\Support\PhoneNormalizer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

class CustomerService
{
    public function listCustomers(array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $clampedPerPage = max(1, min(100, $perPage));
        $query = Customer::query();

        // 1. Exclude test profiles by default
        if (empty($filters['include_test'])) {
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

        // 3. Search query
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('delivery_area', 'like', "%{$search}%")
                    ->orWhere('delivery_address', 'like', "%{$search}%");
            });
        }

        // 4. Tag / segment filtering
        if (! empty($filters['filter'])) {
            $filter = strtolower(trim((string) $filters['filter']));
            if ($filter === 'vip') {
                $query->where(function ($q) {
                    $q->where('total_orders', '>=', 5)
                        ->orWhere('total_spend', '>=', 5000);
                });
            } elseif ($filter === 'frequent') {
                $query->where('total_orders', '>=', 2);
            }
        }

        // 5. Eager load conversations (non-test) to avoid N+1 query loops
        $query->with(['conversations' => function ($q) {
            $q->where('channel', '!=', 'test')
                ->latest('last_message_at');
        }]);

        return $query->latest('last_active_at')->paginate($clampedPerPage);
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
