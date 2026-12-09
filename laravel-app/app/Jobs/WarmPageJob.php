<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Console\Commands\WarmPages;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Efficiency step 5: rebuild one saved page for one client, on the "warm"
 * queue. Dispatched right after a warehouse sync that found new data
 * (WarmPages::dispatchFor), and picked up by several workers in parallel
 * (routes/console.php). The same page + filter is queued at most once
 * until a worker starts it.
 */
final class WarmPageJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 1200;
    public int $uniqueFor = 7200;

    public function __construct(public int $tenantId, public array $page)
    {
        $this->onQueue((string) config('warm.queue', 'warm'));
    }

    public function uniqueId(): string
    {
        $q = (array) ($this->page['query'] ?? []);
        ksort($q);
        return $this->tenantId . '|' . ($this->page['label'] ?? '?') . '|' . md5(json_encode($q));
    }

    public function handle(): void
    {
        $tenant = Tenant::find($this->tenantId);
        if (!$tenant) return;
        app(TenantContext::class)->set($tenant);
        $module = $this->page['module'] ?? null;
        if ($module !== null && !$tenant->moduleEnabled($module)) return;

        @ini_set('memory_limit', '1536M');
        $user = User::query()->where('tenant_id', $tenant->id)
            ->when(defined(User::class . '::STATUS_ACTIVE'), fn ($q) => $q->where('status', User::STATUS_ACTIVE))
            ->orderBy('id')->first();
        [$ok, $ms, $note] = WarmPages::warmPage($tenant, $user, $this->page);
        WarmPages::writeMetric($tenant->slug, (string) ($this->page['label'] ?? '?'), $ms, $ok, $note ?? 'queued');
    }
}
