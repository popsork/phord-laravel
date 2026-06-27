<?php

namespace Phord\Laravel\Cache;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use Phord\Cache;

/**
 * Laravel cache `Store` backed by Phord's BEAM-side ETS cache (over the
 * back-channel). Registered as the `phord` driver, so `Cache::store('phord')`
 * (or making it the default store) routes `Cache::get()/put()/...` through Phord.
 *
 * Also a `LockProvider`: `Cache::store('phord')->lock(...)` (and `Cache::lock()`
 * when phord is the default store) returns a {@see PhordLock} — a genuinely
 * atomic, NODE-LOCAL lock (correct on replicas:1; see the Phord.Lock moduledoc).
 *
 * The raw client (`Phord\Cache`) lives in phord/core; this is the thin Laravel
 * adaptation (the Store + LockProvider contracts + key/lock-name prefixing).
 *
 * Values are PHP-`serialize()`d on write and `unserialize()`d on read, exactly
 * like Laravel's own RedisStore/FileStore. This is required for correctness: the
 * back-channel transports values as JSON (`json_decode(..., true)`), so without
 * serialization any stored object would come back as a plain array — breaking
 * typed callers (e.g. `Cache::remember()` closures that return an entity).
 * Numeric values are stored raw (not serialized) so the BEAM-side atomic
 * increment/decrement keep working — again mirroring RedisStore.
 */
class PhordStore implements LockProvider, Store
{
    public function __construct(private Cache $cache, private string $prefix = '') {}

    public function get($key)
    {
        $value = $this->cache->get($this->prefix . $key);

        return $value !== null ? $this->unserialize($value) : null;
    }

    public function many(array $keys)
    {
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->get($key);
        }

        return $result;
    }

    public function put($key, $value, $seconds)
    {
        $this->cache->put($this->prefix . $key, $this->serialize($value), $seconds > 0 ? (int) $seconds : null);

        return true;
    }

    public function putMany(array $values, $seconds)
    {
        foreach ($values as $key => $value) {
            $this->put($key, $value, $seconds);
        }

        return true;
    }

    public function increment($key, $value = 1)
    {
        return $this->cache->increment($this->prefix . $key, (int) $value);
    }

    public function decrement($key, $value = 1)
    {
        return $this->cache->decrement($this->prefix . $key, (int) $value);
    }

    public function forever($key, $value)
    {
        $this->cache->forever($this->prefix . $key, $this->serialize($value));

        return true;
    }

    public function touch($key, $seconds)
    {
        return $this->cache->touch($this->prefix . $key, $seconds > 0 ? (int) $seconds : null);
    }

    public function forget($key)
    {
        $this->cache->forget($this->prefix . $key);

        return true;
    }

    public function flush()
    {
        $this->cache->flush();

        return true;
    }

    public function getPrefix()
    {
        return $this->prefix;
    }

    /**
     * Serialize a value for storage. Numerics are stored raw so the BEAM-side
     * atomic increment/decrement can operate on them; everything else is
     * PHP-serialized so objects/arrays round-trip with their type intact.
     */
    protected function serialize($value)
    {
        return is_numeric($value) && ! in_array($value, [INF, -INF], true) && ! is_nan($value)
            ? $value
            : serialize($value);
    }

    /**
     * Inverse of {@see serialize()}: raw numerics pass through, everything else
     * is unserialized back into the original value.
     */
    protected function unserialize($value)
    {
        return is_numeric($value) ? $value : unserialize($value);
    }

    /**
     * Get a lock instance. The lock name is prefixed like cache keys, so locks
     * are namespaced consistently with the store.
     *
     * @param  string  $name
     * @param  int  $seconds
     * @param  string|null  $owner
     * @return \Illuminate\Contracts\Cache\Lock
     */
    public function lock($name, $seconds = 0, $owner = null)
    {
        return new PhordLock($this->cache, $this->prefix . $name, $seconds, $owner);
    }

    /**
     * Restore a lock instance using the owner identifier (so a lock acquired in
     * one request/process can be released from another).
     *
     * @param  string  $name
     * @param  string  $owner
     * @return \Illuminate\Contracts\Cache\Lock
     */
    public function restoreLock($name, $owner)
    {
        return $this->lock($name, 0, $owner);
    }
}
