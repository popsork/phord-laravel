<?php

namespace Phord\Laravel\Cache;

use Illuminate\Cache\Lock;
use Phord\Cache;

/**
 * A Laravel atomic lock backed by Phord's BEAM-side ETS lock table (over the
 * back-channel). Returned by {@see PhordStore::lock()} / restoreLock(), so
 * `Cache::store('phord')->lock('name')` and `Cache::lock('name')` (when phord is
 * the default store) "just work" — plain Laravel, no developer burden.
 *
 * Extends Laravel's abstract {@see Lock}, which already implements get()/block()
 * (block-with-timeout via LockTimeoutException) and owner()/isOwnedBy() on top of
 * the four primitives below. Each primitive is one back-channel call.
 *
 * NODE-LOCAL: genuinely atomic on a single node (`:ets.insert_new`), but NOT
 * cluster-wide — each pod has its own ETS table. Correct for replicas:1 (what
 * Phord is today); a multi-node lock needs the clustering track. See the
 * Phord.Lock moduledoc.
 */
class PhordLock extends Lock
{
    public function __construct(
        private Cache $cache,
        string $name,
        int $seconds,
        ?string $owner = null,
    ) {
        parent::__construct($name, $seconds, $owner);
    }

    /**
     * Atomically acquire the lock. True iff we got it (exactly one of N racers).
     */
    public function acquire(): bool
    {
        return $this->cache->lockAcquire($this->name, $this->owner, $this->seconds);
    }

    /**
     * Release the lock — owner-checked on the BEAM side, so we only ever release
     * our own.
     */
    public function release(): bool
    {
        return $this->cache->lockRelease($this->name, $this->owner);
    }

    /**
     * Release the lock regardless of ownership.
     */
    public function forceRelease(): void
    {
        $this->cache->lockForceRelease($this->name);
    }

    /**
     * The owner currently written into the lock (backs isLocked()/isOwnedBy()).
     */
    protected function getCurrentOwner(): ?string
    {
        return $this->cache->lockOwner($this->name);
    }
}
