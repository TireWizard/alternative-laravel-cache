<?php

declare(strict_types=1);

namespace AlternativeLaravelCache\Core;

use Cache\Adapter\Common\AbstractCachePool;
use Cache\Adapter\Common\CacheItem;
use Cache\Adapter\Common\PhpCacheItem;
use Cache\Hierarchy\HierarchicalPoolInterface;
use Cache\TagInterop\TaggableCacheItemPoolInterface;
use Illuminate\Cache\TaggableStore;
use Illuminate\Cache\TaggedCache;
use Psr\Log\LoggerInterface;

abstract class AlternativeCacheStore extends TaggableStore
{
    /**
     * The database connection.
     *
     * @var mixed
     */
    protected $db;

    /**
     * A string that should be prepended to keys.
     *
     * @var string
     */
    protected $prefix;

    /**
     * The Redis connection that should be used.
     *
     * @var string
     */
    protected $connection;

    /**
     * Wrapped connection (see http://www.php-cache.com/).
     *
     * @var AbstractCachePool|HierarchicalPoolInterface|TaggableCacheItemPoolInterface
     */
    protected $wrappedConnection;

    /**
     * Logger for wrapped connection.
     *
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * Tags list. Used only for 1 operation (put, putMany, flush, forever).
     *
     * @var null|array
     */
    protected $tags;

    /**
     * @var array<string, array{value: mixed, tags: array<int, string>}>
     */
    private array $memo = [];

    /**
     * @param mixed $db - something like \Illuminate\Redis\Database
     * @param string $prefix
     * @param string|null $connection - connection name to use (if applicable)
     */
    public function __construct($db, $prefix, $connection = null)
    {
        $this->db = $db;
        $this->setConnection($connection);
        $this->setPrefix($prefix);
    }

    /**
     * Get the Redis database instance.
     *
     * @return mixed
     */
    public function getDb()
    {
        return $this->db;
    }

    /**
     * Set the connection name to be used.
     */
    public function setConnection(?string $connection): void
    {
        $this->connection = $connection;
        $this->wrappedConnection = null;
    }

    /**
     * Wraps DB connection with wrapper from http://www.php-cache.com/
     *
     * @return AbstractCachePool|HierarchicalPoolInterface|TaggableCacheItemPoolInterface
     */
    abstract public function wrapConnection();

    /**
     * Get the connection client wrapper
     * All wrappers listed here: http://www.php-cache.com/
     *
     * @return AbstractCachePool|HierarchicalPoolInterface|TaggableCacheItemPoolInterface
     */
    public function getWrappedConnection()
    {
        if ($this->wrappedConnection === null) {
            $this->wrappedConnection = $this->wrapConnection();
            if ($this->logger) {
                $this->wrappedConnection->setLogger($this->logger);
            }
        }
        return $this->wrappedConnection;
    }

    /**
     * Set logger for wrapped connection.
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
        if ($this->wrappedConnection) {
            $this->wrappedConnection->setLogger($this->logger);
        }
    }

    public function getHierarchySeparator(): string
    {
        return '_';
    }

    /**
     * Retrieve an item from the cache by key.
     *
     * @param string|array $key
     *
     * @return mixed
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function get($key)
    {
        $tags = $this->_pullTags();
        if (is_array($key)) {
            return $this->manyWithTags($key, $tags);
        }

        $memoKey = $this->itemKey($key);
        if (array_key_exists($memoKey, $this->memo)) {
            return $this->memo[$memoKey]['value'];
        }

        $item = $this->getWrappedConnection()->getItem($memoKey);
        $value = $this->decodeItem($item);
        if ($value !== null) {
            $this->memo[$memoKey] = [
                'value' => $value,
                'tags' => $tags ?? [],
            ];
        }

        return $value;
    }

    /**
     * Retrieve multiple items from the cache by key.
     *
     * Items not found in the cache will have a null value.
     *
     * @param array $keys
     *
     * @return array
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function many(array $keys)
    {
        return $this->manyWithTags($keys, $this->_pullTags());
    }

    /**
     * Store an item in the cache for a given number of minutes/seconds.
     *
     * @param string|\Stringable $key
     * @param mixed $value
     * @param \DateTimeInterface|\DateInterval|int|null $ttl - int: seconds
     *
     * @return bool
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function put($key, $value, $ttl)
    {
        $tags = $this->_pullTags();
        $memoKey = $this->itemKey($key);
        unset($this->memo[$memoKey]);

        $saved = $this->getWrappedConnection()->save(
            $this->newItem($key, $value, $tags, $ttl)
        );
        if ($saved) {
            $this->memo[$memoKey] = [
                'value' => $value,
                'tags' => $tags ?? [],
            ];
        }

        return $saved;
    }

    /**
     * Store multiple items in the cache for a given number of minutes.
     *
     * @param array $values - ['cache_key' => $cacheValue]
     * @param \DateTimeInterface|\DateInterval|int|null $ttl - int: seconds
     *
     * @return bool
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function putMany(array $values, $ttl)
    {
        if (!count($values)) {
            return false;
        }
        $tags = $this->_pullTags();
        foreach ($values as $key => $value) {
            unset($this->memo[$this->itemKey($key)]);
            $this->getWrappedConnection()->saveDeferred($this->newItem($key, $value, $tags, $ttl));
        }
        $saved = $this->getWrappedConnection()->commit();
        if ($saved) {
            foreach ($values as $key => $value) {
                $this->memo[$this->itemKey($key)] = [
                    'value' => $value,
                    'tags' => $tags ?? [],
                ];
            }
        }

        return $saved;
    }

    /**
     * Increment the value of an item in the cache.
     * Note: be careful implementing database native increment - real $key in db may be not
     * the same as $this->itemKey($key)
     *
     * @param string|\Stringable $key
     * @param int $value
     *
     * @return int|bool
     */
    public function increment($key, $value = 1)
    {
        $tags = $this->_pullTags();
        $memoKey = $this->itemKey($key);
        unset($this->memo[$memoKey]);
        $item = $this->getWrappedConnection()->getItem($memoKey);
        if ($item->isHit()) {
            $item->set((int)$item->get() + (int)$value);
            $saved = $this->getWrappedConnection()->save($item);
            $newValue = $item->get();
            if ($saved) {
                $this->memo[$memoKey] = [
                    'value' => $newValue,
                    'tags' => $tags ?? [],
                ];
            }
            return $newValue;
        }
        return false;
    }

    /**
     * Decrement the value of an item in the cache.
     * Note: be careful implementing database native increment - real $key in db may be not
     * the same as $this->itemKey($key)
     *
     * @param string|\Stringable $key
     * @param int $value
     *
     * @return int|bool
     */
    public function decrement($key, $value = 1)
    {
        $tags = $this->_pullTags();
        $memoKey = $this->itemKey($key);
        unset($this->memo[$memoKey]);
        $item = $this->getWrappedConnection()->getItem($memoKey);
        if ($item->isHit()) {
            $item->set((int)$item->get() - (int)$value);
            $saved = $this->getWrappedConnection()->save($item);
            $newValue = $item->get();
            if ($saved) {
                $this->memo[$memoKey] = [
                    'value' => $newValue,
                    'tags' => $tags ?? [],
                ];
            }
            return $newValue;
        }
        return false;
    }

    /**
     * Store an item in the cache indefinitely.
     *
     * @param string|\Stringable $key
     * @param mixed $value
     *
     * @return bool
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function forever($key, $value)
    {
        $tags = $this->_pullTags();
        $memoKey = $this->itemKey($key);
        unset($this->memo[$memoKey]);

        $saved = $this->getWrappedConnection()->save($this->newItem($key, $value, $tags));
        if ($saved) {
            $this->memo[$memoKey] = [
                'value' => $value,
                'tags' => $tags ?? [],
            ];
        }

        return $saved;
    }

    /**
     * Set the expiration of a cached item.
     *
     * @param string|\Stringable $key
     * @param int $seconds
     *
     * @return bool
     */
    public function touch($key, $seconds)
    {
        $this->_pullTags();
        $item = $this->getWrappedConnection()->getItem($this->itemKey($key));
        if (!$item->isHit()) {
            unset($this->memo[$this->itemKey($key)]);
            return false;
        }

        $item->expiresAfter($seconds);
        $saved = $this->getWrappedConnection()->save($item);
        if (!$saved) {
            unset($this->memo[$this->itemKey($key)]);
        }

        return $saved;
    }

    /**
     * Remove an item from the cache.
     *
     * @param string|\Stringable $key
     *
     * @return bool
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function forget($key)
    {
        $this->_pullTags();
        $memoKey = $this->itemKey($key);
        $this->purgeMemoByStorageKey($memoKey);
        return (bool)$this->getWrappedConnection()->deleteItem($memoKey);
    }

    /**
     * Remove all items from the cache.
     *
     * @return bool
     */
    public function flush()
    {
        $tags = $this->_pullTags();
        if (empty($tags)) {
            $flushed = (bool)$this->getWrappedConnection()->clear();
            if ($flushed) {
                $this->resetMemo();
            }
            return $flushed;
        }

        $flushed = (bool)$this->getWrappedConnection()->invalidateTags($tags);
        if ($flushed) {
            $this->purgeMemoByTags($tags);
        }
        return $flushed;
    }

    public function resetMemo(): void
    {
        $this->memo = [];
    }

    public function purgeMemoByTags(array $tags): void
    {
        if (empty($tags)) {
            return;
        }

        $tagLookup = array_fill_keys($tags, true);
        foreach ($this->memo as $memoKey => $entry) {
            foreach ($entry['tags'] as $tag) {
                if (isset($tagLookup[$tag])) {
                    unset($this->memo[$memoKey]);
                    continue 2;
                }
            }
        }
    }

    public function getMemoStats(): array
    {
        return [
            'entries' => count($this->memo),
            'bytes' => strlen(serialize($this->memo)),
        ];
    }

    private function purgeMemoByStorageKey(string $memoKey): void
    {
        unset($this->memo[$memoKey]);

        if (!$this->getWrappedConnection() instanceof HierarchicalPoolInterface) {
            return;
        }

        $childPrefix = $memoKey . $this->getHierarchySeparator();
        foreach (array_keys($this->memo) as $existingMemoKey) {
            if (strpos($existingMemoKey, $childPrefix) === 0) {
                unset($this->memo[$existingMemoKey]);
            }
        }
    }

    /**
     * Remove all items from the cache.
     */
    public function clear(): bool
    {
        return $this->flush();
    }

    /**
     * Set the cache key prefix.
     */
    public function setPrefix(string $prefix): void
    {
        $separator = $this->getHierarchySeparator();
        $this->prefix = $separator . (!empty($prefix) ? $prefix . $separator : '');
    }

    /**
     * Get the cache key prefix.
     */
    public function getPrefix(): string
    {
        return $this->prefix;
    }

    /**
     * @return mixed
     */
    protected function decodeItem(PhpCacheItem $item)
    {
        if ($item->isHit()) {
            return $item->get();
        }
        return null;
    }

    /**
     * @param mixed $value
     *
     * @return int|string
     */
    protected function encodeValue($value)
    {
        return $value;
    }

    protected function getDefaultDuration(): int
    {
        return 31536000; //< 365 days
    }

    /**
     * @param string|\Stringable $key
     * @param mixed $value
     * @param array|null $tags
     * @param \DateTimeInterface|\DateInterval|int|null $ttl - int: seconds
     *
     * @return CacheItem
     * @throws \Psr\Cache\InvalidArgumentException
     */
    protected function newItem($key, $value, ?array $tags = null, $ttl = null)
    {
        $ttl = $ttl === null ? $this->getDefaultDuration() : max(1, (int)$ttl);
        $item = $this->getWrappedConnection()->getItem($this->itemKey($key));
        $item
            ->set($this->encodeValue($value))
            ->expiresAfter($ttl);
        if (!empty($tags)) {
            $item->setTags($tags);
        }
        return $item;
    }

    private function manyWithTags(array $keys, ?array $tags): array
    {
        $results = [];
        $misses = [];
        $missStorageKeys = [];

        foreach ($keys as $key) {
            $memoKey = $this->itemKey($key);
            if (array_key_exists($memoKey, $this->memo)) {
                $results[$key] = $this->memo[$memoKey]['value'];
                continue;
            }

            $results[$key] = null;
            $misses[$memoKey] = $key;
            $missStorageKeys[] = $memoKey;
        }

        if (!empty($missStorageKeys)) {
            $items = $this->getWrappedConnection()->getItems($missStorageKeys);
            foreach ($items as $memoKey => $item) {
                $value = $this->decodeItem($item);
                $originalKey = $misses[$memoKey];
                $results[$originalKey] = $value;
                if ($value !== null) {
                    $this->memo[$memoKey] = [
                        'value' => $value,
                        'tags' => $tags ?? [],
                    ];
                }
            }
        }

        return $results;
    }

    /**
     * Convert user-friendly key to a real key in storage
     *
     * @param string|\Stringable $key
     */
    public function itemKey($key): string
    {
        return $this->prefix . $this->fixItemKey((string)$key);
    }

    /**
     * Fix original item key to be compatible with cache storeage wrapper.
     * Used in some stores to fix not allowed chars usage in key name
     */
    public function fixItemKey(string $key): string
    {
        return ltrim($key, $this->getHierarchySeparator());
    }

    /**
     * Set tags list for a single operation.
     * Note: any get/save/delete operation will reset tags list even it is not using them
     *
     * @return $this
     */
    public function _setTagsForNextOperation(array $tags)
    {
        $this->tags = $tags;
        return $this;
    }

    public function _pullTags(): ?array
    {
        if ($this->tags !== null) {
            $tags = $this->tags;
            $this->tags = null;
            return $tags;
        }
        return null;
    }

    /**
     * Begin executing a new tags operation.
     *
     * @param array|string $names
     *
     * @return AlternativeTaggedCache|TaggedCache
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function tags($names)
    {
        if (is_string($names)) {
            $names = [$names];
        }
        if (!is_array($names)) {
            throw new \Cache\Adapter\Common\Exception\InvalidArgumentException(
                '$names argument should be array or string'
            );
        }
        $tags = new AlternativeTagSet($this, $names);
        return new AlternativeTaggedCache($this, $this->getPrefix(), $tags);
    }
}
