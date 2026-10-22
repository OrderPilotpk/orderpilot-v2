<?php

namespace App\Domain\AI\Evaluation;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Isolates a live-model evaluation run from every real side effect.
 *
 * - All reads and writes go to a throwaway SQLite database under the eval work dir.
 * - Queued jobs (WhatsApp sends, indexing) are discarded by a null queue.
 * - Broadcasting, mail and cache use in-process drivers.
 * Only the LLM provider call leaves the process, by design.
 */
class EvaluationSandbox
{
    public const CONNECTION = 'ai_evaluation';

    private string $templatePath;

    private string $runPath;

    public function __construct(private readonly string $workDir) {}

    public static function assertSafeEnvironment(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('The AI evaluation harness must never run in a production environment.');
        }
    }

    public function boot(): void
    {
        self::assertSafeEnvironment();

        File::ensureDirectoryExists($this->workDir);
        $this->templatePath = $this->workDir.DIRECTORY_SEPARATOR.'template.sqlite';
        $this->runPath = $this->workDir.DIRECTORY_SEPARATOR.'run.sqlite';

        Config::set('queue.connections.ai_evaluation_null', ['driver' => 'null']);
        Config::set('queue.default', 'ai_evaluation_null');
        Config::set('broadcasting.default', 'null');
        Config::set('mail.default', 'array');
        Config::set('cache.default', 'array');
        Config::set('session.driver', 'array');

        File::put($this->templatePath, '');
        $this->useDatabase($this->templatePath);
        Artisan::call('migrate', ['--database' => self::CONNECTION, '--force' => true]);
    }

    /** Start every scenario from an identical, freshly migrated database. */
    public function freshDatabase(): void
    {
        DB::purge(self::CONNECTION);
        File::copy($this->templatePath, $this->runPath);
        $this->useDatabase($this->runPath);
    }

    private function useDatabase(string $path): void
    {
        Config::set('database.connections.'.self::CONNECTION, [
            'driver' => 'sqlite',
            'database' => $path,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        Config::set('database.default', self::CONNECTION);
        DB::purge(self::CONNECTION);
        DB::setDefaultConnection(self::CONNECTION);

        $this->assertIsolated($path);
    }

    private function assertIsolated(string $expectedPath): void
    {
        $connection = DB::connection();
        $actualPath = realpath((string) $connection->getConfig('database'));

        if ($connection->getDriverName() !== 'sqlite' || $actualPath === false || $actualPath !== realpath($expectedPath)) {
            throw new RuntimeException('AI evaluation database isolation could not be verified; aborting before any write.');
        }
    }
}
