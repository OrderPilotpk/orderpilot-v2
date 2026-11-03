<?php

namespace Tests\Unit\Infra;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * The production frontend deploy must run the frontend tests before anything is built or uploaded,
 * and two deploys must never write to the bucket at the same time.
 */
class FrontendDeployGateTest extends TestCase
{
    private function workflow(): array
    {
        return Yaml::parseFile(base_path('../.github/workflows/deploy-frontend-aws.yml'));
    }

    /** @return list<string> step names of the deploy job, in order */
    private function stepNames(array $workflow): array
    {
        return array_map(fn ($s) => (string) ($s['name'] ?? $s['uses'] ?? ''), $workflow['jobs']['deploy']['steps']);
    }

    public function test_tests_run_before_the_build_and_before_anything_is_uploaded(): void
    {
        $workflow = $this->workflow();
        $names = $this->stepNames($workflow);

        $test = array_search('Run frontend tests', $names, true);
        $this->assertNotFalse($test, 'The production deploy must run the frontend tests.');
        $this->assertLessThan(array_search('Build frontend', $names, true), $test);
        $this->assertLessThan(array_search('Upload versioned/static files to S3', $names, true), $test);

        $step = $workflow['jobs']['deploy']['steps'][$test];
        $this->assertSame('npm test', $step['run']);
        $this->assertSame('frontend', $step['working-directory']);
    }

    public function test_production_deploys_never_run_at_the_same_time(): void
    {
        $concurrency = $this->workflow()['concurrency'] ?? null;

        $this->assertSame('orderpilot-frontend-prod', $concurrency['group'] ?? null);
        $this->assertFalse($concurrency['cancel-in-progress'] ?? null, 'A running deploy is finished, not cancelled halfway through the bucket sync.');
    }

    public function test_the_deploy_is_manual_and_the_aws_steps_are_unchanged(): void
    {
        $workflow = $this->workflow();
        $on = $workflow['on'] ?? $workflow[true] ?? [];

        // Production frontend deploys are started by hand, after the production backend release (never by a push).
        $this->assertArrayHasKey('workflow_dispatch', $on);
        $this->assertArrayNotHasKey('push', $on);
        $names = $this->stepNames($workflow);
        foreach (['Configure AWS credentials using GitHub OIDC', 'Upload versioned/static files to S3', 'Upload index.html without cache', 'Invalidate CloudFront'] as $step) {
            $this->assertContains($step, $names);
        }
    }
}
