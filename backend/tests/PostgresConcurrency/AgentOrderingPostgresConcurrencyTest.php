<?php

namespace Tests\PostgresConcurrency;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Restaurant\CheckoutService;
use App\Domain\Agent\Tools\Restaurant\Ordering\AddToOrderTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\SetOrderDetailsTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\Fixtures\RestaurantDefaultFixture;
use App\Models\AgentConfirmationRequest;
use App\Models\AgentTransaction;
use App\Models\Cart;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\ConversationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Real multi-process races against PostgreSQL row locks and unique constraints.
 * Run with: php vendor/bin/phpunit -c phpunit.pgsql.xml --filter AgentOrderingPostgresConcurrencyTest
 */
class AgentOrderingPostgresConcurrencyTest extends TestCase
{
    private const WORKERS = 4;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');

        // This suite drives services directly; simulated customer messages must not run any bot pipeline.
        Queue::fake();

        if (! Schema::hasTable('agent_order_worker_barriers')) {
            Schema::create('agent_order_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    private function restaurant(): FixtureContext
    {
        $fixture = app(RestaurantDefaultFixture::class)->build();
        AgentKernelRouting::pin($fixture->conversation);

        return $fixture;
    }

    private function inbound(FixtureContext $fixture, string $text): Message
    {
        return app(ConversationService::class)->simulateCustomerMessage($fixture->conversation->fresh(), $text);
    }

    /** Prepares a delivered summary for the fixture conversation; returns the confirmation id. */
    private function issuedSummary(FixtureContext $fixture): string
    {
        $context = new ToolContext($fixture->business, $fixture->conversation, (string) $this->inbound($fixture, '2 zinger, pickup, cash')->id);
        $zinger = (string) MenuItem::where('business_id', $fixture->business->id)->where('name', 'Zinger Burger')->value('id');
        app(AddToOrderTool::class)->execute(['lines' => [['item_id' => $zinger, 'quantity' => 2]]], $context);
        app(SetOrderDetailsTool::class)->execute(['fulfillment_type' => 'pickup', 'payment_method' => 'cod'], $context);

        $checkout = app(CheckoutService::class);
        $request = $checkout->request($context);
        $summary = Message::create([
            'business_id' => $fixture->business->id, 'conversation_id' => $fixture->conversation->id,
            'client_message_id' => (string) Str::uuid(), 'direction' => 'outbound', 'sender_type' => 'ai',
            'content' => $request->summary_text, 'status' => 'sent',
        ]);
        $this->assertTrue($checkout->issue((string) $request->id, $summary));
        sleep(1); // replies must arrive after the summary at second resolution

        return (string) $request->id;
    }

    /** @param array<int, array<string, mixed>> $jobs @return array<int, array<string, mixed>> */
    private function race(array $jobs): array
    {
        $barrier = (string) Str::uuid();
        $processes = [];
        $pipes = [];
        foreach ($jobs as $index => $job) {
            $processes[$index] = proc_open(
                [PHP_BINARY, __DIR__.'/agent_order_worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR)), $barrier, (string) count($jobs)],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                $pipes[$index],
                base_path()
            );
        }

        $results = [];
        foreach ($processes as $index => $process) {
            $stdout = stream_get_contents($pipes[$index][1]);
            $stderr = stream_get_contents($pipes[$index][2]);
            proc_close($process);
            $decoded = json_decode((string) $stdout, true);
            $this->assertIsArray($decoded, "Worker {$index} produced no result. stderr: {$stderr} stdout: {$stdout}");
            $results[] = $decoded;
        }

        return $results;
    }

    public function test_parallel_replays_of_one_confirmation_message_create_exactly_one_order(): void
    {
        $fixture = $this->restaurant();
        $confirmationId = $this->issuedSummary($fixture);
        $yes = $this->inbound($fixture, 'yes');

        $job = ['action' => 'confirm', 'business_id' => $fixture->business->id, 'conversation_id' => $fixture->conversation->id, 'inbound_message_id' => (string) $yes->id, 'confirmation_id' => $confirmationId];
        $results = $this->race(array_fill(0, self::WORKERS, $job));

        $this->assertCount(1, array_filter($results, fn ($r) => $r['ok']), json_encode($results));
        foreach (array_filter($results, fn ($r) => ! $r['ok']) as $rejected) {
            $this->assertSame('CONFIRMATION_NOT_ACTIVE', $rejected['code'], json_encode($rejected));
        }
        $this->assertSame(1, RestaurantOrder::where('conversation_id', $fixture->conversation->id)->count());
        $this->assertSame(AgentConfirmationRequest::STATUS_ACCEPTED, AgentConfirmationRequest::findOrFail($confirmationId)->status);
    }

    public function test_parallel_confirmations_from_different_messages_create_exactly_one_order(): void
    {
        $fixture = $this->restaurant();
        $confirmationId = $this->issuedSummary($fixture);

        $jobs = [];
        foreach (range(1, self::WORKERS) as $n) {
            $jobs[] = ['action' => 'confirm', 'business_id' => $fixture->business->id, 'conversation_id' => $fixture->conversation->id, 'inbound_message_id' => (string) $this->inbound($fixture, "yes {$n}")->id, 'confirmation_id' => $confirmationId];
        }
        $results = $this->race($jobs);

        $this->assertCount(1, array_filter($results, fn ($r) => $r['ok']), json_encode($results));
        $order = RestaurantOrder::where('conversation_id', $fixture->conversation->id)->sole();
        $this->assertSame('agent-confirm:'.$confirmationId, $order->idempotency_key);
        $this->assertSame(1100.0, (float) $order->total);
    }

    public function test_parallel_first_mutations_share_one_transaction_and_lose_no_lines(): void
    {
        $fixture = $this->restaurant();
        $coke = (string) MenuItem::where('business_id', $fixture->business->id)->where('name', 'Coke')->value('id');

        $jobs = [];
        foreach (range(1, self::WORKERS) as $n) {
            $jobs[] = ['action' => 'add', 'business_id' => $fixture->business->id, 'conversation_id' => $fixture->conversation->id, 'inbound_message_id' => (string) $this->inbound($fixture, "a coke {$n}")->id, 'item_id' => $coke];
        }
        $results = $this->race($jobs);

        $this->assertCount(self::WORKERS, array_filter($results, fn ($r) => $r['ok'] && $r['result']['status'] === 'ok'), json_encode($results));
        $transactions = AgentTransaction::where('conversation_id', $fixture->conversation->id)->get();
        $this->assertCount(1, $transactions, 'Exactly one live transaction despite concurrent creation.');
        $this->assertSame(1 + self::WORKERS, $transactions->first()->version, 'Every change was serialised and versioned.');

        $cart = Cart::where('conversation_id', $fixture->conversation->id)->where('status', 'active')->sole();
        $this->assertSame(self::WORKERS, (int) $cart->items()->sum('quantity'), 'No lost updates.');
    }

    public function test_a_mutation_racing_a_confirmation_never_commits_a_changed_order(): void
    {
        $fixture = $this->restaurant();
        $confirmationId = $this->issuedSummary($fixture);
        $coke = (string) MenuItem::where('business_id', $fixture->business->id)->where('name', 'Coke')->value('id');

        $results = $this->race([
            ['action' => 'confirm', 'business_id' => $fixture->business->id, 'conversation_id' => $fixture->conversation->id, 'inbound_message_id' => (string) $this->inbound($fixture, 'yes')->id, 'confirmation_id' => $confirmationId],
            ['action' => 'add', 'business_id' => $fixture->business->id, 'conversation_id' => $fixture->conversation->id, 'inbound_message_id' => (string) $this->inbound($fixture, 'and a coke')->id, 'item_id' => $coke],
        ]);

        $order = RestaurantOrder::where('conversation_id', $fixture->conversation->id)->first();
        if ($order !== null) {
            // Confirmation won: the order is exactly the summarised 2 zingers; the coke went to a new draft.
            $this->assertSame(1100.0, (float) $order->total, json_encode($results));
            $this->assertSame(1, $order->items()->count());
        } else {
            // Mutation won: the summary was superseded and nothing was committed.
            $this->assertSame(AgentConfirmationRequest::STATUS_SUPERSEDED, AgentConfirmationRequest::findOrFail($confirmationId)->status, json_encode($results));
        }
        $this->assertLessThanOrEqual(1, RestaurantOrder::where('conversation_id', $fixture->conversation->id)->count());
    }
}
