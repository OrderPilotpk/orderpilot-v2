<?php

namespace Tests\Feature;

use App\Domain\Agent\BotAlertService;
use App\Mail\BotAlertMail;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** MON-003: jobs that failed for good raise the bot alert, with the existing cooldown. */
class FailedJobsAlertTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['alerts.enabled' => true, 'alerts.emails' => 'owner@example.com']);
    }

    private function failJobs(int $n, int $minutesAgo = 5): void
    {
        for ($i = 0; $i < $n; $i++) {
            DB::table('failed_jobs')->insert([
                'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
                'payload' => '{}', 'exception' => 'boom', 'failed_at' => now()->subMinutes($minutesAgo),
            ]);
        }
    }

    public function test_few_failed_jobs_do_not_alert(): void
    {
        $this->failJobs(BotAlertService::FAILED_JOBS_THRESHOLD - 1);
        $this->assertArrayNotHasKey('queue_failed_jobs', app(BotAlertService::class)->problems());
    }

    public function test_old_failed_jobs_do_not_alert(): void
    {
        $this->failJobs(10, 300);
        $this->assertArrayNotHasKey('queue_failed_jobs', app(BotAlertService::class)->problems());
    }

    public function test_failed_jobs_alert_once_per_cooldown(): void
    {
        Mail::fake();
        $this->failJobs(BotAlertService::FAILED_JOBS_THRESHOLD);

        $this->assertContains('queue_failed_jobs', app(BotAlertService::class)->notify());
        $this->assertNotContains('queue_failed_jobs', app(BotAlertService::class)->notify());
        Mail::assertSent(BotAlertMail::class, 1);
    }

    public function test_failed_jobs_are_pruned_after_a_week_by_the_scheduler(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'queue:prune-failed'));

        $this->assertNotNull($event);
        $this->assertStringContainsString('--hours=168', $event->command);
        $this->assertTrue($event->onOneServer);
    }
}
