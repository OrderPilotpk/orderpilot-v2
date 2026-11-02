<?php

namespace Tests\Feature;

use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Support\CaseInsensitiveLike;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PostgreSQL (production) compares LIKE case-sensitively and cannot LIKE a JSON column, SQLite does neither,
 * so tests on SQLite hid searches such as "biryani" missing "Chicken Biryani". SQLite can be made to behave
 * like PostgreSQL with PRAGMA case_sensitive_like, which these tests do.
 */
class CatalogSearchCaseInsensitiveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('PRAGMA case_sensitive_like = ON');
    }

    protected function tearDown(): void
    {
        DB::statement('PRAGMA case_sensitive_like = OFF');
        parent::tearDown();
    }

    private function businessId(): string
    {
        return (string) app(FixtureRegistry::class)->make('restaurant_default')->build()->business->id;
    }

    public function test_the_helper_matches_regardless_of_case_on_text_and_json_columns(): void
    {
        $businessId = $this->businessId();
        $item = MenuItem::where('business_id', $businessId)->where('name', 'Chicken Biryani')->firstOrFail();
        $item->update(['aliases' => ['Biriyani', 'Dum Pukht']]);

        foreach (['biryani', 'BIRYANI', 'Chicken BIRYANI'] as $term) {
            $query = MenuItem::where('business_id', $businessId);
            CaseInsensitiveLike::where($query, 'name', $term);
            $this->assertSame(['Chicken Biryani'], $query->pluck('name')->all(), $term);
        }
        $byAlias = MenuItem::where('business_id', $businessId);
        CaseInsensitiveLike::where($byAlias, 'aliases', 'dum pukht');
        $this->assertSame(['Chicken Biryani'], $byAlias->pluck('name')->all(), 'A JSON column is searched as text.');
    }

    public function test_a_plain_like_is_case_sensitive_in_this_mode_which_is_the_bug(): void
    {
        $businessId = $this->businessId();

        $this->assertSame(0, MenuItem::where('business_id', $businessId)->where('name', 'like', '%biryani%')->count());
    }

    public function test_a_category_filter_ignores_case(): void
    {
        $businessId = $this->businessId();
        $category = MenuCategory::where('business_id', $businessId)->firstOrFail();

        $results = app(CatalogSearchService::class)->search($businessId, '', strtolower($category->name));
        $this->assertNotEmpty($results, 'Category "'.strtolower($category->name).'" must find items of "'.$category->name.'".');

        $browse = app(CatalogSearchService::class)->browse($businessId, strtoupper($category->name));
        $this->assertNotEmpty(json_encode($browse));
        $this->assertStringContainsString($category->name, json_encode($browse));
    }

    public function test_add_on_search_ignores_case(): void
    {
        $businessId = $this->businessId();

        $found = app(CatalogSearchService::class)->searchAddOns($businessId, 'extra cheese');

        $this->assertNotEmpty($found);
        $this->assertContains('Extra Cheese', array_column($found, 'name'));
    }

    public function test_the_item_search_still_finds_dishes_by_a_lower_case_word(): void
    {
        $businessId = $this->businessId();

        $names = array_column(app(CatalogSearchService::class)->search($businessId, 'biryani'), 'name');

        $this->assertContains('Chicken Biryani', $names);
    }
}
