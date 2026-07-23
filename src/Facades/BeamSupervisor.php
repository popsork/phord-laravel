<?php

namespace Phord\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * Ergonomic entry point for BEAM-supervised PHP processes:
 *
 *     BeamSupervisor::start(RabbitMQListenerProcess::class, [$id], 'rabbitmq-4711');
 *     BeamSupervisor::status('rabbitmq-4711');
 *     BeamSupervisor::stop('rabbitmq-4711');
 *     BeamSupervisor::list();
 *     BeamSupervisor::get('rabbitmq-4711')->call('queueDepth');   // talk to it
 *
 * Resolves the `phord.processes` binding (a Phord\Process\BeamSupervisor over the
 * back-channel). PHP addresses everything by NAME and never sees a BEAM pid.
 *
 * @method static bool                            start(string $class, array $args, string $name)
 * @method static bool                            startPool(string $class, array $args, string $name, int $size)
 * @method static bool                            stop(string $name)
 * @method static array                           status(string $name)
 * @method static array                           list()
 * @method static \Phord\Process\ProcessHandle    get(string $name)
 *
 * @see \Phord\Process\BeamSupervisor
 */
class BeamSupervisor extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'phord.processes';
    }
}
