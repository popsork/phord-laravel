<?php

namespace Phord\Laravel\Queue;

use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Queue\Jobs\Job;
use Throwable;

/**
 * Wraps an opaque payload handed back by Elixir so Laravel's own execution path
 * runs it: `fire()` resolves CallQueuedHandler, unserializes the command and
 * runs `handle()` with middleware. delete()/release()/fail() are recorded on the
 * base Job; Elixir performs the actual ack/nack based on the outcome.
 *
 * Elixir is the worker here, so WorkerRuntime inspects this job after fire() to
 * decide the outcome. The base Job::release($delay) DISCARDS the delay and
 * Job::fail($e) doesn't expose the message, so we capture both for the result
 * Elixir needs (docs/design-records/queue-retry-semantics.md §6).
 */
class PhordJob extends Job implements JobContract
{
    private int $releaseDelay = 0;
    private ?string $failError = null;
    private ?string $failErrorClass = null;

    public function __construct(
        Container $container,
        string $connectionName,
        string $queue,
        private string $jobId,
        private string $rawBody,
        private int $attempts = 1,
    ) {
        $this->container = $container;
        $this->connectionName = $connectionName;
        $this->queue = $queue;
    }

    public function getJobId()
    {
        return $this->jobId;
    }

    public function getRawBody()
    {
        return $this->rawBody;
    }

    public function attempts()
    {
        // Real reserve count from the durable adapter (1-based), so Laravel's own
        // $tries / release() / retryUntil logic sees the true attempt number.
        return $this->attempts;
    }

    /**
     * Capture the requested retry delay; a manual release($delay) overrides the
     * job's $backoff (Elixir applies the delay verbatim).
     */
    public function release($delay = 0)
    {
        $this->releaseDelay = (int) $delay;

        parent::release($delay);
    }

    public function releaseDelay(): int
    {
        return $this->releaseDelay;
    }

    /**
     * Capture the failure message for `last_error`. parent::fail() also runs the
     * job's failed() callback in-process (Job::fail → failed()), so the
     * manual-fail path fires failed() naturally.
     */
    public function fail($e = null)
    {
        $this->failError = $e instanceof Throwable ? $e->getMessage() : (is_string($e) ? $e : null);
        $this->failErrorClass = $e instanceof Throwable ? $e::class : null;

        parent::fail($e);
    }

    public function failError(): ?string
    {
        return $this->failError;
    }

    /**
     * Class name of a manual fail($e) exception, for the indexed exception_class
     * column (root-cause grouping — docs/design-records/job-filters.md). Null when fail() was
     * given a string/no exception.
     */
    public function failErrorClass(): ?string
    {
        return $this->failErrorClass;
    }
}
