<?php

namespace Phord\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * Ergonomic entry point: `Phord::cache()->get(...)`, `Phord::channel()`.
 *
 * Resolves the `phord` binding (a PhordManager). The service provider also
 * registers a global `Phord` class alias so the bare `\Phord::cache()` works in
 * app code without a `use`.
 *
 * @method static \Phord\Channel channel()
 * @method static \Phord\Cache cache()
 *
 * @see \Phord\Laravel\PhordManager
 */
class Phord extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'phord';
    }
}
