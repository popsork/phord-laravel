<?php

namespace Phord\Laravel\Process;

use Illuminate\Contracts\Console\Kernel;
use Phord\Process\Connection;
use Phord\Process\PhordProcess;
use RuntimeException;
use Throwable;

/**
 * Laravel boot entry for a supervised PhordProcess. Boots the Laravel kernel ONCE
 * (so the process gets config/DI), then resolves the class OUT OF THE CONTAINER —
 * the process can typehint dependencies in its constructor and Laravel injects
 * them, exactly like a queued job. The framework-agnostic counterpart is
 * Phord\Process\Runtime (raw `new $class`).
 *
 * The app ships a tiny entry (mirrors phord-worker.php / phord-queue-worker.php):
 *
 *     <?php // phord-process.php
 *     require __DIR__ . '/vendor/autoload.php';
 *     \Phord\Laravel\Process\Runtime::run(__DIR__, $argv[1] ?? '/tmp/phord-process.sock');
 */
class Runtime
{
    public static function run(string $basePath, string $socketPath): void
    {
        try {
            $connection = Connection::connect($socketPath);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Phord process failed to connect to ' . $socketPath . ': ' . $e->getMessage() . "\n");
            exit(1);
        }

        $boot = $connection->readBoot();
        if ($boot === null) {
            fwrite(STDERR, "Phord process: Runner closed before boot\n");
            exit(1);
        }

        try {
            $app = require $basePath . '/bootstrap/app.php';
            $app->make(Kernel::class)->bootstrap();

            $process = self::resolve($app, $boot['class']);
            $process->installSignalHandler();
        } catch (Throwable $e) {
            fwrite(STDERR, 'Phord process boot failed: ' . $e->getMessage() . "\n");
            $connection->sendBootError($e->getMessage());
            exit(1);
        }

        $connection->sendReady();
        fwrite(STDERR, "Phord process booted: {$boot['class']}\n");

        $process->handle(...$boot['args']);
    }

    /** Resolve a PhordProcess subclass from the container (DI applied). */
    protected static function resolve($app, string $class): PhordProcess
    {
        if (! class_exists($class)) {
            throw new RuntimeException("Phord process: class {$class} not found");
        }

        $process = $app->make($class);
        if (! $process instanceof PhordProcess) {
            throw new RuntimeException("Phord process: {$class} must extend " . PhordProcess::class);
        }

        return $process;
    }
}
