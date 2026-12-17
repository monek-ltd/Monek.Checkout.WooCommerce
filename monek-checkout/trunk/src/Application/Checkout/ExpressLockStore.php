<?php

namespace Monek\Checkout\Application\Checkout;

/**
 * Short-lived, first-writer-wins locks used to make express verification
 * single use.
 */
interface ExpressLockStore
{
    /**
     * Takes the lock for $owner. Must be atomic: when two requests race for the
     * same key, exactly one of them gets true.
     *
     * @return bool True only when no live lock existed for the key.
     */
    public function acquire(string $key, string $owner, int $ttlSeconds): bool;

    /**
     * @return string|null The owner of the live lock for the key, or null when there is none.
     */
    public function owner(string $key): ?string;
}
