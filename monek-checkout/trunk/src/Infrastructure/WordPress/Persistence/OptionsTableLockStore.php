<?php

namespace Monek\Checkout\Infrastructure\WordPress\Persistence;

use Monek\Checkout\Application\Checkout\ExpressLockStore;

/**
 * Lock store backed by the WordPress options table.
 *
 * Rows are written with INSERT IGNORE so the unique index on option_name
 * decides which of two concurrent requests wins (the same approach WordPress
 * core uses for its upgrader lock). Transients and add_option() cannot give
 * that guarantee. The table is queried directly so a persistent object cache
 * cannot serve a stale answer.
 *
 * Each row stores "<expiry unix time>:<owner>" and is not autoloaded.
 */
class OptionsTableLockStore implements ExpressLockStore
{
    private const OPTION_PREFIX = 'monek_express_lock_';
    private const PURGE_FLAG = 'monek_express_lock_purged';
    private const PURGE_INTERVAL_SECONDS = 3600;

    public function acquire(string $key, string $owner, int $ttlSeconds): bool
    {
        $database = $this->database();
        if ($database === null || $key === '') {
            return false;
        }

        $now = time();
        $name = self::OPTION_PREFIX . $key;

        $this->purgeExpiredOccasionally($database, $now);

        // Clear this key if its previous lock has lapsed, so it can be taken again.
        $database->query($database->prepare(
            "DELETE FROM {$database->options} WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) < %d",
            $name,
            $now
        ));

        $inserted = $database->query($database->prepare(
            "INSERT IGNORE INTO {$database->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name,
            ($now + max(1, $ttlSeconds)) . ':' . $owner
        ));

        return $inserted === 1;
    }

    public function owner(string $key): ?string
    {
        $database = $this->database();
        if ($database === null || $key === '') {
            return null;
        }

        $value = $database->get_var($database->prepare(
            "SELECT option_value FROM {$database->options} WHERE option_name = %s LIMIT 1",
            self::OPTION_PREFIX . $key
        ));

        if (! is_string($value) || strpos($value, ':') === false) {
            return null;
        }

        [$expiry, $owner] = explode(':', $value, 2);

        return (int) $expiry >= time() ? $owner : null;
    }

    private function purgeExpiredOccasionally($database, int $now): void
    {
        if (! function_exists('get_transient') || ! function_exists('set_transient')) {
            return;
        }

        if (get_transient(self::PURGE_FLAG) !== false) {
            return;
        }

        set_transient(self::PURGE_FLAG, 1, self::PURGE_INTERVAL_SECONDS);

        $database->query($database->prepare(
            "DELETE FROM {$database->options} WHERE option_name LIKE %s AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) < %d",
            $database->esc_like(self::OPTION_PREFIX) . '%',
            $now
        ));
    }

    /**
     * @return \wpdb|null
     */
    private function database()
    {
        global $wpdb;

        return is_object($wpdb) && isset($wpdb->options) ? $wpdb : null;
    }
}
