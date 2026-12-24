<?php

namespace Tests\Feature\MonthlyPhase2\Enforcement;

use App\Domain\Agent\Capabilities\KnowledgeCapability;
use App\Domain\Agent\Tools\SearchKnowledgeTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Knowledge\Contracts\KnowledgeIndexer;
use App\Domain\Knowledge\Services\FaqSearchService;
use App\Jobs\IndexKnowledgeSource;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\KnowledgeFaq;
use App\Models\KnowledgeSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/** knowledge_faqs: AI reads and indexing stop for a monthly plan without it; every document and FAQ is kept. */
class KnowledgeEnforcementTest extends TestCase
{
    use EnforcementFixtures, RefreshDatabase;

    private function faq(Business $b): KnowledgeFaq
    {
        return KnowledgeFaq::create(['business_id' => $b->id, 'question' => 'Do you have a family hall available?', 'answer' => 'Yes, an air-conditioned family hall on the first floor.', 'is_active' => true]);
    }

    private function context(Business $b): ToolContext
    {
        $customer = Customer::create(['business_id' => $b->id, 'name' => 'C', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $conversation = Conversation::create(['business_id' => $b->id, 'customer_id' => $customer->id, 'status' => 'active', 'channel' => 'whatsapp']);

        return new ToolContext($b, $conversation, 'm-1');
    }

    public function test_monthly_without_knowledge_faqs_cannot_read_but_the_data_is_kept(): void
    {
        $b = $this->restaurant('monthly', ['ai_bot']);
        $this->faq($b);

        $this->assertSame([], app(FaqSearchService::class)->search($b->id, 'family hall'));
        $this->assertFalse(app(KnowledgeCapability::class)->appliesTo($b));
        $this->assertSame('not_found', app(SearchKnowledgeTool::class)->execute(['query' => 'family hall'], $this->context($b))->status);
        $this->assertSame(1, KnowledgeFaq::where('business_id', $b->id)->count(), 'the FAQ is still stored');
    }

    public function test_monthly_with_knowledge_faqs_reads(): void
    {
        $b = $this->restaurant('monthly', ['ai_bot', 'knowledge_faqs']);
        $this->faq($b);

        $this->assertNotEmpty(app(FaqSearchService::class)->search($b->id, 'family hall'));
        $this->assertTrue(app(KnowledgeCapability::class)->appliesTo($b));
        $this->assertSame('ok', app(SearchKnowledgeTool::class)->execute(['query' => 'family hall'], $this->context($b))->status);
    }

    public function test_indexing_is_skipped_and_the_source_is_untouched_when_not_entitled(): void
    {
        $b = $this->restaurant('monthly', ['ai_bot']);
        $source = KnowledgeSource::create(['business_id' => $b->id, 'name' => 'Policies', 'type' => 'manual', 'status' => 'pending', 'config' => ['content' => 'Catering needs 24 hours.']]);
        $indexer = Mockery::mock(KnowledgeIndexer::class);
        $indexer->shouldNotReceive('index');

        (new IndexKnowledgeSource($source->id))->handle($indexer);

        $this->assertSame('pending', $source->fresh()->status);
        $this->assertSame(1, KnowledgeSource::where('business_id', $b->id)->count());
    }

    public function test_indexing_runs_when_entitled(): void
    {
        $b = $this->restaurant('monthly', ['ai_bot', 'knowledge_faqs']);
        $source = KnowledgeSource::create(['business_id' => $b->id, 'name' => 'Policies', 'type' => 'manual', 'status' => 'pending', 'config' => ['content' => 'Catering needs 24 hours.']]);
        $indexer = Mockery::mock(KnowledgeIndexer::class);
        $indexer->shouldReceive('index')->once();

        (new IndexKnowledgeSource($source->id))->handle($indexer);
    }

    public function test_payg_and_legacy_keep_reading_and_indexing_whatever_a_plan_source_says(): void
    {
        foreach (['payg' => 'Business', 'legacy' => 'Starter'] as $cohort => $plan) {
            $b = $this->restaurant($cohort, [], $plan);
            \Tests\Support\FakePlanEntitlementSource::bind([]);
            $this->faq($b);
            $source = KnowledgeSource::create(['business_id' => $b->id, 'name' => 'P', 'type' => 'manual', 'status' => 'pending', 'config' => ['content' => 'x']]);
            $indexer = Mockery::mock(KnowledgeIndexer::class);
            $indexer->shouldReceive('index')->once();

            $this->assertNotEmpty(app(FaqSearchService::class)->search($b->id, 'family hall'), $cohort);
            $this->assertTrue(app(KnowledgeCapability::class)->appliesTo($b), $cohort);
            (new IndexKnowledgeSource($source->id))->handle($indexer);
        }
    }

    public function test_an_explicit_admin_switch_off_stops_reads_for_every_cohort(): void
    {
        $b = $this->restaurant('payg', [], 'Business', ['feature_overrides' => ['knowledge_faqs' => ['enabled' => false]]]);
        $this->faq($b);

        $this->assertSame([], app(FaqSearchService::class)->search($b->id, 'family hall'));
    }
}
