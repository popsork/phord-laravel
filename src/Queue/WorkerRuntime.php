<?php

namespace Phord\Laravel\Queue;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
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
 *
 * It DOES dispatch Laravel's queue lifecycle events around each job
 * (JobProcessing / JobProcessed / JobExceptionOccurred / JobAttempted), because
 * replacing Illuminate\Queue\Worker also replaces the only thing that emits
 * them — and a wide slice of the ecosystem (Horizon, Telescope, metrics and
 * OTel exporters that flush per job) is wired to those events, not to the queue
 * driver. See docs/design-records/queue-retry-semantics.md §10.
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
        $phordJob = new PhordJob($app, 'phord', $job['queue'], $job['job_id'], $job['payload'], $job['attempts'] ?? 1);
        $exceptionOccurred = false;

        try {
            self::dispatch($app, new JobProcessing('phord', $phordJob));

            $phordJob->fire();

            // Fires for every non-throwing outcome, including manual fail() and
            // release() — matching Worker::process, where neither throws and so
            // both still reach raiseAfterJobEvent().
            self::dispatch($app, new JobProcessed('phord', $phordJob));

            if ($phordJob->hasFailed()) {
                return ['failed', $phordJob->failError(), null, $phordJob->failErrorClass()];
            }

            if ($phordJob->isReleased()) {
                return ['released', null, $phordJob->releaseDelay(), null];
            }

            return ['success', null, null, null];
        } catch (Throwable $e) {
            $exceptionOccurred = true;

            self::dispatch($app, new JobExceptionOccurred('phord', $phordJob, $e));

            return ['exception', $e->getMessage(), null, $e::class];
        } finally {
            self::dispatch($app, new JobAttempted('phord', $phordJob, $exceptionOccurred));
        }
    }

    /**
     * Dispatch one queue lifecycle event, swallowing anything a listener throws.
     *
     * DELIBERATE DIVERGENCE from Illuminate\Queue\Worker, which lets a listener's
     * exception escape into its own catch and be handled as if the *job* had
     * failed. Here Elixir acks or retries purely on the outcome this method's
     * caller returns, so a throwing listener would not merely be logged — it
     * would turn a completed job into `exception` and have it run a second time.
     * Losing a listener's side effect is the cheaper failure; duplicate execution
     * of an already-committed job is not.
     *
     * JobFailed is absent on purpose: Illuminate\Queue\Jobs\Job::fail() dispatches
     * it itself (in a finally), so the manual-fail path already fires it and
     * doing so here would double it.
     */
    private static function dispatch($app, object $event): void
    {
        try {
            $app->make(Dispatcher::class)->dispatch($event);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Phord queue worker: a listener for ' . $event::class . ' threw: ' . $e->getMessage() . "\n");
        }
    }
}
