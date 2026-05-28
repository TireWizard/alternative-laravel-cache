<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['file', 'hierarchial_file', 'redis', 'memcached'] as $storeName) {
            try {
                $store = Cache::store($storeName)->getStore();
                if (method_exists($store, 'resetMemo')) {
                    $store->resetMemo();
                }
            } catch (Throwable $e) {
                // Some optional stores may not be available in a given test environment.
            }
        }
    }
}
