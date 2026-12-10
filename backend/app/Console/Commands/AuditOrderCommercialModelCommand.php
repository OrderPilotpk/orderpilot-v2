<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\OrderCommercialModelResolver;
use App\Models\RestaurantOrder;
use Illuminate\Console\Command;

/**
 * Read-only audit of how every order resolves to a commercial model. It changes nothing and prints counts and opaque ids only (no
 * names, phones, amounts or message text). Exit code 1 when any order is ambiguous or unresolvable: production must have none
 * before monthly billing is ever enabled.
 */
class AuditOrderCommercialModelCommand extends Command
{
    protected $signature = 'orders:audit-commercial-model {--business= : Only this business (UUID)} {--show=20 : How many problem order ids to list}';

    protected $description = 'Read-only: resolve every order to its commercial model and report ambiguous or unresolvable orders. Changes nothing.';

    public function handle(OrderCommercialModelResolver $resolver): int
    {
        $counts = [];
        $problems = [];
        $total = 0;
        $query = RestaurantOrder::withoutGlobalScopes()->select(['id', 'business_id', 'commercial_model', 'created_at']);
        if ($business = $this->option('business')) {
            $query->where('business_id', (string) $business);
        }

        $query->chunkById(200, function ($orders) use ($resolver, &$counts, &$problems, &$total): void {
            foreach ($orders as $order) {
                $total++;
                $result = $resolver->resolve($order);
                $key = ($result['model'] ?? 'none').' via '.$result['basis'];
                $counts[$key] = ($counts[$key] ?? 0) + 1;
                if ($result['model'] === null) {
                    $problems[] = [(string) $order->id, (string) $order->business_id, $result['basis']];
                }
            }
        });

        ksort($counts);
        $this->info("Orders examined: {$total}");
        $this->table(['Resolution', 'Orders'], collect($counts)->map(fn (int $n, string $k) => [$k, $n])->values()->all());

        if ($problems !== []) {
            $this->error(count($problems).' order(s) are ambiguous or unresolvable. Every automatic billing path refuses them.');
            $this->table(['Order', 'Business', 'Basis'], array_slice($problems, 0, max(1, (int) $this->option('show'))));

            return self::FAILURE;
        }
        $this->info('No ambiguous or unresolvable orders.');

        return self::SUCCESS;
    }
}
