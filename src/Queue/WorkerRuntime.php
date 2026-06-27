<?php

namespace Phord\Laravel\Queue;

use Illuminate\Contracts\Console\Kernel;
use Phord\Queue\WorkerConnection;
use Throwable;

/**
 * Phord queue-worker entry point. Boots Laravel ONCE, then loops executing jobs
 * Elixir hands it (Elixir owns the loop — see Phord.Queue.Worker). Laravel never
 * runs `queue:work`; this just executes what it's given via Laravel's own job
 * execution path (PhordJob::fire → CallQueuedHandler).
 *
 * State isolation between jobs (Octane-style flush) is OUT of scope for this
 * spike: boot once, run jobs sequentially.
 */
class WorkerRuntime
{
    public static function run(string $basePath, string $socketPath): void
    {
        try {
            $connection = WorkerConnection::connect($socketPath);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Phord queue worker failed to connect to ' . $socketPath . ': ' . $e->getMessage() . "\n");
            exit(1);
        }

        try {
            $app = require $basePath . '/bootstrap/app.php';
            $app->make(Kernel::class)->bootstrap();
        } catch (Throwable $e) {
            fwrite(STDERR, 'Phord queue worker boot failed: ' . $e->getMessage() . "\n");
            $connection->sendBootError($e->getMessage());
            exit(1);
        }

        $connection->sendReady();
        fwrite(STDERR, "Phord queue worker booted\n");

        while (($job = $connection->readJob()) !== null) {
            [$outcome, $error, $releaseDelay, $errorClass] = self::execute($app, $job);
            // Drain is honored by Elixir; the signal exists in the protocol but
            // nothing triggers draining from the PHP side yet → always "ready".
            $connection->writeResult($job['job_id'], $outcome, $error, $releaseDelay, 'ready', $errorClass);
        }
    }

    /**
     * Run one job via Laravel's execution path. Returns [outcome, error,
     * releaseDelay, errorClass]. `errorClass` is the exception's class name on
     * the exception/manual-fail paths (for the indexed exception_class column —
     * docs/design-records/job-filters.md), null otherwise.
     *
     * CallQueuedHandler does NOT catch the job's exception, so the four outcomes
     * are distinguishable after fire():
     *   - throw            → "exception" (Elixir: count exception, apply $backoff)
     *   - manual fail()    → "failed"    (terminal; failed() already ran in-process)
     *   - manual release() → "released"  (Elixir: use the release delay)
     *   - otherwise        → "success"   (deleted/acked)
     *
     * @return array{0: string, 1: string|null, 2: int|null, 3: string|null}
     */
    private static function execute($app, array $job): array
    {
        try {
            $phordJob = new PhordJob($app, 'phord', $job['queue'], $job['job_id'], $job['payload'], $job['attempts'] ?? 1);
            $phordJob->fire();

            if ($phordJob->hasFailed()) {
                return ['failed', $phordJob->failError(), null, $phordJob->failErrorClass()];
            }

            if ($phordJob->isReleased()) {
                return ['released', null, $phordJob->releaseDelay(), null];
            }

            return ['success', null, null, null];
        } catch (Throwable $e) {
            return ['exception', $e->getMessage(), null, $e::class];
        }
    }
}
