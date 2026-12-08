<?php

declare(strict_types=1);

namespace Paymos\CraftCommerce\services;

use Craft;
use Paymos\Webhook\CommitAwareEventStoreInterface;

/**
 * Commit-aware Paymos webhook event store backed by Craft CMS cache and mutex.
 *
 * `remember()` acquires a non-blocking in-flight mutex without permanently marking
 * the event committed; `commit()` persists the deduplication marker ONLY after the
 * Craft Commerce transaction save succeeds. Failed deliveries release their lock
 * in `releaseAll()` so Paymos retries can complete cleanly.
 */
final class CraftEventStore implements CommitAwareEventStoreInterface
{
    public const DEFAULT_TTL_SECONDS = 604800; // 7 days

    private const CACHE_PREFIX = 'paymos_webhook_event_';
    private const LOCK_PREFIX = 'paymos_webhook_inflight_';

    /** @var array<string, string> eventId => mutex lock name */
    private array $heldLocks = [];

    /** @var object|null Craft cache component override (used in tests) */
    private ?object $cache;

    /** @var object|null Craft mutex component override (used in tests) */
    private ?object $mutex;

    public function __construct(?object $cache = null, ?object $mutex = null)
    {
        $this->cache = $cache;
        $this->mutex = $mutex;
    }

    /**
     * @param string $eventId
     * @param int $ttlSeconds
     */
    public function remember($eventId, $ttlSeconds): bool
    {
        $id = trim((string) $eventId);
        if ($id === '') {
            return false;
        }

        if ($this->isCommitted($id)) {
            return false;
        }

        $mutex = $this->resolveMutex();
        if ($mutex !== null) {
            $lockName = self::lockName($id);
            if (!$mutex->acquire($lockName, 0)) {
                return false;
            }

            if ($this->isCommitted($id)) {
                $mutex->release($lockName);

                return false;
            }

            $this->heldLocks[$id] = $lockName;
        }

        return true;
    }

    /**
     * @param string $eventId
     */
    public function isCommitted($eventId): bool
    {
        $id = trim((string) $eventId);
        if ($id === '') {
            return false;
        }

        $cache = $this->resolveCache();
        if ($cache === null) {
            return false;
        }

        return $cache->get(self::cacheKey($id)) === true;
    }

    /**
     * Persist permanent deduplication marker after processing has succeeded.
     */
    public function commit(string $eventId, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): void
    {
        $id = trim($eventId);
        if ($id === '') {
            return;
        }

        $cache = $this->resolveCache();
        if ($cache !== null) {
            $cache->set(self::cacheKey($id), true, max(1, $ttlSeconds));
        }
    }

    /**
     * Release all held in-flight locks (must be called in a finally block).
     */
    public function releaseAll(): void
    {
        $mutex = $this->resolveMutex();
        if ($mutex !== null) {
            foreach ($this->heldLocks as $lockName) {
                $mutex->release($lockName);
            }
        }
        $this->heldLocks = [];
    }

    public static function cacheKey(string $eventId): string
    {
        return self::CACHE_PREFIX . hash('sha256', $eventId);
    }

    public static function lockName(string $eventId): string
    {
        return self::LOCK_PREFIX . hash('sha256', $eventId);
    }

    private function resolveCache(): ?object
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        return class_exists(Craft::class) && isset(Craft::$app) ? Craft::$app->getCache() : null;
    }

    private function resolveMutex(): ?object
    {
        if ($this->mutex !== null) {
            return $this->mutex;
        }

        return class_exists(Craft::class) && isset(Craft::$app) ? Craft::$app->getMutex() : null;
    }
}
