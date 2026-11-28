<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The daily bot budget counts ai_runs per business and day on every customer message, so that lookup must be indexed. */
class AiRunsBudgetIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_ai_runs_has_an_index_for_the_per_business_per_day_count(): void
    {
        $this->assertTrue(Schema::hasIndex('ai_runs', ['business_id', 'created_at']), 'ai_runs needs an index on (business_id, created_at).');
    }
}
