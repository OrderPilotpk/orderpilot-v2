<?php

namespace App\Domain\Restaurant\MenuImageImport;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Jobs\ProcessMenuImageImport;
use App\Models\Business;
use App\Models\MenuImageImport;
use App\Models\MenuItem;
use App\Models\User;
use App\Services\SensitiveDataRedactor;
use App\Support\SafeUploadExtension;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Import menu from image": accepts the pictures, runs the AI read in a queued job and keeps the items it found for the owner to review.
 * It never writes to the menu: the reviewed items go through the normal bulk import.
 *
 * Every query filters by business_id. Only the job writes items, and every write is conditional on the run still being in progress, so a
 * run marked failed (timeout) is never overwritten by a late job.
 *
 * The job has two phases: reading (the pictures, streamed item by item) and enriching (text-only calls that suggest each item's
 * "details for the assistant"). Enriching can only add details: when it fails or runs out of time the run still ends done, with its
 * items and a notice in enrich_error_code. It makes no new run, so it never counts against the daily limit.
 */
class MenuImageImportService
{
    public const FEATURE = 'menu_image_import';

    /** Part of the dedupe key: bump it whenever a run's result changes, so older cached runs are not replayed. */
    public const RESULT_VERSION = 3;

    /** Shown to the owner for a run that failed, or that finished with a notice. */
    public const MESSAGES = [
        'no_menu_items' => "We couldn't find menu items in this image. Try a sharper, well-lit photo of the menu.",
        'ai_failed' => "We couldn't read this menu right now. Please try again in a moment.",
        'timeout' => 'Reading the menu took too long. Please try again.',
        'feature_unavailable' => 'Menu import from image is not available for this restaurant.',
        'images_missing' => 'The uploaded pictures are no longer available. Please upload them again.',
        'partial_result' => 'Only part of the menu could be read. Check for missing items before adding them.',
        'item_limit' => 'This menu has more items than one import can read. The first ones are below; add the rest with a second photo.',
        'enrich_failed' => 'Details could not be added; you can add them later.',
        'enrich_partial' => 'Details could not be added to every item; you can add the rest later.',
    ];

    private const STORAGE_ROOT = 'menu-image-imports';

    public function __construct(
        private readonly MenuImageExtractor $extractor,
        private readonly BusinessAccessPolicy $access,
        private readonly MenuItemEnricher $enricher,
    ) {}

    /**
     * Validates and stores the pictures, then queues the read. The same pictures within the dedupe window return the earlier run.
     *
     * @param  array<int, mixed>  $files
     * @return array{0: MenuImageImport, 1: bool} the run and whether it was reused
     */
    public function start(Business $business, ?User $user, array $files): array
    {
        if (! Config::get('ai.menu_image_import.enabled')) {
            throw new MenuImageImportException('MENU_IMPORT_DISABLED', 'Menu import from image is switched off right now. Please try again later.', 503);
        }

        $images = $this->validated($files);
        $hashes = array_column($images, 'hash');
        $sorted = $hashes;
        sort($sorted);
        // The version changes whenever what a run returns changes (prompt, details), so a run made by an older version is never replayed.
        $imagesKey = hash('sha256', self::RESULT_VERSION.':'.implode(',', $sorted));

        [$import, $reused] = Cache::lock('menu-image-import:'.$business->id, 15)->block(10, function () use ($business, $user, $images, $hashes, $imagesKey) {
            $previous = MenuImageImport::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->where('images_key', $imagesKey)
                ->where('created_at', '>=', now()->subHours(max(1, (int) Config::get('ai.menu_image_import.dedupe_hours', 24))))
                ->where(fn ($q) => $q->whereIn('status', [...MenuImageImport::RUNNING, MenuImageImport::STATUS_DONE])
                    ->orWhere(fn ($q) => $q->where('status', MenuImageImport::STATUS_FAILED)->where('error_code', 'no_menu_items')))
                ->latest()
                ->first();
            if ($previous !== null) {
                return [$previous, true];
            }

            $limit = max(1, (int) Config::get('ai.menu_image_import.daily_limit', 10));
            $today = MenuImageImport::withoutGlobalScopes()->where('business_id', $business->id)->where('created_at', '>=', now()->subDay())->count();
            if ($today >= $limit) {
                throw new MenuImageImportException('MENU_IMPORT_DAILY_LIMIT', "You can import up to {$limit} menus from pictures a day. Please try again tomorrow.", 429);
            }

            $id = (string) Str::uuid();
            $disk = (string) Config::get('filesystems.default');
            $stored = [];
            try {
                foreach ($images as $n => $image) {
                    $path = self::STORAGE_ROOT.'/'.$business->id.'/'.$id.'/'.($n + 1).'.'.$image['extension'];
                    if (! Storage::disk($disk)->put($path, $image['bytes'], ['visibility' => 'private'])) {
                        throw new \RuntimeException('Picture could not be stored.');
                    }
                    $stored[] = ['disk' => $disk, 'path' => $path, 'format' => $image['format']];
                }
            } catch (Throwable $e) {
                $this->deleteFiles($stored);
                Log::error('Menu image import: storing the pictures failed.', ['business_id' => $business->id, 'error' => class_basename($e)]);

                throw new MenuImageImportException('MENU_IMPORT_STORAGE_FAILED', 'The pictures could not be saved. Please try again.', 500);
            }

            $import = MenuImageImport::withoutGlobalScopes()->create([
                'id' => $id,
                'business_id' => $business->id,
                'created_by' => $user?->id,
                'status' => MenuImageImport::STATUS_QUEUED,
                'items' => [],
                'images_key' => $imagesKey,
                'image_hashes' => $hashes,
                'image_paths' => $stored,
                'image_count' => count($stored),
            ]);

            return [$import, false];
        });

        if (! $reused) {
            ProcessMenuImageImport::dispatch((string) $import->id);
        }

        return [$import->fresh() ?? $import, $reused];
    }

    /** The queued job: reads the pictures with the AI and keeps the items as they arrive. */
    public function run(string $importId): void
    {
        $jobStarted = microtime(true);
        $import = MenuImageImport::withoutGlobalScopes()->find($importId);
        if ($import === null || $import->status !== MenuImageImport::STATUS_QUEUED) {
            return;
        }

        $business = Business::withoutGlobalScopes()->find($import->business_id);
        $byAdmin = (bool) ($import->created_by && User::query()->whereKey($import->created_by)->first()?->isSuperAdmin());
        if (! Config::get('ai.menu_image_import.enabled') || $business === null
            || (! $byAdmin && $this->access->premiumFeatureDenial($business, self::FEATURE) !== null)) {
            $this->close($import, MenuImageImport::STATUS_FAILED, [], 0, 'feature_unavailable', null);
            $this->deleteImages($import);

            return;
        }

        $claimed = MenuImageImport::withoutGlobalScopes()->whereKey($import->id)->where('business_id', $import->business_id)
            ->where('status', MenuImageImport::STATUS_QUEUED)
            ->update(['status' => MenuImageImport::STATUS_READING, 'started_at' => now(), 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }

        $parser = new MenuItemLineParser(
            (int) Config::get('ai.menu_image_import.max_items', 300),
            (int) Config::get('ai.menu_image_import.max_variants', 12),
        );
        $interval = max(0.1, (int) Config::get('ai.menu_image_import.write_interval_ms', 750) / 1000);
        $lastWrite = microtime(true);
        $written = 0;
        $flush = function () use ($import, $parser, $interval, &$lastWrite, &$written): void {
            $count = count($parser->items());
            if ($count === $written || microtime(true) - $lastWrite < $interval) {
                return;
            }
            MenuImageImport::withoutGlobalScopes()->whereKey($import->id)->where('business_id', $import->business_id)
                ->where('status', MenuImageImport::STATUS_READING)
                ->update([
                    'items' => json_encode($this->withIds($parser->items()), JSON_UNESCAPED_UNICODE),
                    'items_count' => $count,
                    'categories_count' => $parser->categoriesCount(),
                    'updated_at' => now(),
                ]);
            $written = $count;
            $lastWrite = microtime(true);
        };

        $mode = null;
        $plan = null;
        try {
            $images = $this->loadImages($import);
            if ($images === null) {
                $this->close($import, MenuImageImport::STATUS_FAILED, [], 0, 'images_missing', null);

                return;
            }

            $existingCategories = \App\Models\MenuCategory::withoutGlobalScopes()->where('business_id', $import->business_id)
                ->orderBy('name')->limit(60)->pluck('name')->all();
            $result = $this->extractor->extract((string) $import->business_id, $images, function (string $text) use ($parser, $flush): void {
                $parser->feed($text);
                $flush();
            }, $existingCategories);
            $parser->finish();
            $mode = $result['mode'];

            $notice = $parser->capped() ? 'item_limit' : (in_array($result['stop_reason'], ['max_tokens', 'model_context_window_exceeded'], true) ? 'partial_result' : null);
            $plan = $this->finishWith($import, $parser, $notice, $mode);
        } catch (MenuImageReadInterrupted) {
            $parser->finish();
            $plan = $this->finishWith($import, $parser, 'partial_result', MenuImageExtractor::MODE_STREAM, 'ai_failed');
        } catch (Throwable $e) {
            Log::error('Menu image import failed.', ['import_id' => $import->id, 'business_id' => $import->business_id, 'error' => class_basename($e), 'message' => SensitiveDataRedactor::redact(mb_substr($e->getMessage(), 0, 200))]);
            $this->close($import, MenuImageImport::STATUS_FAILED, [], 0, 'ai_failed', $mode);
        } finally {
            $this->deleteImages($import);
        }

        if ($parser->invalidCount() > 0) {
            Log::info('Menu image import: lines dropped by validation.', ['import_id' => $import->id, 'dropped' => $parser->invalidCount()]);
        }

        if ($plan !== null) {
            $this->enrich($import, $plan, $jobStarted);
        }
    }

    /** The job itself failed (killed, timed out): the run fails and its pictures go. */
    public function markFailed(string $importId, string $code = 'ai_failed'): void
    {
        $import = MenuImageImport::withoutGlobalScopes()->find($importId);
        if ($import !== null && $import->status === MenuImageImport::STATUS_ENRICHING) {
            // The items were read: only their details are missing.
            $this->finishEnrichment($import, null, null, $import->enriched_count > 0 ? 'enrich_partial' : 'enrich_failed');
        } elseif ($import !== null) {
            $this->close($import, MenuImageImport::STATUS_FAILED, null, null, $code, null);
            $this->deleteImages($import);
        }
    }

    /** A run still queued or reading after the stale window is marked failed (timeout). Returns the run as it is now. */
    public function expireIfStale(MenuImageImport $import): MenuImageImport
    {
        if ($import->status === MenuImageImport::STATUS_ENRICHING && $import->created_at !== null && $import->created_at->lt($this->staleBefore())) {
            $this->finishEnrichment($import, null, null, $import->enriched_count > 0 ? 'enrich_partial' : 'enrich_failed');

            return $import->fresh() ?? $import;
        }
        if ($import->isRunning() && $import->created_at !== null && $import->created_at->lt($this->staleBefore())) {
            $this->close($import, MenuImageImport::STATUS_FAILED, null, null, 'timeout', null);
            $this->deleteImages($import);

            return $import->fresh() ?? $import;
        }

        return $import;
    }

    /** Scheduled clean-up: time out stuck runs, then delete every picture of a finished run or one older than the retention window. */
    public function purge(): array
    {
        $timedOut = 0;
        MenuImageImport::withoutGlobalScopes()->whereIn('status', MenuImageImport::RUNNING)->where('created_at', '<', $this->staleBefore())
            ->orderBy('created_at')->limit(500)->get()
            ->each(function (MenuImageImport $import) use (&$timedOut) {
                $this->expireIfStale($import);
                $timedOut++;
            });

        $deleted = 0;
        $retention = now()->subHours(max(1, (int) Config::get('ai.menu_image_import.retention_hours', 24)));
        MenuImageImport::withoutGlobalScopes()->whereNotNull('image_paths')
            ->where(fn ($q) => $q->whereNotIn('status', MenuImageImport::RUNNING)->orWhere('created_at', '<', $retention))
            ->orderBy('created_at')->limit(500)->get()
            ->each(function (MenuImageImport $import) use (&$deleted) {
                $deleted += count($import->image_paths ?? []);
                $this->deleteImages($import);
            });

        // Files no run refers to any more (a crash between storing and recording), older than the retention window.
        $disk = Storage::disk((string) Config::get('filesystems.default'));
        foreach ($disk->allFiles(self::STORAGE_ROOT) as $path) {
            try {
                if ($disk->lastModified($path) < $retention->getTimestamp()) {
                    $disk->delete($path);
                    $deleted++;
                }
            } catch (Throwable $e) {
                Log::warning('Menu import picture could not be purged.', ['error' => class_basename($e)]);
            }
        }

        return ['timed_out' => $timedOut, 'deleted_files' => $deleted];
    }

    /** @return array<string, mixed> */
    public function present(MenuImageImport $import): array
    {
        $code = $import->error_code;
        $enrichCode = $import->enrich_error_code;

        return [
            'id' => (string) $import->id,
            'status' => $import->status,
            'items' => array_values($import->items ?? []),
            'items_count' => (int) $import->items_count,
            'categories_count' => (int) $import->categories_count,
            'image_count' => (int) $import->image_count,
            'error_code' => $code,
            'message' => $code !== null ? (self::MESSAGES[$code] ?? self::MESSAGES['ai_failed']) : null,
            // Phase 2: how many of the items given to the AI have their details so far, and a notice when not all got them.
            'enrich_total' => (int) $import->enrich_total,
            'enriched_count' => (int) $import->enriched_count,
            'enrich_error_code' => $enrichCode,
            'enrich_message' => $enrichCode !== null ? (self::MESSAGES[$enrichCode] ?? self::MESSAGES['enrich_failed']) : null,
            'created_at' => $import->created_at?->toIso8601String(),
            'finished_at' => $import->finished_at?->toIso8601String(),
        ];
    }

    /**
     * Ends the read. With items to enrich the run moves to enriching and the plan for it is returned; otherwise the run ends here.
     *
     * @return array{items: list<array<string, mixed>>, candidates: list<int>, menu: \Illuminate\Support\Collection<int, MenuItem>}|null
     */
    private function finishWith(MenuImageImport $import, MenuItemLineParser $parser, ?string $notice, ?string $mode, string $emptyCode = 'no_menu_items'): ?array
    {
        $items = $parser->items();
        if ($items === []) {
            $this->close($import, MenuImageImport::STATUS_FAILED, [], 0, $emptyCode, $mode);

            return null;
        }
        $plan = $this->enrichmentPlan($import, $this->withIds($items));
        $this->close($import, $plan === null ? MenuImageImport::STATUS_DONE : MenuImageImport::STATUS_ENRICHING, $items, $parser->categoriesCount(), $notice, $mode,
            $plan === null ? 0 : count($plan['candidates']));

        return $plan;
    }

    /**
     * Which items the AI is asked about: not those already on the menu (the bulk import never adds a second item of the same name, so
     * their details would be paid for and thrown away), and not those that already have details.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{items: list<array<string, mixed>>, candidates: list<int>, menu: \Illuminate\Support\Collection<int, MenuItem>}|null
     */
    private function enrichmentPlan(MenuImageImport $import, array $items): ?array
    {
        if (! Config::get('ai.menu_image_import.enrich.enabled', true)) {
            return null;
        }
        $menu = MenuItem::withoutGlobalScopes()->where('business_id', $import->business_id)->get(['id', 'name', 'price', 'aliases']);
        $onMenu = $menu->mapWithKeys(fn (MenuItem $m) => [mb_strtolower(trim((string) $m->name)) => true])->all();
        $candidates = [];
        foreach ($items as $index => $item) {
            if (! isset($onMenu[mb_strtolower(trim($item['name']))]) && empty($item['details'])) {
                $candidates[] = $index;
            }
        }

        return $candidates === [] ? null : ['items' => $items, 'candidates' => $candidates, 'menu' => $menu];
    }

    /**
     * Phase 2: the candidates in batches, one text-only call each, details written as they arrive (throttled, only while the run is
     * still enriching). A batch whose stream breaks keeps what arrived; a batch with no answer at all stops the phase. No batch starts
     * when the job's time budget is nearly used. Whatever happens, the run ends done with its items.
     *
     * @param  array{items: list<array<string, mixed>>, candidates: list<int>, menu: \Illuminate\Support\Collection<int, MenuItem>}  $plan
     */
    private function enrich(MenuImageImport $import, array $plan, float $jobStarted): void
    {
        $items = $plan['items'];
        $candidates = $plan['candidates'];
        $names = array_values(array_unique(array_map(fn (array $i) => mb_strtolower(trim($i['name'])), $items)));
        $rows = [];
        foreach ($items as $item) {
            $rows[mb_strtolower(trim($item['name']))] ??= $item['id'];
        }
        $menu = [];
        foreach ($plan['menu'] as $m) {
            foreach (array_merge([(string) $m->name], is_array($m->aliases) ? $m->aliases : []) as $name) {
                $menu[mb_strtolower(trim((string) $name))] ??= ['item_id' => (string) $m->id, 'name' => (string) $m->name, 'price' => (float) $m->price];
            }
        }

        $size = max(1, (int) Config::get('ai.menu_image_import.enrich.batch_size', 40));
        $budget = (float) Config::get('ai.menu_image_import.enrich.budget_seconds', 150);
        $minBatch = (float) Config::get('ai.menu_image_import.enrich.min_batch_seconds', 20);
        $timeout = (float) Config::get('ai.menu_image_import.enrich.timeout', 60);
        $interval = max(0.1, (int) Config::get('ai.menu_image_import.write_interval_ms', 750) / 1000);
        $enriched = 0;
        $written = 0;
        $lastWrite = microtime(true);
        $write = function () use ($import, &$items, &$enriched, &$written, &$lastWrite, $interval): void {
            if ($enriched === $written || microtime(true) - $lastWrite < $interval) {
                return;
            }
            MenuImageImport::withoutGlobalScopes()->whereKey($import->id)->where('business_id', $import->business_id)
                ->where('status', MenuImageImport::STATUS_ENRICHING)
                ->update(['items' => json_encode($items, JSON_UNESCAPED_UNICODE), 'enriched_count' => $enriched, 'updated_at' => now()]);
            $written = $enriched;
            $lastWrite = microtime(true);
        };

        $dropped = 0;
        $reasons = [];
        $done = [];
        // One call for a chunk of candidates (by their index in $items); returns false when no batch should start (time is nearly up).
        $runBatch = function (array $chunk) use (&$items, &$enriched, &$done, &$dropped, &$reasons, $names, $rows, $menu, $import, $budget, $minBatch, $timeout, $jobStarted, $write): bool {
            $remaining = $budget - (microtime(true) - $jobStarted);
            if ($remaining < $minBatch) {
                return false;
            }
            $batch = [];
            foreach ($chunk as $k => $index) {
                $batch[$k + 1] = $items[$index];
            }
            $parser = new MenuItemDetailsParser($batch, $names);
            $apply = function (array $numbers) use ($parser, $chunk, &$items, &$enriched, &$done, $rows, $menu): void {
                foreach ($numbers as $n) {
                    $index = $chunk[$n - 1];
                    $items[$index]['details'] = $this->withAddOnMatches($parser->details()[$n], $items[$index]['id'], $rows, $menu);
                    $done[$index] = true;
                    $enriched++;
                }
            };
            try {
                $this->enricher->enrich((string) $import->business_id, $batch, min($timeout, $remaining), function (string $text) use ($parser, $apply, $write): void {
                    $apply($parser->feed($text));
                    $write();
                });
                $apply($parser->finish());
            } catch (MenuImageReadInterrupted) {
                $apply($parser->finish());
            } finally {
                $dropped += $parser->invalidCount();
                foreach ($parser->dropReasons() as $reason => $count) {
                    $reasons[$reason] = ($reasons[$reason] ?? 0) + $count;
                }
            }
            $write();

            return true;
        };

        try {
            foreach (array_chunk($candidates, $size) as $chunk) {
                if (! $runBatch($chunk)) {
                    break;
                }
            }
            // The items the answer missed or whose line was refused are asked once more, alone (a short, cheap call), while time is left.
            $missing = array_values(array_filter($candidates, fn (int $index) => ! isset($done[$index])));
            foreach (array_chunk($missing, $size) as $chunk) {
                if (! $runBatch($chunk)) {
                    break;
                }
            }
        } catch (Throwable $e) {
            Log::warning('Menu image import: adding details failed; the items are kept.', ['import_id' => $import->id, 'error' => class_basename($e)]);
        }
        if ($dropped > 0) {
            Log::info('Menu image import: detail lines dropped by validation.', ['import_id' => $import->id, 'dropped' => $dropped, 'reasons' => $reasons]);
        }

        $code = $enriched === 0 ? 'enrich_failed' : ($enriched < count($candidates) ? 'enrich_partial' : null);
        $this->finishEnrichment($import, $items, $enriched, $code);
    }

    /**
     * Suggested add-ons are names only: the AI never gives a price. A name that is an item on the menu (by name or alias) links to it
     * and shows its real price; one that is an item of this import links to that row (its price is the one the owner reviews). Any
     * other stays a bare suggestion the owner must price. "side" marks a typical side (raita, naan, drinks), which the dashboard may
     * offer to mark as an add-on item.
     *
     * @param  array<string, mixed>  $details
     * @param  array<string, string>  $rows  lower-case name => row id
     * @param  array<string, array{item_id: string, name: string, price: float}>  $menu  lower-case name or alias => item
     * @return array<string, mixed>
     */
    private function withAddOnMatches(array $details, string $selfId, array $rows, array $menu): array
    {
        $details['add_ons'] = array_values(array_map(function (string $name) use ($selfId, $rows, $menu): array {
            $lower = mb_strtolower(trim($name));
            if (isset($menu[$lower])) {
                return ['name' => $menu[$lower]['name'], 'item_id' => $menu[$lower]['item_id'], 'price' => $menu[$lower]['price']];
            }
            if (isset($rows[$lower]) && $rows[$lower] !== $selfId) {
                return ['name' => $name, 'row' => $rows[$lower], 'side' => self::isTypicalSide($lower)];
            }

            return ['name' => $name];
        }, $details['add_ons']));

        return $details;
    }

    /** Raita, naan, roti, salad, fries, dips and drinks: short names of things ordered alongside a dish. */
    public static function isTypicalSide(string $name): bool
    {
        return str_word_count($name) <= 3 && preg_match('/\b(raita|naan|nan|roti|chapatt?i|paratha|kulcha|puri|salad|fries|chips|coleslaw|chutney|sauce|dip|mayo|ketchup|drinks?|cola|coke|pepsi|sprite|7 ?up|fanta|mirinda|dew|water|lassi|juice|soda)\b/iu', $name) === 1;
    }

    /** Ends the enriching phase as done, only if the run is still enriching. Null items leave the stored ones (and count) unchanged. */
    private function finishEnrichment(MenuImageImport $import, ?array $items, ?int $enriched, ?string $code): void
    {
        $values = ['status' => MenuImageImport::STATUS_DONE, 'enrich_error_code' => $code, 'finished_at' => now(), 'updated_at' => now()];
        if ($items !== null) {
            $values['items'] = json_encode($items, JSON_UNESCAPED_UNICODE);
            $values['enriched_count'] = (int) $enriched;
        }
        MenuImageImport::withoutGlobalScopes()->whereKey($import->id)->where('business_id', $import->business_id)
            ->where('status', MenuImageImport::STATUS_ENRICHING)
            ->update($values);
    }

    /** Ends a run, only if it is still in progress. Null items/categories leave the stored ones unchanged. */
    private function close(MenuImageImport $import, string $status, ?array $items, ?int $categories, ?string $code, ?string $mode, int $enrichTotal = 0): void
    {
        $values = ['status' => $status, 'error_code' => $code, 'updated_at' => now()];
        if ($status === MenuImageImport::STATUS_ENRICHING) {
            $values['enrich_total'] = $enrichTotal;
        } else {
            $values['finished_at'] = now();
        }
        if ($items !== null) {
            $values['items'] = json_encode($this->withIds($items), JSON_UNESCAPED_UNICODE);
            $values['items_count'] = count($items);
            $values['categories_count'] = (int) $categories;
        }
        if ($mode !== null) {
            $values['read_mode'] = $mode;
        }

        MenuImageImport::withoutGlobalScopes()->whereKey($import->id)->where('business_id', $import->business_id)
            ->whereIn('status', MenuImageImport::RUNNING)
            ->update($values);
    }

    /** @param list<array<string, mixed>> $items @return list<array<string, mixed>> */
    private function withIds(array $items): array
    {
        return array_map(fn (array $item, int $i) => ['id' => 'r'.($i + 1)] + $item, $items, array_keys($items));
    }

    /** @return list<array{format: string, bytes: string}>|null */
    private function loadImages(MenuImageImport $import): ?array
    {
        $images = [];
        foreach ($import->image_paths ?? [] as $file) {
            $disk = Storage::disk((string) ($file['disk'] ?? Config::get('filesystems.default')));
            $path = (string) ($file['path'] ?? '');
            if (! str_starts_with($path, self::STORAGE_ROOT.'/'.$import->business_id.'/') || ! $disk->exists($path)) {
                return null;
            }
            $images[] = ['format' => (string) $file['format'], 'bytes' => (string) $disk->get($path)];
        }

        return $images === [] ? null : $images;
    }

    private function deleteImages(MenuImageImport $import): void
    {
        $fresh = MenuImageImport::withoutGlobalScopes()->whereKey($import->id)->first();
        if ($fresh === null || $fresh->image_paths === null) {
            return;
        }
        $this->deleteFiles($fresh->image_paths);
        MenuImageImport::withoutGlobalScopes()->whereKey($import->id)->update(['image_paths' => null]);
    }

    /** @param list<array{disk?: string, path?: string}> $files */
    private function deleteFiles(array $files): void
    {
        foreach ($files as $file) {
            try {
                Storage::disk((string) ($file['disk'] ?? Config::get('filesystems.default')))->delete((string) ($file['path'] ?? ''));
            } catch (Throwable $e) {
                Log::warning('Menu import picture could not be deleted.', ['error' => class_basename($e)]);
            }
        }
    }

    private function staleBefore(): \Carbon\CarbonInterface
    {
        return now()->subMinutes(max(1, (int) Config::get('ai.menu_image_import.stale_after_minutes', 10)));
    }

    /**
     * Checks each picture by what it is (not its name), its size, and its pixel dimensions read from the header before anything decodes it.
     *
     * @param  array<int, mixed>  $files
     * @return list<array{bytes: string, hash: string, extension: string, format: string}>
     */
    private function validated(array $files): array
    {
        $max = (int) Config::get('ai.menu_image_import.max_images', 5);
        $files = array_values($files);
        if ($files === [] || count($files) > $max) {
            throw new MenuImageImportException('MENU_IMPORT_INVALID_UPLOAD', "Upload between 1 and {$max} pictures of your menu.", 422);
        }

        $maxBytes = (int) Config::get('ai.menu_image_import.max_image_kb', 8192) * 1024;
        $maxSide = (int) Config::get('ai.menu_image_import.max_side_px', 8000);
        $maxPixels = (int) Config::get('ai.menu_image_import.max_megapixels', 40) * 1_000_000;
        $images = [];
        foreach ($files as $file) {
            if (! $file instanceof UploadedFile || ! $file->isValid() || $file->getSize() > $maxBytes) {
                throw new MenuImageImportException('MENU_IMPORT_INVALID_UPLOAD', 'Each picture must be a JPG, PNG or WebP file of at most '.intdiv($maxBytes, 1024 * 1024).' MB.', 422);
            }
            try {
                $extension = SafeUploadExtension::for($file, 'images', SafeUploadExtension::IMAGES);
            } catch (\Illuminate\Validation\ValidationException) {
                throw new MenuImageImportException('MENU_IMPORT_INVALID_UPLOAD', 'Only JPG, PNG and WebP pictures can be read.', 422);
            }
            $size = @getimagesize($file->getRealPath());
            if ($size === false || $size[0] < 1 || $size[1] < 1 || max($size[0], $size[1]) > $maxSide || $size[0] * $size[1] > $maxPixels) {
                throw new MenuImageImportException('MENU_IMPORT_INVALID_UPLOAD', 'This is not a usable picture, or it is too large. Use a photo under '.$maxSide.' pixels on its longest side.', 422);
            }
            $bytes = (string) file_get_contents($file->getRealPath());
            $images[] = [
                'bytes' => $bytes,
                'hash' => hash('sha256', $bytes),
                'extension' => $extension,
                'format' => $extension === 'jpg' ? 'jpeg' : $extension,
            ];
        }

        return $images;
    }
}
