<?php

declare(strict_types=1);

namespace Tests\Support;

use Cache\Adapter\Common\AbstractCachePool;
use Cache\Adapter\Common\PhpCacheItem;

class CountingCachePool extends AbstractCachePool
{
    public int $fetches = 0;
    public int $stores = 0;
    public int $deletes = 0;
    public int $clears = 0;
    public int $invalidateTags = 0;

    /**
     * @var array<string, array{value: mixed, tags: array<int, string>, expiration: ?int}>
     */
    private array $items = [];

    /**
     * @var array<string, array<int, string>>
     */
    private array $lists = [];

    protected function storeItemInCache(PhpCacheItem $item, $ttl)
    {
        $this->stores++;
        $this->items[$item->getKey()] = [
            'value' => $item->get(),
            'tags' => $item->getTags(),
            'expiration' => $ttl === null ? null : time() + (int)$ttl,
        ];

        return true;
    }

    protected function fetchObjectFromCache($key)
    {
        $this->fetches++;
        if (!isset($this->items[$key])) {
            return [false, null, [], null];
        }

        $item = $this->items[$key];
        if ($item['expiration'] !== null && $item['expiration'] <= time()) {
            unset($this->items[$key]);
            return [false, null, [], null];
        }

        return [true, $item['value'], $item['tags'], $item['expiration']];
    }

    protected function clearAllObjectsFromCache()
    {
        $this->clears++;
        $this->items = [];
        $this->lists = [];

        return true;
    }

    protected function clearOneObjectFromCache($key)
    {
        $this->deletes++;
        unset($this->items[$key]);

        return true;
    }

    protected function getList($name)
    {
        return array_values($this->lists[$name] ?? []);
    }

    protected function removeList($name)
    {
        unset($this->lists[$name]);

        return true;
    }

    protected function appendListItem($name, $key)
    {
        $this->lists[$name][$key] = $key;
    }

    protected function removeListItem($name, $key)
    {
        unset($this->lists[$name][$key]);
    }

    public function invalidateTags(array $tags)
    {
        $this->invalidateTags++;

        return parent::invalidateTags($tags);
    }
}
