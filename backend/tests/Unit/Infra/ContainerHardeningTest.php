<?php

namespace Tests\Unit\Infra;

use Tests\TestCase;

/**
 * Static guards for the container build: no secrets or local state in the image, and a deploy gives
 * the queue worker time to finish the bot turn it is running.
 */
class ContainerHardeningTest extends TestCase
{
    private function dockerignoreLines(): array
    {
        $path = base_path('.dockerignore');
        $this->assertFileExists($path, 'The image is built from backend/, so backend/.dockerignore is required.');

        return array_values(array_filter(array_map('trim', file($path)), fn ($l) => $l !== '' && ! str_starts_with($l, '#')));
    }

    public function test_dockerignore_keeps_secrets_and_local_state_out_of_the_image(): void
    {
        $lines = $this->dockerignoreLines();

        foreach (['.env', '.env.*', '.git', 'vendor', 'node_modules', 'storage/logs/*', 'bootstrap/cache/*.php', 'tests'] as $required) {
            $this->assertContains($required, $lines, "{$required} must not be copied into the image");
        }
    }

    public function test_dockerignore_does_not_drop_what_the_image_needs(): void
    {
        $lines = $this->dockerignoreLines();

        foreach (['app', 'bootstrap', 'config', 'database', 'public', 'resources', 'routes', 'docker', 'artisan', 'composer.json', 'composer.lock', 'Dockerfile.aws'] as $needed) {
            $this->assertNotContains($needed, $lines, "{$needed} is needed to build and run the image");
        }
    }

    public function test_worker_gets_the_longest_stop_time_fargate_allows(): void
    {
        $definition = json_decode(file_get_contents(base_path('../infra/aws/ecs/backend-worker-task-definition.json')), true, 512, JSON_THROW_ON_ERROR);
        $worker = collect($definition['containerDefinitions'])->firstWhere('name', 'orderpilot-worker');

        $this->assertSame(120, $worker['stopTimeout'], 'Fargate allows at most 120 s; a bot turn takes up to ~150 s.');
    }
}
