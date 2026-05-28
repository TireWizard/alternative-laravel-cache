<?php

declare(strict_types=1);

namespace Tests\Feature;

use AlternativeLaravelCache\Core\AlternativeTagSet;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Tests\Support\CountingCachePool;
use Tests\Support\CountingCacheStore;
use Tests\TestCase;

class InStoreMemoizationTest extends TestCase
{
    public function testUntaggedMemoHitAvoidsSecondBackendRead(): void
    {
        $pool = new CountingCachePool();
        $store = new CountingCacheStore($pool);

        $store->put('k', 'v1', 60);

        self::assertSame('v1', $store->get('k'));
        self::assertSame('v1', $store->get('k'));
        self::assertSame(0, $pool->fetches);
        self::assertSame(1, $store->getMemoStats()['entries']);
    }

    public function testManyFetchesOnlyMemoMissesAndPreservesOrder(): void
    {
        $pool = new CountingCachePool();
        $store = new CountingCacheStore($pool);

        $store->putMany(['a' => 'A', 'b' => 'B'], 60);
        self::assertSame(['a' => 'A', 'b' => 'B'], $store->many(['a', 'b']));
        self::assertSame(['a' => 'A', 'b' => 'B', 'c' => null], $store->get(['a', 'b', 'c']));
        self::assertSame(1, $pool->fetches);
    }

    public function testTaggedRememberMemoizesReadAndWriteHalves(): void
    {
        $repo = $this->repository();
        $calls = 0;

        self::assertSame('v1', $repo->tags(['dealer_1'])->remember('k', 60, function () use (&$calls) {
            $calls++;
            return 'v1';
        }));
        self::assertSame('v1', $repo->tags(['dealer_1'])->remember('k', 60, function () use (&$calls) {
            $calls++;
            return 'v2';
        }));

        self::assertSame(1, $calls);
        self::assertSame(1, $repo->getStore()->pool->fetches);
        self::assertSame(1, $repo->getStore()->pool->stores);
    }

    public function testTaggedFlushPrunesOnlyMatchingMemoEntries(): void
    {
        $repo = $this->repository();

        $repo->tags(['dealer_1'])->put('k1', 'dealer one', 60);
        $repo->tags(['dealer_2'])->put('k2', 'dealer two', 60);
        self::assertSame('dealer one', $repo->tags(['dealer_1'])->get('k1'));
        self::assertSame('dealer two', $repo->tags(['dealer_2'])->get('k2'));

        $repo->tags(['dealer_1'])->flush();

        self::assertNull($repo->tags(['dealer_1'])->get('k1'));
        self::assertSame('dealer two', $repo->tags(['dealer_2'])->get('k2'));
    }

    public function testLatestWriteWinsForCrossTagMemoIdentity(): void
    {
        $repo = $this->repository();

        $repo->tags(['a'])->put('k', 'v1', 60);
        $repo->tags(['b'])->put('k', 'v2', 60);

        $repo->tags(['a'])->flush();
        self::assertSame('v2', $repo->tags(['b'])->get('k'));

        $repo->tags(['b'])->flush();
        self::assertNull($repo->tags(['b'])->get('k'));
    }

    public function testPutForeverForgetAndPutManyInvalidateMemoPerKey(): void
    {
        $store = new CountingCacheStore();

        $store->put('k', 'v1', 60);
        self::assertSame('v1', $store->get('k'));
        $store->forever('k', 'v2');
        self::assertSame('v2', $store->get('k'));
        $store->putMany(['k' => 'v3', 'other' => 'kept'], 60);
        self::assertSame('v3', $store->get('k'));
        self::assertSame('kept', $store->get('other'));
        self::assertTrue($store->forget('k'));
        self::assertNull($store->get('k'));
        self::assertSame('kept', $store->get('other'));
    }

    public function testIncrementAndDecrementRefreshMemoAfterSuccessfulSave(): void
    {
        $store = new CountingCacheStore();

        $store->put('n', 10, 60);
        self::assertSame(10, $store->get('n'));
        self::assertSame(12, $store->increment('n', 2));
        self::assertSame(12, $store->get('n'));
        self::assertSame(9, $store->decrement('n', 3));
        self::assertSame(9, $store->get('n'));
        self::assertFalse($store->increment('missing'));
    }

    public function testDistinctStoreInstancesDoNotShareMemo(): void
    {
        $pool = new CountingCachePool();
        $one = new CountingCacheStore($pool, 'shared');
        $two = new CountingCacheStore($pool, 'shared');

        $one->put('k', 'v1', 60);
        self::assertSame('v1', $one->get('k'));
        self::assertSame('v1', $two->get('k'));

        self::assertSame(1, $pool->fetches);
    }

    public function testResetMemoClearsMemoButNotBackingStorage(): void
    {
        $store = new CountingCacheStore();

        $store->put('k', 'v1', 60);
        self::assertSame('v1', $store->get('k'));
        self::assertSame(1, $store->getMemoStats()['entries']);

        $store->resetMemo();

        self::assertSame(0, $store->getMemoStats()['entries']);
        self::assertSame('v1', $store->get('k'));
    }

    public function testRepositoryConveniencePathsComposeThroughMemoAwareStoreMethods(): void
    {
        $repo = $this->repository();

        self::assertTrue($repo->add('k', 'v1', 60));
        self::assertFalse($repo->add('k', 'ignored', 60));
        self::assertSame('v1', $repo->get('k'));
        self::assertSame('v1', $repo->pull('k'));
        self::assertNull($repo->get('k'));
    }

    public function testTagKeysAreStableAndResetPrunesRecordedKey(): void
    {
        $store = new CountingCacheStore();
        $first = new AlternativeTagSet($store, ['dealer_1']);
        $second = new AlternativeTagSet($store, ['dealer_1']);

        self::assertSame($first->getKeys(), $second->getKeys());

        $repo = new Repository($store);
        $repo->tags(['dealer_1'])->put('k', 'v1', 60);
        self::assertSame('v1', $repo->tags(['dealer_1'])->get('k'));
        $repo->tags(['dealer_1'])->flush();
        self::assertNull($repo->tags(['dealer_1'])->get('k'));
        $repo->tags(['dealer_1'])->put('k', 'v2', 60);
        self::assertSame('v2', $repo->tags(['dealer_1'])->get('k'));
        $repo->tags(['dealer_1'])->flush();
        self::assertNull($repo->tags(['dealer_1'])->get('k'));
    }

    public function testStoreInstanceReusePrecondition(): void
    {
        $first = Cache::store('file')->getStore();
        $second = Cache::store('file')->getStore();

        self::assertSame(spl_object_id($first), spl_object_id($second));
    }

    private function repository(): Repository
    {
        return new Repository(new CountingCacheStore());
    }
}
