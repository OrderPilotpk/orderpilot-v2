<?php

namespace Tests\PostgresConcurrency;

use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Models\MenuItem;
use App\Support\CaseInsensitiveLike;
use Tests\TestCase;

/**
 * Menu search on a real PostgreSQL server. PostgreSQL compares LIKE case-sensitively, which SQLite hides. Run with:
 *   php vendor/bin/phpunit -c phpunit.pgsql.xml --filter PostgresCatalogSearchTest
 */
class PostgresCatalogSearchTest extends TestCase
{
    private string $businessId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');

        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $this->businessId = (string) $fixture->business->id;
        MenuItem::where('business_id', $this->businessId)->where('name', 'Chicken Biryani')->update(['aliases' => ['Biriyani', 'Dum Pukht']]);
    }

    public function test_a_plain_like_is_case_sensitive_on_postgres_which_is_the_bug(): void
    {
        $this->assertSame(0, MenuItem::where('business_id', $this->businessId)->where('name', 'like', '%biryani%')->count());
        $this->assertSame(1, MenuItem::where('business_id', $this->businessId)->where('name', 'like', '%Biryani%')->count());
    }

    public function test_the_helper_matches_any_case_on_text_and_json_columns(): void
    {
        foreach (['biryani', 'BIRYANI', 'Chicken BIRYANI'] as $term) {
            $query = MenuItem::where('business_id', $this->businessId);
            CaseInsensitiveLike::where($query, 'name', $term);
            $this->assertSame(['Chicken Biryani'], $query->pluck('name')->all(), $term);
        }
        $byAlias = MenuItem::where('business_id', $this->businessId);
        CaseInsensitiveLike::where($byAlias, 'aliases', 'dum pukht');
        $this->assertSame(['Chicken Biryani'], $byAlias->pluck('name')->all());
    }

    public function test_the_catalog_search_finds_dishes_categories_and_add_ons_in_lower_case(): void
    {
        $catalog = app(CatalogSearchService::class);

        $this->assertContains('Chicken Biryani', array_column($catalog->search($this->businessId, 'biryani'), 'name'));
        $this->assertContains('Zinger Burger', array_column($catalog->search($this->businessId, '', 'burgers'), 'name'));
        $this->assertContains('Extra Cheese', array_column($catalog->searchAddOns($this->businessId, 'extra cheese'), 'name'));
        $this->assertContains('Chicken Biryani', array_column($catalog->search($this->businessId, 'dum pukht'), 'name'), 'Aliases are searched too.');
    }
}
