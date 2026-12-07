<?php

namespace App\Console\Commands;

use App\Services\WebsiteBannerService;
use Illuminate\Console\Command;

class PurgeAbandonedWebsiteBanners extends Command
{
    protected $signature = 'website:purge-banners {--hours=24 : Only files older than this many hours}';

    protected $description = 'Delete uploaded storefront banners that were never saved into a restaurant\'s Website settings';

    public function handle(WebsiteBannerService $banners): int
    {
        $removed = $banners->purgeAbandoned(now()->subHours(max(1, (int) $this->option('hours'))));
        $this->info("Removed {$removed} abandoned banner file(s).");

        return self::SUCCESS;
    }
}
