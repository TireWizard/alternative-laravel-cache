<?php

declare(strict_types=1);

namespace Tests\Support;

use AlternativeLaravelCache\Core\AlternativeCacheStore;

class CountingCacheStore extends AlternativeCacheStore
{
    public CountingCachePool $pool;

    public function __construct(?CountingCachePool $pool = null, string $prefix = 'counting')
    {
        $this->pool = $pool ?? new CountingCachePool();

        parent::__construct(null, $prefix);
    }

    public function wrapConnection()
    {
        return $this->pool;
    }
}
