<?php

namespace Tests\Feature;

use App\Console\Commands\WarmPages;
use App\Jobs\WarmPageJob;
use App\Models\Tenant;
use App\Support\DataFreshness;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Efficiency step 5: pages rebuilt after each sync on a parallel queue; a full refresh list. */
class WarmAfterSyncTest extends TestCase
{
    use DatabaseTransactions;

    public function test_sweep_skips_itself_after_sync_mode_and_queue_mode_dispatches_jobs(): void
    {
        Queue::fake();
        $tenant = Tenant::create(['slug' => 'wa-' . strtolower(Str::random(6)), 'name' => 'WA', 'status' => Tenant::STATUS_ACTIVE]);

        config(['warm.mode' => 'after_sync']);
        $this->artisan('bms:warm', ['--tenant' => $tenant->slug])
            ->expectsOutputToContain('sweep skipped')->assertSuccessful();

        // Module "dashboard" switched on for this client only.
        $tenant->modules()->create(['module_key' => 'dashboard', 'enabled' => true]);
        $n = WarmPages::dispatchFor($tenant->fresh());
        $this->assertSame(7, $n);   // 3 dashboard filters + 2 last-month variants + 2 business insights reports
        Queue::assertPushed(WarmPageJob::class, 7);
        Queue::assertPushed(WarmPageJob::class, fn ($job) => $job->queue === 'warm' && $job->tenantId === $tenant->id);
    }

    public function test_page_someone_waits_for_takes_a_background_place_when_the_list_is_full(): void
    {
        Cache::forget('bms:refresh:queue');
        $cap = (new \ReflectionClassConstant(DataFreshness::class, 'QUEUE_CAP'))->getValue();
        $q = [];
        for ($i = 0; $i < $cap; $i++) {
            $q["1|bg|{$i}"] = ['key' => "1|bg|{$i}", 'tenant_id' => 1, 'label' => 'bg', 'query' => ['n' => $i],
                               'at' => 1000 + $i, 'started' => null, 'bg' => true];
        }
        Cache::forever('bms:refresh:queue', $q);

        $this->assertFalse(DataFreshness::enqueue(1, 'more-bg', [], true), 'background work waits when full');
        $this->assertTrue(DataFreshness::enqueue(1, 'dashboard', ['period' => 'ytd']), 'a viewed page gets in');
        $pending = DataFreshness::pending();
        $this->assertCount($cap, $pending);
        $this->assertArrayNotHasKey('1|bg|' . ($cap - 1), $pending, 'the newest background item made room');
        Cache::forget('bms:refresh:queue');
    }
}
