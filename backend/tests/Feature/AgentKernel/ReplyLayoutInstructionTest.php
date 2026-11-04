<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\Capabilities\CapabilityRegistry;
use App\Domain\Agent\ContextBuilder;
use App\Domain\AI\Evaluation\FixtureRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReplyLayoutInstructionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_assistant_is_told_to_lay_replies_out_for_a_phone(): void
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();

        $system = app(ContextBuilder::class)->systemInstruction($fixture->business, app(CapabilityRegistry::class)->resolve($fixture->business));

        $this->assertStringContainsString('never one dense paragraph', $system);
        $this->assertStringContainsString('one per line, each starting with "• "', $system);
        $this->assertStringContainsString('A one-line answer stays one line.', $system);
    }
}
