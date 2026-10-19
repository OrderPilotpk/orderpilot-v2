<?php

use App\Services\GatewayEventProcessor;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.p0.docker.testing');
$app->make(Kernel::class)->bootstrap();

$event = json_decode(base64_decode((string) ($argv[1] ?? '')), true, 512, JSON_THROW_ON_ERROR);

try {
    echo json_encode(['ok' => true, 'result' => app(GatewayEventProcessor::class)->process($event)], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    echo json_encode(['ok' => false, 'error' => $exception->getMessage()], JSON_THROW_ON_ERROR);
    exit(1);
}
