<?php

use App\Domain\Agent\Restaurant\CheckoutService;
use App\Domain\Agent\Restaurant\ConsentClassifier;
use App\Domain\Agent\Restaurant\DraftChangeRejected;
use App\Domain\Agent\Tools\Restaurant\Ordering\AddToOrderTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Models\Business;
use App\Models\Conversation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.pgsql.testing');
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql' || config('database.connections.pgsql.database') !== 'orderpilot_concurrency_test') {
    fwrite(STDERR, "Unsafe PostgreSQL concurrency worker configuration.\n");
    exit(2);
}

// Concurrency is under test here, not consent semantics.
app()->instance(ConsentClassifier::class, new class implements ConsentClassifier
{
    public function classify(string $summary, ?string $assistantQuestion, string $customerReply, ?AiProviderCallContext $metering): array
    {
        return ['decision' => self::AFFIRM, 'reason' => 'worker'];
    }
});

[$script, $encoded, $barrier, $expected] = array_pad($argv, 4, null);
$job = json_decode(base64_decode((string) $encoded), true, 512, JSON_THROW_ON_ERROR);

DB::table('agent_order_worker_barriers')->insert(['barrier' => $barrier, 'worker_id' => (string) Str::uuid(), 'created_at' => now()]);
$deadline = microtime(true) + 15;
while ((int) DB::table('agent_order_worker_barriers')->where('barrier', $barrier)->count() < (int) $expected) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for the agent order barrier.');
    }
    usleep(5000);
}

$context = new ToolContext(Business::findOrFail($job['business_id']), Conversation::findOrFail($job['conversation_id']), $job['inbound_message_id'] ?? null);

try {
    $output = match ($job['action']) {
        'confirm' => ['ok' => true, 'order' => app(CheckoutService::class)->confirm($context, $job['confirmation_id'])],
        'add' => ['ok' => true, 'result' => app(AddToOrderTool::class)->execute(['lines' => [['item_id' => $job['item_id'], 'quantity' => 1]]], $context)->forModel()],
    };
} catch (DraftChangeRejected $e) {
    $output = ['ok' => false, 'code' => $e->reasonCode];
} catch (Throwable $e) {
    $output = ['ok' => false, 'code' => 'EXCEPTION', 'error' => class_basename($e).': '.$e->getMessage()];
}

echo json_encode($output);
