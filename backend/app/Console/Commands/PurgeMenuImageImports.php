<?php

namespace App\Console\Commands;

use App\Domain\Restaurant\MenuImageImport\MenuImageImportService;
use Illuminate\Console\Command;

class PurgeMenuImageImports extends Command
{
    protected $signature = 'menu:purge-image-imports';

    protected $description = 'Times out stuck menu image imports and deletes their uploaded pictures (finished runs, or older than the retention window)';

    public function handle(MenuImageImportService $imports): int
    {
        $result = $imports->purge();
        $this->info("Timed out {$result['timed_out']} run(s); deleted {$result['deleted_files']} picture(s).");

        return self::SUCCESS;
    }
}
