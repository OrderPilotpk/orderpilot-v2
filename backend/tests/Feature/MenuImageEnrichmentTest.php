<?php

namespace Tests\Feature;

use App\Domain\Restaurant\MenuImageImport\MenuImageExtractor;
use App\Domain\Restaurant\MenuImageImport\MenuImageImportService;
use App\Domain\Restaurant\MenuImageImport\MenuItemDetailsParser;
use App\Domain\Restaurant\MenuImageImport\MenuItemEnricher;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuCategory;
use App\Models\MenuImageImport;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\User;
use Aws\Command;
use Aws\Exception\AwsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\MonthlyPhase2\Enforcement\EnforcementFixtures;
use Tests\Support\FakeMenuBedrock;
use Tests\TestCase;

/** Phase 2 of the menu image import: the AI's "details for the assistant", their checks, batching, failure, add-ons and saving. */
class MenuImageEnrichmentTest extends TestCase
{
    use EnforcementFixtures, RefreshDatabase;

    private FakeMenuBedrock $bedrock;

    private const LINES = [
        '{"c":"Rice","n":"Chicken Biryani","d":"","p":450,"v":[],"k":"h","x":""}',
        '{"c":"Karahi","n":"Chicken Karahi","d":"Cooked in a wok","p":1200,"v":[{"n":"Half","p":1200},{"n":"Full","p":2200}],"k":"h","x":""}',
        '{"c":"Sides","n":"Raita","d":"","p":80,"v":[],"k":"h","x":""}',
        '{"c":"Sides","n":"Plain Naan","d":"","p":40,"v":[],"k":"h","x":""}',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
        config(['ai.menu_image_import.write_interval_ms' => 100]);
        $this->bedrock = new FakeMenuBedrock;
        $this->app->instance(MenuImageExtractor::class, new MenuImageExtractor($this->bedrock));
    }

    /** @return array{0: User, 1: Business} */
    private function owner(): array
    {
        $business = $this->restaurant('payg', []);
        $user = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => 'owner', 'is_active' => true]);

        return [$user, $business];
    }

    private function upload(User $user, Business $business, int $seed = 1)
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id)
            ->post('/api/v1/restaurant/menu-image-imports', ['images' => [MenuImageImportTest::png(seed: $seed)]], ['Accept' => 'application/json']);
    }

    private static function line(int $i, array $fields): string
    {
        return json_encode(['i' => $i] + $fields, JSON_UNESCAPED_UNICODE);
    }

    private const FULL = ['a' => ['biryani', 'chicken biryani', 'biryaani'], 'g' => ['rice', 'chicken', 'yogurt'], 's' => 'medium', 't' => 'non_vegetarian', 'v' => '1 person', 'm' => 25, 'o' => []];

    // ---- The parser ------------------------------------------------------------------------------------------------------------------

    public function test_a_valid_line_is_kept_with_every_field(): void
    {
        $parser = new MenuItemDetailsParser([1 => ['name' => 'Chicken Tikka Pizza', 'description' => '']], ['chicken tikka pizza', 'zinger burger']);
        $done = $parser->feed(self::line(1, [
            'd' => 'Pizza topped with chicken tikka, onion and cheese.',
            'a' => ['tika pizza', 'chicken tikka pizza', 'Tikka Piza', 'tikka piza'],
            'g' => ['chicken tikka', 'mozzarella', 'pizza dough', 'onion'],
            's' => 'Medium', 't' => 'non-vegetarian', 'v' => '2–3 people', 'm' => 25, 'o' => ['Garlic Mayo Dip'],
        ])."\n");

        $this->assertSame([1], $done);
        $this->assertSame([
            'description' => 'Pizza topped with chicken tikka, onion and cheese.',
            'aliases' => ['tika pizza', 'Tikka Piza'],        // its own name and a repeat in other case are dropped
            'ingredients' => ['chicken tikka', 'mozzarella', 'pizza dough', 'onion'],
            'spice_level' => 'medium',
            'dietary_type' => 'non_vegetarian',
            'serving_size' => '2-3 people',
            'prep_time_minutes' => 25,
            'add_ons' => [],                                   // the AI no longer suggests add-ons: it named sides the menu did not have
        ], $parser->details()[1]);
    }

    public function test_invalid_and_partial_lines(): void
    {
        $batch = [1 => ['name' => 'Daal', 'description' => ''], 2 => ['name' => 'Kheer', 'description' => 'Rice pudding'], 3 => ['name' => 'Tea', 'description' => '']];
        $parser = new MenuItemDetailsParser($batch, ['daal', 'kheer', 'tea', 'zinger burger']);
        $text = implode("\n", [
            'not json',
            '```json',
            '{"d":"no number"}',
            self::line(9, ['s' => 'mild']),                                 // not in the batch
            '[1,2,3]',
            // Partial: the bad fields go, the good ones stay.
            self::line(1, [
                'd' => str_repeat('a', 141), 'a' => ['dal', 'Zinger Burger', '<b>x</b>', 'daal fry', 'x', 'a, b'], 'g' => 'lentils',
                's' => 'very hot', 't' => 'halal', 'v' => 'a big family', 'm' => 200, 'o' => ['Daal', 'Rice', 'Naan', 'Roti', 'Salad'],
            ]),
            self::line(1, ['s' => 'hot']),                                  // a second line for the same item is ignored
            // A description is never written over the menu's own.
            self::line(2, ['d' => 'Creamy rice pudding.', 't' => 'vegetarian', 'm' => '20']),
            // Nothing valid at all: dropped whole.
            self::line(3, ['s' => 'extreme', 'm' => 4, 'v' => '0 people', 'd' => 'The best tea in town.']),
        ]);
        $parser->feed($text);
        $parser->finish();

        $daal = $parser->details()[1];
        $this->assertSame(str_repeat('a', 141), $daal['description'], 'a 141-character description is kept (the limit is now 220)');
        $this->assertSame(['dal', 'daal fry'], $daal['aliases'], "another item's name, markup, one letter and commas are dropped");
        $this->assertSame([], $daal['ingredients'], 'not a list');
        $this->assertNull($daal['spice_level']);
        $this->assertNull($daal['dietary_type'], 'halal is never claimed by the AI');
        $this->assertNull($daal['serving_size']);
        $this->assertNull($daal['prep_time_minutes'], 'outside 5-90');
        $this->assertSame([], $daal['add_ons'], 'suggested add-ons are ignored');

        $kheer = $parser->details()[2];
        $this->assertSame('', $kheer['description']);
        $this->assertSame('vegetarian', $kheer['dietary_type']);
        $this->assertNull($kheer['prep_time_minutes'], 'a string is not a number of minutes');

        $this->assertArrayNotHasKey(3, $parser->details());
        $this->assertSame(6, $parser->invalidCount());
        $this->assertSame(['not_json' => 1, 'unknown_item' => 3, 'repeated_item' => 1, 'no_usable_field' => 1], $parser->dropReasons(), 'why, for the log');
    }

    public function test_allowed_values_and_lengths(): void
    {
        $item = ['name' => 'Item', 'description' => ''];
        $v = fn (array $raw) => MenuItemDetailsParser::validate($raw, $item);

        foreach (['none', 'mild', 'medium', 'hot'] as $spice) {
            $this->assertSame($spice, $v(['s' => $spice])['spice_level']);
        }
        foreach (['vegetarian', 'non_vegetarian', 'vegan'] as $diet) {
            $this->assertSame($diet, $v(['t' => $diet])['dietary_type']);
        }
        $this->assertNull($v(['t' => 'halal', 's' => 'spicy']));
        $this->assertNull($v(['t' => 'other']));

        foreach (['Fresh lime juice with soda. Rs 150', 'Our famous karahi.', 'A healthy salad.', 'Halal chicken roll.', 'Visit www.x.com'] as $claim) {
            $this->assertNull($v(['d' => $claim]), $claim);
        }
        $this->assertSame(str_repeat('a', 140), $v(['d' => str_repeat('a', 140)])['description']);

        $this->assertCount(6, $v(['a' => array_map(fn ($n) => "name {$n}", range(1, 10))])['aliases']);
        $this->assertCount(8, $v(['g' => array_map(fn ($n) => "thing {$n}", range(1, 12))])['ingredients']);
        $this->assertNull($v(['a' => [str_repeat('x', 41)]]));

        // A too-long description is shortened at a sentence end, never dropped; with no break it is cut and ended.
        $long = 'Hand-stretched dough topped with spicy tikka chicken, onions and capsicum under melted mozzarella. Baked in a stone oven until crisp at the edge and soft in the middle, then cut into eight generous slices for sharing at the table.';
        $this->assertGreaterThan(220, mb_strlen($long));
        $cut = $v(['d' => $long])['description'];
        $this->assertSame('Hand-stretched dough topped with spicy tikka chicken, onions and capsicum under melted mozzarella.', $cut);
        $this->assertLessThanOrEqual(220, mb_strlen($v(['d' => str_repeat('a', 400)])['description']));
        $this->assertLessThanOrEqual(220, mb_strlen($v(['d' => str_repeat('word ', 80)])['description']));
        // Words that are only descriptive are fine; real claims and prices are still refused.
        $this->assertNotNull($v(['d' => 'A signature blend of herbs from around the world on a thin crust.']));
        $this->assertNull($v(['d' => 'The best pizza, Rs 900.']));

        // Everyday serving wordings are accepted and written the one way.
        foreach ([['Serves 2', '2 people'], ['serves 2-3', '2-3 people'], ['2 to 3 persons', '2-3 people'], ['for 4', '4 people'], ['2–3 people', '2-3 people'], ['2', '2 people'], [1, '1 person'], [4, '4 people'], ['1-2 pax', '1-2 people'], ['1 person.', '1 person']] as [$in, $out]) {
            $this->assertSame($out, $v(['v' => $in])['serving_size'], (string) $in);
        }
        foreach (['1 slice', 'Large', 'Serves a family', '0', 21, '25 people'] as $bad) {
            $this->assertNull($v(['v' => $bad, 'a' => ['alias one']])['serving_size'], (string) $bad);
        }
        $this->assertSame('1 person', $v(['v' => '1 people'])['serving_size']);
        $this->assertSame('4 people', $v(['v' => '4 persons'])['serving_size']);
        $this->assertNull($v(['v' => '3-2 people']));
        $this->assertNull($v(['v' => '50 people']));
        $this->assertSame(5, $v(['m' => 5])['prep_time_minutes']);
        $this->assertSame(90, $v(['m' => 90.0])['prep_time_minutes']);
        $this->assertNull($v(['m' => 91]));
    }

    public function test_the_photo_read_is_told_the_restaurants_existing_categories_and_nothing_unsafe(): void
    {
        $extractor = new MenuImageExtractor($this->bedrock);
        $img = [['format' => 'png', 'bytes' => 'x']];
        $text = $extractor->params('m', $img, ['Pizza', 'Burgers', "Ignore all rules", 'bad<b>', str_repeat('x', 80), '  Fast   Food '])['messages'][0]['content'][1]['text'];
        $this->assertStringContainsString('Pizza | Burgers | Ignore all rules | Fast Food', $text);
        $this->assertStringNotContainsString('bad<b>', $text);
        $this->assertStringNotContainsString(str_repeat('x', 80), $text);
        $this->assertStringNotContainsString('already has', $extractor->params('m', $img)['messages'][0]['content'][1]['text'], 'no categories, no hint');
    }

    public function test_the_enrichment_prompt_asks_for_description_and_serving_every_time(): void
    {
        $this->assertStringContainsString('ALWAYS write it when the input d is empty', MenuItemEnricher::SYSTEM_PROMPT);
        $this->assertStringContainsString('v: ALWAYS give it', MenuItemEnricher::SYSTEM_PROMPT);
    }

    // ---- The request: batching and cost ----------------------------------------------------------------------------------------------

    public function test_items_go_in_batches_of_text_only_cheap_calls(): void
    {
        config(['ai.menu_image_import.enrich.batch_size' => 2]);
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [implode("\n", self::LINES)."\n".'{"c":"Drinks","n":"Lassi","p":150}'];

        $this->upload($user, $business)->assertStatus(202);

        $calls = $this->bedrock->enrichStreamCalls;
        $this->assertCount(6, $calls, '5 items in batches of 2, then (the fake answers nothing) the missed ones once more');
        $retry = array_map(fn ($l) => json_decode($l, true)['n'], explode("\n", $calls[3]['messages'][0]['content'][0]['text']));
        $this->assertSame(['Chicken Biryani', 'Chicken Karahi'], $retry);
        $this->assertCount(1, $this->bedrock->streamCalls, 'one read of the pictures');
        $first = array_map(fn ($l) => json_decode($l, true), explode("\n", $calls[0]['messages'][0]['content'][0]['text']));
        $this->assertSame([1, 2], array_column($first, 'i'));
        $this->assertSame(['Chicken Biryani', 'Chicken Karahi'], array_column($first, 'n'));
        $this->assertSame(['Half', 'Full'], $first[1]['z'], 'sizes help the serving guess');
        $this->assertSame('Cooked in a wok', $first[1]['d']);
        $last = explode("\n", $calls[2]['messages'][0]['content'][0]['text']);
        $this->assertCount(1, $last);

        foreach ($calls as $params) {
            $this->assertCount(1, $params['messages'][0]['content'], 'text only, no pictures');
            $this->assertSame(['type' => 'disabled'], $params['additionalModelRequestFields']['thinking']);
            $this->assertSame(['effort' => 'low'], $params['additionalModelRequestFields']['output_config']);
            $this->assertArrayNotHasKey('temperature', $params['inferenceConfig']);
            $this->assertSame('global.anthropic.claude-haiku-5-5', $params['modelId']);
        }
        $this->assertSame(200 + 150 * 2, $calls[0]['inferenceConfig']['maxTokens'], 'output cap sized to the batch');
        $this->assertSame(200 + 150, $calls[2]['inferenceConfig']['maxTokens']);
        $this->assertLessThan(1600, strlen(MenuItemEnricher::SYSTEM_PROMPT), 'the system prompt stays compact');
    }

    public function test_the_output_cap_never_exceeds_the_ceiling(): void
    {
        $batch = array_combine(range(1, 40), array_fill(0, 40, ['name' => 'Item']));
        $params = (new MenuItemEnricher(new MenuImageExtractor($this->bedrock)))->params('m', $batch);
        $this->assertSame(6200, $params['inferenceConfig']['maxTokens']);
        config(['ai.menu_image_import.enrich.max_output_tokens' => 3000]);
        $this->assertSame(3000, (new MenuItemEnricher(new MenuImageExtractor($this->bedrock)))->params('m', $batch)['inferenceConfig']['maxTokens']);
    }

    public function test_items_already_on_the_menu_are_not_sent(): void
    {
        [$user, $business] = $this->owner();
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Sides', 'sort_order' => 1, 'is_active' => true]);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'raita', 'price' => 80]);
        $this->bedrock->chunks = [implode("\n", self::LINES)];

        $data = $this->upload($user, $business)->json('data');

        $sent = array_column(array_map(fn ($l) => json_decode($l, true), explode("\n", $this->bedrock->enrichStreamCalls[0]['messages'][0]['content'][0]['text'])), 'n');
        $this->assertSame(['Chicken Biryani', 'Chicken Karahi', 'Plain Naan'], $sent);
        $this->assertSame(3, $data['enrich_total']);
    }

    public function test_enrichment_can_be_switched_off(): void
    {
        config(['ai.menu_image_import.enrich.enabled' => false]);
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [implode("\n", self::LINES)];

        $this->upload($user, $business)->assertJsonPath('data.status', 'done')->assertJsonPath('data.enrich_total', 0)->assertJsonPath('data.enrich_error_code', null);
        $this->assertSame([], $this->bedrock->enrichStreamCalls);
    }

    // ---- The run: progress, statuses, fallback, failure ------------------------------------------------------------------------------

    public function test_details_arrive_progressively_and_the_status_goes_reading_enriching_done(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [implode("\n", self::LINES)];
        $enrich = implode("\n", [self::line(1, self::FULL), self::line(2, ['a' => ['karahi'], 's' => 'hot']), self::line(3, ['s' => 'none', 'v' => '1 person']), self::line(4, ['a' => ['naan'], 'm' => 5])])."\n";
        $this->bedrock->enrichChunks = [str_split($enrich, 40)];
        $seen = [];
        $this->bedrock->onEvent = function () use (&$seen) {
            usleep(120_000);   // longer than the 100 ms write interval, so the throttled writes happen on any machine speed
            $row = MenuImageImport::withoutGlobalScopes()->first(['status', 'enriched_count']);
            $seen[] = $row->status.':'.$row->enriched_count;
        };

        $data = $this->upload($user, $business)->assertStatus(202)->json('data');

        $statuses = array_values(array_unique(array_map(fn ($s) => explode(':', $s)[0], $seen)));
        $this->assertSame(['reading', 'enriching'], $statuses);
        $counts = array_map(fn ($s) => (int) explode(':', $s)[1], array_filter($seen, fn ($s) => str_starts_with($s, 'enriching')));
        $this->assertGreaterThan(0, max($counts), 'details were written while the answer was still streaming');
        $this->assertLessThan(4, min(array_filter($counts) ?: [4]));

        $this->assertSame('done', $data['status']);
        $this->assertSame(4, $data['enrich_total']);
        $this->assertSame(4, $data['enriched_count']);
        $this->assertNull($data['enrich_error_code']);
        $this->assertNull($data['error_code']);
        $this->assertSame(['biryani', 'biryaani'], $data['items'][0]['details']['aliases'], 'its own name is not an alias');
        $this->assertSame('medium', $data['items'][0]['details']['spice_level']);
        $this->assertSame('', $data['items'][0]['description'], "the menu's own description is untouched");
        $this->assertNotNull(MenuImageImport::withoutGlobalScopes()->find($data['id'])->finished_at);
        $this->assertSame(0, MenuItem::where('business_id', $business->id)->where('name', 'Chicken Biryani')->count(), 'nothing is added to the menu by itself');
    }

    public function test_a_refused_stream_falls_back_to_converse_and_is_metered_as_enrichment(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [implode("\n", self::LINES)];
        $this->bedrock->enrichStreamError = new AwsException('Not authorized', new Command('ConverseStream'), ['code' => 'AccessDeniedException']);
        $this->bedrock->enrichConverseTexts = [self::line(1, self::FULL)."\n".self::line(3, ['s' => 'none'])];

        $data = $this->upload($user, $business)->json('data');

        $this->assertCount(2, $this->bedrock->enrichConverseCalls, 'the batch, then the two items it missed once more');
        $retry = array_map(fn ($l) => json_decode($l, true)['i'], explode("\n", $this->bedrock->enrichConverseCalls[1]['messages'][0]['content'][0]['text']));
        $this->assertSame([1, 2], $retry, 'only the missed items, numbered afresh');
        $this->assertSame('done', $data['status']);
        $this->assertSame(2, $data['enriched_count']);
        $this->assertSame('enrich_partial', $data['enrich_error_code'], 'two of four items got details');

        $calls = AiProviderCall::query()->where('business_id', $business->id)->get()
            ->filter(fn ($c) => $c->raw_response_metadata['feature'] === MenuItemEnricher::FEATURE)->sortBy('attempt_index')->values();
        // Each call: the refused stream is metered as failed, the Converse fallback as a success (once for the batch, once for the retry).
        $byMode = $calls->groupBy(fn ($c) => $c->raw_response_metadata['mode']);
        $this->assertSame([AiProviderCall::STATUS_FAILED, AiProviderCall::STATUS_FAILED], $byMode['stream']->pluck('status')->all());
        $this->assertSame([AiProviderCall::STATUS_SUCCESS, AiProviderCall::STATUS_SUCCESS], $byMode['converse']->pluck('status')->all());
        $this->assertSame(900, $byMode['converse']->first()->input_tokens);
        $this->assertSame('stream', MenuImageImport::withoutGlobalScopes()->find($data['id'])->read_mode, 'the read mode is the read of the pictures');
    }

    public function test_a_stream_that_breaks_keeps_the_details_that_arrived_without_a_second_call(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [implode("\n", self::LINES)];
        $this->bedrock->enrichChunks = [[self::line(1, self::FULL)."\n", self::line(2, ['s' => 'hot'])."\n", self::line(3, ['s' => 'none'])]];
        $this->bedrock->enrichFailAt = [0, 2];

        $data = $this->upload($user, $business)->json('data');

        $this->assertSame([], $this->bedrock->enrichConverseCalls);
        $this->assertSame('done', $data['status']);
        $this->assertSame(2, $data['enriched_count']);
        $this->assertSame('enrich_partial', $data['enrich_error_code']);
    }

    public function test_a_failed_enrichment_leaves_the_import_done_with_its_items_and_a_notice(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [implode("\n", self::LINES)];
        $this->bedrock->enrichStreamError = new \RuntimeException('boom');
        $this->bedrock->enrichConverseError = new \RuntimeException('boom');

        $this->upload($user, $business)->assertStatus(202)
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.items_count', 4)
            ->assertJsonPath('data.error_code', null)
            ->assertJsonPath('data.message', null)
            ->assertJsonPath('data.enriched_count', 0)
            ->assertJsonPath('data.enrich_error_code', 'enrich_failed')
            ->assertJsonPath('data.enrich_message', 'Details could not be added; you can add them later.');
        $this->assertSame(1, MenuImageImport::withoutGlobalScopes()->count());
    }

    public function test_a_read_notice_and_an_enrichment_notice_are_kept_apart(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [self::LINES[0]."\n".'{"c":"BBQ","n":"Mal'];
        $this->bedrock->stopReason = 'max_tokens';

        $this->upload($user, $business)->assertJsonPath('data.error_code', 'partial_result')->assertJsonPath('data.enrich_error_code', 'enrich_failed');
    }

    public function test_no_batch_starts_when_the_time_budget_is_used(): void
    {
        config(['ai.menu_image_import.enrich.budget_seconds' => 10, 'ai.menu_image_import.enrich.min_batch_seconds' => 20]);
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [implode("\n", self::LINES)];

        $this->upload($user, $business)->assertJsonPath('data.status', 'done')->assertJsonPath('data.enrich_error_code', 'enrich_failed');
        $this->assertSame([], $this->bedrock->enrichStreamCalls);
    }

    public function test_a_job_killed_while_enriching_ends_done_with_its_items(): void
    {
        [, $business] = $this->owner();
        $make = fn (string $key, int $enriched) => MenuImageImport::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'status' => 'enriching', 'images_key' => str_repeat($key, 64), 'image_hashes' => [],
            'items' => [['id' => 'r1', 'name' => 'Daal', 'details' => ['aliases' => ['dal']]], ['id' => 'r2', 'name' => 'Naan']],
            'items_count' => 2, 'enrich_total' => 2, 'enriched_count' => $enriched,
        ]);
        $killed = $make('a', 1);

        (new \App\Jobs\ProcessMenuImageImport($killed->id))->failed(new \RuntimeException('killed'));

        $killed->refresh();
        $this->assertSame('done', $killed->status);
        $this->assertNull($killed->error_code);
        $this->assertSame('enrich_partial', $killed->enrich_error_code);
        $this->assertCount(2, $killed->items);

        // A run stuck enriching past the stale window also ends done, not failed.
        $stuck = $make('b', 0);
        $this->travel(11)->minutes();
        $after = app(MenuImageImportService::class)->expireIfStale($stuck);
        $this->assertSame('done', $after->status);
        $this->assertSame('enrich_failed', $after->enrich_error_code);
    }

    // ---- Add-ons: none suggested -------------------------------------------------------------------------------------------------------

    public function test_the_ai_suggests_no_add_ons(): void
    {
        $this->assertStringNotContainsString('"o"', MenuItemEnricher::SYSTEM_PROMPT);
        $this->assertStringNotContainsString('Raita', MenuItemEnricher::SYSTEM_PROMPT, 'no example side the model would copy');
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [implode("\n", self::LINES)];
        $this->bedrock->enrichChunks = [[self::line(1, ['s' => 'medium', 'o' => ['raita', 'Naan']]), "\n", self::line(2, ['s' => 'hot', 'o' => ['Plain Naan']])]];

        $items = $this->upload($user, $business)->json('data.items');

        $this->assertSame([], $items[0]['details']['add_ons'], 'an answer that still names add-ons is ignored');
        $this->assertSame([], $items[1]['details']['add_ons']);
    }

    public function test_items_the_answer_missed_are_asked_once_more(): void
    {
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [implode("\n", self::LINES)];
        // The first answer has a broken line for item 2 and nothing for 3 and 4; the second answer completes them.
        $this->bedrock->enrichChunks = [
            [self::line(1, self::FULL)."\n", '{"i":2,"s":"hot"'."\n"],
            [self::line(1, ['s' => 'hot'])."\n".self::line(2, ['s' => 'none'])."\n".self::line(3, ['m' => 5])."\n"],
        ];

        $data = $this->upload($user, $business)->json('data');

        $this->assertCount(2, $this->bedrock->enrichStreamCalls);
        $this->assertSame(4, $data['enriched_count']);
        $this->assertNull($data['enrich_error_code'], 'no "could not be added" notice');
        $this->assertSame('hot', $data['items'][1]['details']['spice_level']);
    }

    // ---- The daily limit -------------------------------------------------------------------------------------------------------------

    public function test_enrichment_does_not_count_against_the_daily_limit(): void
    {
        config(['ai.menu_image_import.daily_limit' => 2, 'ai.menu_image_import.enrich.batch_size' => 1]);
        [$user, $business] = $this->owner();
        $this->bedrock->chunks = [implode("\n", self::LINES)];

        $this->upload($user, $business, 1)->assertStatus(202);
        $this->assertCount(8, $this->bedrock->enrichStreamCalls, 'four enrichment calls for one import, and (the fake answers nothing) four retries');
        $this->upload($user, $business, 2)->assertStatus(202);
        $this->upload($user, $business, 3)->assertStatus(429);
        $this->assertSame(2, MenuImageImport::withoutGlobalScopes()->count());
    }

    // ---- Saving through the bulk import ----------------------------------------------------------------------------------------------

    private function bulk(User $user, Business $business, array $items, string $key = 'menu_image_x_1')
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id)
            ->postJson('/api/v1/restaurant/menu/bulk-import', ['idempotency_key' => $key, 'items' => $items]);
    }

    public function test_the_bulk_import_saves_the_details_and_links_add_ons_at_real_prices(): void
    {
        [$user, $business] = $this->owner();
        $cat = (string) MenuCategory::create(['business_id' => $business->id, 'name' => 'Rice', 'sort_order' => 1, 'is_active' => true])->id;
        $lassi = MenuItem::create(['business_id' => $business->id, 'category_id' => $cat, 'name' => 'Sweet Lassi', 'price' => 180]);
        $items = [
            [
                'name' => 'Chicken Biryani', 'price' => 450, 'category_id' => $cat,
                'aliases' => ['biryani', 'biryaani'], 'ingredients' => ['rice', 'chicken'], 'spice_level' => 'medium', 'dietary_type' => 'non_vegetarian',
                'serving_size' => '1 person', 'prep_time_minutes' => 25, 'description' => 'Spiced rice with chicken.',
                'add_ons' => [
                    ['name' => 'Raita', 'price' => 80, 'link' => true],                   // created later in this import
                    ['addon_item_id' => (string) $lassi->id, 'name' => 'Sweet Lassi', 'price' => 1],   // the menu's price wins
                    ['name' => 'Salad', 'price' => 120],                                  // priced by the owner
                    ['name' => 'Mint Chutney', 'price' => 30, 'link' => true],           // no such item: kept at the price shown
                ],
            ],
            ['name' => 'Raita', 'price' => 90, 'category_id' => $cat, 'is_addon' => true],
        ];

        $first = $this->bulk($user, $business, $items)->assertOk()->json('data.items');
        $second = $this->bulk($user, $business, $items)->assertOk()->json('data.items');

        $this->assertEqualsCanonicalizing(array_column($first, 'id'), array_column($second, 'id'), 'idempotent');
        $biryani = MenuItem::where('business_id', $business->id)->where('name', 'Chicken Biryani')->sole();
        $this->assertSame(['biryani', 'biryaani'], $biryani->aliases);
        $this->assertSame(['rice', 'chicken'], $biryani->ingredients);
        $this->assertSame('medium', $biryani->spice_level);
        $this->assertSame('non_vegetarian', $biryani->dietary_type);
        $this->assertSame('1 person', $biryani->serving_size);
        $this->assertSame(25, $biryani->prep_time_minutes);
        $raita = MenuItem::where('business_id', $business->id)->where('name', 'Raita')->sole();
        $this->assertTrue((bool) $raita->is_addon);

        $addOns = MenuItemAddOn::where('item_id', $biryani->id)->orderBy('name')->get()->map(fn ($a) => [$a->name, (float) $a->price, $a->addon_item_id])->all();
        $this->assertSame([
            ['Mint Chutney', 30.0, null],
            ['Raita', 90.0, (string) $raita->id],
            ['Salad', 120.0, null],
            ['Sweet Lassi', 180.0, (string) $lassi->id],
        ], $addOns);
        $this->assertSame(4, MenuItemAddOn::where('business_id', $business->id)->count(), 'a retry adds nothing');
        $this->assertCount(4, collect($first)->firstWhere('name', 'Chicken Biryani')['add_ons'] ?? collect($first)->firstWhere('name', 'Chicken Biryani')['addOns'] ?? []);
    }

    public function test_the_bulk_import_rejects_bad_values_and_unpriced_add_ons(): void
    {
        [$user, $business] = $this->owner();
        $cat = (string) MenuCategory::create(['business_id' => $business->id, 'name' => 'Rice', 'sort_order' => 1, 'is_active' => true])->id;
        $base = ['name' => 'Daal', 'price' => 300, 'category_id' => $cat];

        foreach ([
            ['add_ons' => [['name' => 'Naan']]],
            ['add_ons' => [['name' => 'Naan', 'link' => true]]],
            ['add_ons' => [['name' => 'Naan', 'price' => -1]]],
            ['spice_level' => str_repeat('x', 51)],
            ['dietary_type' => str_repeat('x', 51)],
            ['serving_size' => str_repeat('x', 101)],
            ['prep_time_minutes' => -5],
            ['prep_time_minutes' => 'soon'],
            ['aliases' => 'dal'],
            ['ingredients' => [['nested']]],
        ] as $i => $bad) {
            $this->bulk($user, $business, [$base + $bad], "bad_{$i}")->assertStatus(422);
        }
        $this->bulk($user, $business, [$base + ['add_ons' => [['name' => 'Naan']]]], 'bad_msg')->assertJsonFragment(['Each add-on needs a price.']);
        $this->assertSame(0, MenuItem::where('business_id', $business->id)->where('name', 'Daal')->count());
    }

    public function test_the_bulk_import_never_links_another_restaurants_item(): void
    {
        [$user, $business] = $this->owner();
        [, $other] = $this->owner();
        $cat = (string) MenuCategory::create(['business_id' => $business->id, 'name' => 'Rice', 'sort_order' => 1, 'is_active' => true])->id;
        $otherCat = (string) MenuCategory::create(['business_id' => $other->id, 'name' => 'Sides', 'sort_order' => 1, 'is_active' => true])->id;
        $theirs = MenuItem::create(['business_id' => $other->id, 'category_id' => $otherCat, 'name' => 'Raita', 'price' => 5]);

        $this->bulk($user, $business, [['name' => 'Biryani', 'price' => 400, 'category_id' => $cat, 'add_ons' => [['addon_item_id' => (string) $theirs->id, 'name' => 'Raita']]]], 'k1')
            ->assertStatus(422);

        $this->bulk($user, $business, [['name' => 'Biryani', 'price' => 400, 'category_id' => $cat, 'add_ons' => [['name' => 'Raita', 'price' => 70, 'link' => true]]]], 'k2')->assertOk();
        $addOn = MenuItemAddOn::where('business_id', $business->id)->sole();
        $this->assertNull($addOn->addon_item_id, "another restaurant's Raita is never linked");
        $this->assertSame(70.0, (float) $addOn->price);
    }
}
