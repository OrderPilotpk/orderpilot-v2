<?php

namespace App\Console\Commands;

use App\Services\PaymentReceiptStorageService;
use Illuminate\Console\Command;

class MigratePaymentReceiptsCommand extends Command
{
    protected $signature = 'receipts:migrate-private';

    protected $description = 'Migrate historical public payment receipts into private storage';

    public function handle(PaymentReceiptStorageService $service): int
    {
        $this->info('Starting historical payment receipt migration...');

        $result = $service->migrateHistoricalPublicReceipts();

        $this->info("Migrated {$result['migrated_files']} files to private storage.");
        $this->info("Updated {$result['updated_orders']} order records to canonical private paths.");

        if (! empty($result['errors'])) {
            $this->error('Errors encountered during migration:');
            foreach ($result['errors'] as $err) {
                $this->error(" - {$err}");
            }

            return self::FAILURE;
        }

        $this->info('Historical payment receipts successfully preserved and secured.');

        return self::SUCCESS;
    }
}
