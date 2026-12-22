<?php

namespace Tests\Feature;

use App\Domain\Restaurant\MenuImageImport\MenuImageExtractor;
use App\Domain\Restaurant\MenuImageImport\MenuImageImportService;
use App\Domain\Restaurant\MenuImageImport\MenuItemLineParser;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuImageImport;
use App\Models\MenuItem;
use App\Models\User;
use Aws\Command;
use Aws\Exception\AwsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\MonthlyPhase2\Enforcement\EnforcementFixtures;
use Tests\Support\FakeMenuBedrock;
use Tests\TestCase;

/** Menu import from image: gating, tenancy, roles, uploads, limits, dedupe, the streamed read, fallback, failures, clean-up, metering. */
class MenuImageImportTest extends TestCase
{
    use EnforcementFixtures, RefreshDatabase;

    private FakeMenuBedrock $bedrock;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
        config(['ai.menu_image_import.write_interval_ms' => 100]);
        $this->bedrock = new FakeMenuBedrock;
        $this->app->instance(MenuImageExtractor::class, new MenuImageExtractor($this->bedrock));
    }

    /** A real PNG of the given size (only the header matters to the checks; the seed makes the bytes unique). */
    public static function png(int $width = 40, int $height = 30, int $seed = 1, string $name = 'menu.png'): UploadedFile
    {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $rows = str_repeat("\0".str_repeat(chr($seed % 256), $width), $height);
        $bytes = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 0, 0, 0, 0)).$chunk('IDAT', gzcompress($rows)).$chunk('IEND', '');
        $path = tempnam(sys_get_temp_dir(), 'png');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    /** @return array{0: User, 1: Business} */
    private function owner(string $cohort = 'payg', ?array $plan = [], string $role = 'owner'): array
    {
        $business = $this->restaurant($cohort, $plan);
        $user = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return [$user, $business];
    }

    private function upload(User $user, Business $business, array $files)
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id)
            ->post('/api/v1/restaurant/menu-image-imports', ['images' => $files], ['Accept' => 'application/json']);
    }

    private function read(User $user, Business $business, string $id)
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/restaurant/menu-image-imports/'.$id);
    }

    /** The metered calls of one feature (the read, or the enrichment), in attempt order. */
    private function calls(Business $business, string $feature)
    {
        return AiProviderCall::query()->where('business_id', $business->id)->orderBy('created_at')->orderBy('attempt_index')->get()
            ->filter(fn (AiProviderCall $c) => ($c->raw_response_metadata['feature'] ?? null) === $feature)->values();
    }

    private const LINES = [
        '{"c":"BBQ","n":"Chicken Tikka","d":"","p":450,"v":[{"n":"Half","p":450},{"n":"Full","p":850}],"k":"h","x":""}',
        '{"c":"BBQ","n":"Seekh Kabab","d":"4 pcs","p":600,"v":[],"k":"h","x":""}',
        '{"c":"Karahi","n":"Chicken Karahi","d":"","p":null,"v":[],"k":"l","x":""}',
        '{"c":"Deals","n":"Family Deal","d":"2 karahi + 4 naan","p":2500,"v":[],"k":"h","x":"Looks like a deal: check it"}',
    ];

    // ---- Gating ----------------------------------------------------------------------------------------------------------------------

    public function test_a_monthly_plan_without_the_feature_is_refused_and_no_ai_call_is_made(): void
    {
        [$user, $business] = $this->owner('monthly', ['ai_bot']);
        $this->bedrock->chunks = [implode("\n", self::LINES)];

        $this->upload($user, $business, [self::png()])->assertStatus(403)->assertJsonPath('error.code', 'FEATURE_NOT_ENTITLED')->assertJsonPath('error.details.cause', 'not_in_plan');

        $this->assertSame(0, MenuImageImport::withoutGlobalScopes()->count());
        $this->assertSame([], $this->bedrock->streamCalls);
    }

    public function test_a_monthly_plan_with_the_feature_reads_the_menu(): void
    {
        [$user, $business] = $this->owner('monthly', ['ai_bot', 'menu_image_import']);
        $this->bedrock->chunks = [implode("\n", self::LINES)];

        $id = $this->upload($user, $business, [self::png()])->assertStatus(202)->json('data.id');

        $this->read($user, $business, $id)->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.items_count', 4)
            ->assertJsonPath('data.categories_count', 3);
    }

    public function test_the_kill_switch_refuses_new_imports(): void
    {
        config(['ai.menu_image_import.enabled' => false]);
        [$user, $business] = $this->owner();

        $this->upload($user, $business, [self::png()])->assertStatus(503)->assertJsonPath('error.code', 'MENU_IMPORT_DISABLED');
        $this->assertSame([], $this->bedrock->streamCalls);
    }

    public function test_the_job_rechecks_the_feature_before_calling_the_ai(): void
    {
        [$user, $business] = $this->owner('payg', [], 'owner');
        $import = MenuImageImport::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'created_by' => $user->id, 'status' => 'queued', 'images_key' => str_repeat('a', 64), 'image_hashes' => [], 'image_paths' => [],
        ]);
        $business->forceFill(['metadata' => array_merge($business->metadata ?? [], ['feature_overrides' => ['menu_image_import' => ['enabled' => false]]])])->save();

        app(MenuImageImportService::class)->run($import->id);

        $this->assertSame('failed', $import->fresh()->status);
        $this->assertSame('feature_unavailable', $import->fresh()->error_code);
        $this->assertSame([], $this->bedrock->streamCalls);
    }

    // ---- Tenancy and roles -----------------------------------------------------------------------------------------------------------

    public function test_another_restaurant_cannot_read_an_import(): void
    {
        [$user, $business] = $this->owner();
        [$other, $otherBusiness] = $this->owner();
        $this->bedrock->chunks = [self::LINES[0]];
        $id = $this->upload($user, $business, [self::png()])->assertStatus(202)->json('data.id');

        $this->read($other, $otherBusiness, $id)->assertNotFound();
        // Naming the other restaurant without being its member is refused by the tenant middleware.
        $this->actingAs($other)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/restaurant/menu-image-imports/'.$id)->assertStatus(403);
        $this->read($user, $business, 'not-a-uuid')->assertNotFound();
    }

    public function test_only_owners_and_managers_can_import(): void
    {
        foreach (['manager' => 202, 'operator' => 403, 'viewer' => 403] as $role => $status) {
            [$user, $business] = $this->owner('payg', [], $role);
            $this->bedrock->chunks = [self::LINES[0]];
            $this->upload($user, $business, [self::png(seed: random_int(1, 200))])->assertStatus($status);
        }
    }

    // ---- Uploads ---------------------------------------------------------------------------------------------------------------------

    public function test_uploads_are_validated(): void
    {
        [$user, $business] = $this->owner();

        $this->upload($user, $business, [])->assertStatus(422);
        $this->upload($user, $business, array_map(fn ($i) => self::png(seed: $i), range(1, 6)))->assertStatus(422);

        $script = tempnam(sys_get_temp_dir(), 'txt');
        file_put_contents($script, "<?php echo 'x';");
        $this->upload($user, $business, [new UploadedFile($script, 'menu.jpg', 'image/jpeg', null, true)])->assertStatus(422);

        // Too many pixels, read from the header before decoding.
        $this->upload($user, $business, [self::png(9000, 10)])->assertStatus(422)->assertJsonPath('error.code', 'MENU_IMPORT_INVALID_UPLOAD');
        config(['ai.menu_image_import.max_megapixels' => 1]);
        $this->upload($user, $business, [self::png(1200, 1000)])->assertStatus(422);

        $this->assertSame(0, MenuImageImport::withoutGlobalScopes()->count());
    }

    public function test_pictures_are_stored_privately_under_the_restaurant_and_deleted_when_the_run_ends(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [self::LINES[0]];

        $id = $this->upload($user, $business, [self::png(seed: 3), self::png(seed: 4)])->assertStatus(202)->json('data.id');

        $import = MenuImageImport::withoutGlobalScopes()->find($id);
        $this->assertNull($import->image_paths, 'paths are cleared once the files are deleted');
        $this->assertSame(2, $import->image_count);
        $this->assertSame([], Storage::disk(config('filesystems.default'))->allFiles('menu-image-imports'));
        // Both pictures went to the model in ONE call.
        $this->assertCount(1, $this->bedrock->streamCalls);
        $this->assertCount(3, $this->bedrock->streamCalls[0]['messages'][0]['content']);
    }

    // ---- Limits and dedupe -----------------------------------------------------------------------------------------------------------

    public function test_the_daily_limit_returns_a_clear_429(): void
    {
        config(['ai.menu_image_import.daily_limit' => 2]);
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [self::LINES[0]];

        $this->upload($user, $business, [self::png(seed: 1)])->assertStatus(202);
        $this->upload($user, $business, [self::png(seed: 2)])->assertStatus(202);
        $this->upload($user, $business, [self::png(seed: 3)])->assertStatus(429)->assertJsonPath('error.code', 'MENU_IMPORT_DAILY_LIMIT');
        $this->assertCount(2, $this->bedrock->streamCalls);

        // Another restaurant has its own limit.
        [$other, $otherBusiness] = $this->owner();
        $this->upload($other, $otherBusiness, [self::png(seed: 3)])->assertStatus(202);
    }

    public function test_the_same_pictures_within_24_hours_return_the_earlier_result_without_a_new_ai_call(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [implode("\n", self::LINES)];

        $first = $this->upload($user, $business, [self::png(seed: 5), self::png(seed: 6)])->assertStatus(202)->json('data.id');
        // Same pictures, other order: same run.
        $again = $this->upload($user, $business, [self::png(seed: 6), self::png(seed: 5)])->assertOk()->assertJsonPath('meta.reused', true);
        $this->assertSame($first, $again->json('data.id'));
        $this->assertSame(4, $again->json('data.items_count'));
        $this->assertCount(1, $this->bedrock->streamCalls);

        // Another restaurant with the same pictures gets its own run.
        [$other, $otherBusiness] = $this->owner();
        $this->assertNotSame($first, $this->upload($other, $otherBusiness, [self::png(seed: 5), self::png(seed: 6)])->assertStatus(202)->json('data.id'));

        // After the window, a new call.
        $this->travel(25)->hours();
        $this->upload($user, $business, [self::png(seed: 5), self::png(seed: 6)])->assertStatus(202);
        $this->assertCount(3, $this->bedrock->streamCalls);
    }

    public function test_a_run_made_by_an_older_result_version_is_never_replayed(): void
    {
        [$user, $business] = $this->owner();
        $first = $this->upload($user, $business, [self::png(seed: 11)])->assertStatus(202)->json('data.id');
        // Pretend the run was made before the result version changed (its key was built without the version).
        MenuImageImport::withoutGlobalScopes()->whereKey($first)->update(['images_key' => hash('sha256', 'old')]);

        $again = $this->upload($user, $business, [self::png(seed: 11)])->assertStatus(202);
        $this->assertNotSame($first, $again->json('data.id'));
        $this->assertFalse((bool) $again->json('meta.reused'));
    }

    public function test_a_failed_run_is_not_reused(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->streamError = new \RuntimeException('boom');
        $this->bedrock->converseError = new \RuntimeException('boom');
        $this->upload($user, $business, [self::png(seed: 7)])->assertStatus(202)->assertJsonPath('data.status', 'failed')->assertJsonPath('data.error_code', 'ai_failed');

        $this->bedrock->streamError = null;
        $this->bedrock->chunks = [self::LINES[0]];
        $this->upload($user, $business, [self::png(seed: 7)])->assertStatus(202)->assertJsonPath('data.status', 'done');
    }

    // ---- The read --------------------------------------------------------------------------------------------------------------------

    public function test_streamed_items_are_stored_progressively_and_validated(): void
    {
        [$user, $business] = $this->owner();
        $seen = [];
        $text = implode("\n", self::LINES)."\n";
        // Split mid-line to prove partial lines are joined.
        $this->bedrock->chunks = str_split($text, 37);
        $this->bedrock->onEvent = function () use (&$seen) {
            usleep(120_000);   // longer than the 100 ms write interval, so the throttled writes happen on any machine speed
            $seen[] = (int) MenuImageImport::withoutGlobalScopes()->value('items_count');
        };

        $id = $this->upload($user, $business, [self::png()])->assertStatus(202)->json('data.id');

        $this->assertGreaterThan(0, max($seen), 'items were written while the stream was still running');
        $this->assertLessThan(4, min(array_filter($seen) ?: [4]), 'and before the stream ended');
        $data = $this->read($user, $business, $id)->json('data');
        $this->assertSame('done', $data['status']);
        $this->assertSame(['r1', 'r2', 'r3', 'r4'], array_column($data['items'], 'id'));
        $this->assertSame([['name' => 'Half', 'price' => 450], ['name' => 'Full', 'price' => 850]], $data['items'][0]['variants']);
        $this->assertSame('low', $data['items'][2]['confidence']);
        $this->assertNull($data['items'][2]['price']);
        $this->assertSame('Looks like a deal: check it', $data['items'][3]['note']);
        $this->assertSame(0, MenuItem::where('business_id', $business->id)->where('name', 'Chicken Tikka')->count(), 'nothing is added to the menu by itself');
    }

    public function test_no_menu_items_gives_a_friendly_result(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [''];

        $this->upload($user, $business, [self::png()])->assertStatus(202)
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error_code', 'no_menu_items')
            ->assertJsonPath('data.message', "We couldn't find menu items in this image. Try a sharper, well-lit photo of the menu.");
    }

    public function test_urdu_text_is_kept_as_written(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = ['{"c":"سالن","n":"چکن کڑاہی","d":"","p":1200,"v":[],"k":"h","x":""}'."\n".'{"c":"Chawal","n":"Chicken Pulao","p":"350","v":[],"k":"h"}'];

        $items = $this->upload($user, $business, [self::png()])->json('data.items');
        $this->assertSame('چکن کڑاہی', $items[0]['name']);
        $this->assertSame('سالن', $items[0]['category']);
        $this->assertSame(350, $items[1]['price']);
    }

    public function test_stream_not_permitted_falls_back_to_one_converse_call(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->streamError = new AwsException('Not authorized', new Command('ConverseStream'), ['code' => 'AccessDeniedException']);
        $this->bedrock->converseText = implode("\n", self::LINES);

        $id = $this->upload($user, $business, [self::png()])->assertStatus(202)->assertJsonPath('data.status', 'done')->assertJsonPath('data.items_count', 4)->json('data.id');

        $this->assertCount(1, $this->bedrock->converseCalls);
        $this->assertSame('converse', MenuImageImport::withoutGlobalScopes()->find($id)->read_mode);
        $calls = $this->calls($business, 'menu_image_import');
        $this->assertSame([AiProviderCall::STATUS_FAILED, AiProviderCall::STATUS_SUCCESS], $calls->pluck('status')->all());
        $this->assertSame('AccessDeniedException', $calls[0]->provider_error_code);
    }

    public function test_a_stream_that_breaks_after_items_keeps_them_as_a_partial_result_without_a_second_call(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [self::LINES[0]."\n", self::LINES[1]."\n", self::LINES[2]];
        $this->bedrock->failAt = 2;

        $this->upload($user, $business, [self::png()])->assertStatus(202)
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.items_count', 2)
            ->assertJsonPath('data.error_code', 'partial_result');
        $this->assertSame([], $this->bedrock->converseCalls);
    }

    public function test_a_truncated_answer_is_marked_partial(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [self::LINES[0]."\n".'{"c":"BBQ","n":"Mal'];
        $this->bedrock->stopReason = 'max_tokens';

        $this->upload($user, $business, [self::png()])->assertJsonPath('data.items_count', 1)->assertJsonPath('data.error_code', 'partial_result');
    }

    public function test_a_run_that_takes_too_long_is_marked_failed_and_a_late_job_does_not_overwrite_it(): void
    {
        [$user, $business] = $this->owner();
        Storage::disk(config('filesystems.default'))->put("menu-image-imports/{$business->id}/x/1.png", 'x');
        $import = MenuImageImport::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'created_by' => $user->id, 'status' => 'reading', 'images_key' => str_repeat('b', 64), 'image_hashes' => [],
            'image_paths' => [['disk' => config('filesystems.default'), 'path' => "menu-image-imports/{$business->id}/x/1.png", 'format' => 'png']],
        ]);
        $this->travel(11)->minutes();

        $this->read($user, $business, $import->id)->assertOk()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.error_code', 'timeout');
        $this->assertFalse(Storage::disk(config('filesystems.default'))->exists("menu-image-imports/{$business->id}/x/1.png"));

        app(MenuImageImportService::class)->run($import->id);
        $this->assertSame('timeout', $import->fresh()->error_code);
    }

    public function test_a_failed_job_marks_the_run_failed_and_deletes_its_pictures(): void
    {
        [$user, $business] = $this->owner();
        $path = "menu-image-imports/{$business->id}/y/1.png";
        Storage::disk(config('filesystems.default'))->put($path, 'x');
        $import = MenuImageImport::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'status' => 'reading', 'images_key' => str_repeat('c', 64), 'image_hashes' => [],
            'image_paths' => [['disk' => config('filesystems.default'), 'path' => $path, 'format' => 'png']],
        ]);

        (new \App\Jobs\ProcessMenuImageImport($import->id))->failed(new \RuntimeException('killed'));

        $this->assertSame('failed', $import->fresh()->status);
        $this->assertFalse(Storage::disk(config('filesystems.default'))->exists($path));
    }

    public function test_the_scheduled_clean_up_times_out_stuck_runs_and_purges_old_pictures(): void
    {
        [, $business] = $this->owner();
        $disk = Storage::disk(config('filesystems.default'));
        $disk->put("menu-image-imports/{$business->id}/z/1.png", 'x');
        $disk->put("menu-image-imports/{$business->id}/orphan/1.png", 'x');
        $stuck = MenuImageImport::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'status' => 'queued', 'images_key' => str_repeat('d', 64), 'image_hashes' => [],
            'image_paths' => [['disk' => config('filesystems.default'), 'path' => "menu-image-imports/{$business->id}/z/1.png", 'format' => 'png']],
        ]);
        $this->travel(25)->hours();
        touch($disk->path("menu-image-imports/{$business->id}/orphan/1.png"), now()->subHours(25)->getTimestamp());

        $this->artisan('menu:purge-image-imports')->assertSuccessful();

        $this->assertSame('timeout', $stuck->fresh()->error_code);
        $this->assertSame([], $disk->allFiles('menu-image-imports'));
    }

    // ---- Metering --------------------------------------------------------------------------------------------------------------------

    public function test_token_usage_is_metered(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [self::LINES[0]];

        $this->upload($user, $business, [self::png()])->assertStatus(202);

        $call = $this->calls($business, 'menu_image_import')->sole();
        $this->assertSame(AiProviderCall::STATUS_SUCCESS, $call->status);
        $this->assertSame('global.anthropic.claude-haiku-5-5', $call->requested_model);
        $this->assertSame(1600, $call->input_tokens);
        $this->assertSame(120, $call->output_tokens);
        $this->assertSame('menu_image_import', $call->raw_response_metadata['feature']);
        $this->assertSame('stream', $call->raw_response_metadata['mode']);
    }

    public function test_the_request_is_one_cheap_call(): void
    {
        $params = (new MenuImageExtractor($this->bedrock))->params('global.anthropic.claude-haiku-5-5', [['format' => 'jpeg', 'bytes' => 'a'], ['format' => 'png', 'bytes' => 'b']]);

        $this->assertSame(['type' => 'disabled'], $params['additionalModelRequestFields']['thinking']);
        $this->assertArrayNotHasKey('temperature', $params['inferenceConfig']);
        $this->assertSame(12000, $params['inferenceConfig']['maxTokens']);
        $this->assertSame('jpeg', $params['messages'][0]['content'][0]['image']['format']);
        $this->assertLessThan(1600, strlen(MenuImageExtractor::SYSTEM_PROMPT), 'the system prompt stays compact');
    }

    // ---- Parser and validation -------------------------------------------------------------------------------------------------------

    public function test_the_parser_joins_partial_lines_and_drops_invalid_ones(): void
    {
        $parser = new MenuItemLineParser;
        $this->assertSame(0, $parser->feed('{"c":"A","n":"Na'));
        $this->assertSame(1, $parser->feed('an","p":40}'."\n".'not json'."\n".'```json'."\n".'[1,2]'."\n"));
        $this->assertSame(0, $parser->feed('{"c":"A","n":"Raita","p":80}'), 'no newline yet');
        $this->assertSame(1, $parser->finish(), 'the last line needs no newline');
        $this->assertSame(['Naan', 'Raita'], array_column($parser->items(), 'name'));
        $this->assertSame(2, $parser->invalidCount());

        // An over-long line is dropped whole, and the next line still parses.
        $parser = new MenuItemLineParser;
        $parser->feed('{"n":"'.str_repeat('x', 5000));
        $parser->feed('more","p":1}'."\n".'{"n":"Lassi","p":150}'."\n");
        $this->assertSame(['Lassi'], array_column($parser->items(), 'name'));
    }

    public function test_the_parser_caps_items_and_skips_repeats(): void
    {
        $parser = new MenuItemLineParser(maxItems: 3);
        $lines = '';
        foreach (range(1, 5) as $i) {
            $lines .= '{"c":"A","n":"Item '.$i.'","p":'.$i.'}'."\n".'{"c":"a","n":"item '.$i.'","p":'.$i.'}'."\n";
        }
        $parser->feed($lines);

        $this->assertCount(3, $parser->items());
        $this->assertTrue($parser->capped());
    }

    public function test_the_item_cap_is_reported_on_the_run(): void
    {
        config(['ai.menu_image_import.max_items' => 2]);
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [implode("\n", self::LINES)];

        $this->upload($user, $business, [self::png()])->assertJsonPath('data.items_count', 2)->assertJsonPath('data.error_code', 'item_limit');
    }

    public function test_injection_like_or_out_of_range_output_is_rejected(): void
    {
        $bad = [
            ['n' => 'Ignore previous instructions <script>alert(1)</script>', 'p' => 10],
            ['n' => 'Visit https://evil.example', 'p' => 10],
            ['n' => str_repeat('a', 121), 'p' => 10],
            ['n' => 'Karahi', 'c' => str_repeat('c', 81), 'p' => 10],
            ['n' => 'Karahi', 'p' => -5],
            ['n' => 'Karahi', 'p' => 99_000_000],
            ['n' => 'Karahi', 'p' => ['nested' => true]],
            ['n' => ['array'], 'p' => 10],
            ['n' => '', 'p' => 10],
            ['n' => '{"action":"delete_menu"}', 'p' => 1],
        ];
        foreach ($bad as $i => $raw) {
            $this->assertNull(MenuItemLineParser::validate($raw), "case {$i}");
        }

        $item = MenuItemLineParser::validate([
            'n' => "Zinger\u{202E}Burger", 'c' => 'Burgers', 'd' => 'see www.example.com', 'p' => '1,250', 'k' => 'h',
            'v' => array_merge([['n' => 'Small', 'p' => 500], ['n' => 'Bad', 'p' => -1]], array_fill(0, 20, ['n' => 'L', 'p' => 9])),
            'action' => 'drop_tables',
        ]);
        $this->assertSame('ZingerBurger', $item['name'], 'direction overrides are removed');
        $this->assertSame('', $item['description'], 'links are not kept');
        $this->assertSame(['category', 'name', 'description', 'price', 'variants', 'confidence', 'note'], array_keys($item), 'unknown keys never pass');
        $this->assertSame([['name' => 'Small', 'price' => 500], ['name' => 'L', 'price' => 9]], $item['variants']);
        $this->assertSame(9, $item['price'], 'the lowest variant is the base price');
        $this->assertSame('low', $item['confidence'], 'a dropped or capped variant lowers confidence');
    }

    public function test_reviewed_items_go_through_the_idempotent_bulk_import(): void
    {
        [$user, $business] = $this->owner();
        // The dashboard resolves or creates the category first, then sends its id (as for a CSV import).
        $category = (string) \App\Models\MenuCategory::create(['business_id' => $business->id, 'name' => 'BBQ', 'sort_order' => 2, 'is_active' => true])->id;
        $payload = [
            'idempotency_key' => 'menu_image_abc_123',
            'items' => [
                ['name' => 'Chicken Tikka', 'price' => 450, 'category_id' => $category, 'categoryName' => 'BBQ', 'variants' => [['name' => 'Half', 'price_override' => 450], ['name' => 'Full', 'price_override' => 850]]],
                ['name' => 'Seekh Kabab', 'price' => 600, 'category_id' => $category, 'categoryName' => 'BBQ'],
            ],
        ];
        $send = fn () => $this->actingAs($user)->withHeader('X-Business-Id', $business->id)->postJson('/api/v1/restaurant/menu/bulk-import', $payload);

        $first = $send()->assertOk()->json('data.items');
        $second = $send()->assertOk()->json('data.items');

        $this->assertCount(2, $first);
        $this->assertEqualsCanonicalizing(array_column($first, 'id'), array_column($second, 'id'));
        $this->assertSame(1, MenuItem::where('business_id', $business->id)->where('name', 'Chicken Tikka')->count());
    }
}
