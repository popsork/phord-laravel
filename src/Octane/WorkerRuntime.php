<?php

namespace Phord\Laravel\Octane;

use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Contracts\OperationTerminated;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Listeners\FlushAuthenticationState;
use Laravel\Octane\Listeners\FlushTemporaryContainerInstances;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Worker;
use Phord\Worker\Connection;
use Throwable;

/**
 * Phord worker-mode entry point for a Laravel app running under Laravel Octane.
 *
 * Boots Laravel ONCE, then loops reading requests from the Unix socket
 * (connected back to Elixir's Phord.Backend.Worker) and writing responses. The
 * wire is handled by the framework-agnostic Phord\Worker\Connection; this class
 * is the Laravel bootstrapping around it.
 *
 * ## Worker mode IS Laravel Octane (and why that matters for tenant isolation)
 *
 * Per-request state isolation — flushing auth, the request instance, scoped
 * container instances, session/locale/cookies between requests so user A's data
 * cannot leak to user B on the same warm worker — is provided ENTIRELY by
 * Octane's per-request flush (its RequestReceived / OperationTerminated
 * listeners). Phord does not reimplement it. The practical upshot is a feature:
 * **an app that is safe under Octane is safe under Phord worker mode**, and
 * Octane's "make your app Octane-ready" guidance (scoped bindings, no
 * request-capturing singletons, beware static state) applies verbatim. Phord
 * inherits Octane's footgun surface — no more, no less.
 *
 * Octane wires those flush listeners from `config('octane.listeners')`. With NO
 * published `config/octane.php` this is SAFE: OctaneServiceProvider::register
 * mergeConfigFroms the package's default listener list. The one dangerous case
 * is a PUBLISHED-but-trimmed `config/octane.php` whose `listeners` drop the flush
 * listeners — that silently disables isolation. `assertFlushListenersWired()`
 * below turns that silent-leak case into a loud fail-closed boot error: do NOT
 * trim `octane.listeners`; remove `config/octane.php` to fall back to safe
 * defaults.
 */
class WorkerRuntime
{
    public static function run(string $basePath, string $socketPath): void
    {
        try {
            $connection = Connection::connect($socketPath);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Phord worker failed to connect to ' . $socketPath . ': ' . $e->getMessage() . "\n");
            exit(1);
        }

        $client = new PhordClient($connection);
        $worker = new Worker(new ApplicationFactory($basePath), $client);

        // Boot Laravel once. WorkerStarting bootstrappers run here, not per request.
        // On failure (bad .env, DB down, ...) report it to Elixir and exit so the
        // supervisor can back off rather than tight-loop silently.
        try {
            $worker->boot();
        } catch (Throwable $e) {
            fwrite(STDERR, 'Phord worker boot failed: ' . $e->getMessage() . "\n");
            $connection->sendBootError($e->getMessage());
            exit(1);
        }

        // Multi-tenant safety: REFUSE TO SERVE if Octane's per-request flush
        // listeners aren't wired (a trimmed published config/octane.php). Verify
        // at boot rather than leak tenant data silently at runtime. Reuses the
        // same boot-error path as a failed boot — fail-closed, like class-not-found.
        if (($missing = self::missingCriticalFlushListeners(
            $worker->application()->make('config')->get('octane.listeners', [])
        )) !== []) {
            $msg = 'Phord worker mode refusing to serve: Octane per-request flush listeners missing ('
                . implode(', ', $missing) . '). This disables tenant isolation. '
                . 'Do not trim octane.listeners; remove config/octane.php to use safe defaults.';
            fwrite(STDERR, $msg . "\n");
            $connection->sendBootError($msg);
            exit(1);
        }

        // Handshake: tell Elixir the worker booted and is ready to serve.
        $connection->sendReady();
        fwrite(STDERR, "Phord Laravel worker booted\n");

        while (($data = $connection->readRequest()) !== null) {
            // marshalRequest builds the Illuminate request; Worker::handle dispatches
            // it and invokes PhordClient::respond (or ::error) to write the response.
            [$request, $context] = $client->marshalRequest(new RequestContext($data));

            try {
                $worker->handle($request, $context);
            } finally {
                // Remove any temp files created for uploaded files (no SAPI to do it).
                MultipartParser::cleanup();
            }
        }
    }

    /**
     * Which cross-tenant-critical Octane flush listeners are NOT wired for their
     * events, given the resolved `octane.listeners` config. Empty = safe.
     *
     * Pure + static so it's unit-testable without booting Laravel. The two
     * checked listeners are the isolation-critical ones (verified against
     * laravel/octane v2):
     *   - FlushAuthenticationState         on RequestReceived      → no auth carryover
     *   - FlushTemporaryContainerInstances on OperationTerminated  → no scoped() carryover
     *     (OperationTerminated is an interface RequestTerminated implements, so the
     *      listener fires per request.)
     *
     * Referenced via ::class on Octane's real classes, so a future Octane rename
     * surfaces here (the guard fires, fail-closed) rather than passing silently.
     *
     * @param  array<class-string, list<class-string>>  $listeners  config('octane.listeners')
     * @return list<string>  descriptions of missing listeners (for the boot error)
     */
    public static function missingCriticalFlushListeners(array $listeners): array
    {
        $required = [
            FlushAuthenticationState::class => RequestReceived::class,
            FlushTemporaryContainerInstances::class => OperationTerminated::class,
        ];

        $missing = [];

        foreach ($required as $listener => $event) {
            if (! in_array($listener, $listeners[$event] ?? [], true)) {
                $missing[] = $listener . ' (' . $event . ')';
            }
        }

        return $missing;
    }
}
