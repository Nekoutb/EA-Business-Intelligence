<?php

namespace Tests\Unit;

use App\Support\Cache\FailoverStore;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Efficiency step 6: Valkey unreachable -> the file cache answers, pages keep working. */
class FailoverCacheTest extends TestCase
{
    protected function tearDown(): void
    {
        FailoverStore::reset();
        parent::tearDown();
    }

    public function test_falls_back_to_the_file_cache_when_the_primary_is_unreachable(): void
    {
        config([
            'database.redis.client' => 'predis',
            'database.redis.default' => ['host' => '127.0.0.1', 'port' => 1, 'database' => 0, 'timeout' => 0.2],
            'database.redis.cache'   => ['host' => '127.0.0.1', 'port' => 1, 'database' => 1, 'timeout' => 0.2],
            'cache.stores.failover'  => ['driver' => 'failover', 'stores' => ['redis', 'array'], 'retry_after' => 30],
        ]);
        $c = Cache::store('failover');
        $this->assertTrue($c->put('k', 'v', 60));
        $this->assertSame('v', $c->get('k'));
        $this->assertSame('fallback', $c->getStore()->active());
        $this->assertTrue($c->lock('l', 5)->get());
    }

    public function test_uses_the_primary_when_it_answers(): void
    {
        config(['cache.stores.failover' => ['driver' => 'failover', 'stores' => ['array', 'file']]]);
        $c = Cache::store('failover');
        $c->put('k2', 'v2', 60);
        $this->assertSame('v2', Cache::store('array')->get('k2'));
        $this->assertSame('primary', $c->getStore()->active());
    }
}
