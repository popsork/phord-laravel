<?php

namespace Phord\Laravel;

use Phord\Cache;
use Phord\Channel;
use Phord\Process\BeamSupervisor;

/**
 * Process-level accessor behind the `Phord` facade. Caches the Channel (and the
 * Cache client over it) as statics for the process lifetime — which is exactly
 * the desired lifecycle: persistent across requests within an Octane worker,
 * per-request under FPM (where the process *is* the request).
 *
 * Coordinates come from Phord\Env (Elixir-injected), so `new Channel()` needs no
 * arguments.
 */
class PhordManager
{
    private static ?Channel $channel = null;

    private static ?Cache $cache = null;

    private static ?BeamSupervisor $processes = null;

    public function channel(): Channel
    {
        return self::$channel ??= new Channel();
    }

    public function cache(): Cache
    {
        return self::$cache ??= new Cache($this->channel());
    }

    /** Client for BEAM-supervised long-running PhordProcess instances. */
    public function processes(): BeamSupervisor
    {
        return self::$processes ??= new BeamSupervisor($this->channel());
    }

    /** Tear down the channel (tests / explicit shutdown). */
    public function reset(): void
    {
        if (self::$channel) {
            self::$channel->close();
        }
        self::$channel = null;
        self::$cache = null;
        self::$processes = null;
    }
}
