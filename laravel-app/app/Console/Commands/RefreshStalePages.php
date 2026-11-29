<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\User;
use App\Support\DataFreshness;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Recompute the pages people opened after their data changed.
 *
 * Pages are listed by App\Support\DataFreshness when a visitor is served a
 * result older than the tenant's last real data change — whatever period
 * they picked. This worker takes them oldest first and recomputes each one
 * exactly as the warm sweep does (WarmPages::warmPage), so the next load
 * shows the new figures. It has its own lock and never waits for the
 * 40-minute sweep. Scheduled every minute (routes/console.php).
 */
final class RefreshStalePages extends Command
{
    protected $signature = 'bms:refresh-stale
                            {--seconds=240 : Stop taking new pages after this many seconds}';

    protected $description = 'Recompute cached pages that were viewed after their data changed';

    public function handle(): int
    {
        $lock = Cache::lock('bms:refresh-stale:lock', 1800);
        if (!$lock->get()) {
            $this->line('A refresh run is already active — skipped.');
            return self::SUCCESS;
        }
        @ini_set('memory_limit', '1536M');
        $deadline = microtime(true) + max(30, (int) $this->option('seconds'));
        $pages = (array) config('warm.pages', []);
        $done = 0;

        try {
            while (microtime(true) < $deadline && ($item = DataFreshness::take()) !== null) {
                $tenant = Tenant::find((int) $item['tenant_id']);
                $def = null;
                foreach ($pages as $p) {
                    if (($p['label'] ?? '') === $item['label']) { $def = $p; break; }
                }
                if (!$tenant || !$def) { DataFreshness::finish($item['key']); continue; }

                app(TenantContext::class)->set($tenant);
                $module = $def['module'] ?? null;
                if ($module !== null && method_exists($tenant, 'moduleEnabled') && !$tenant->moduleEnabled($module)) {
                    DataFreshness::finish($item['key']);
                    continue;
                }
                $user = User::query()->where('tenant_id', $tenant->id)
                    ->when(defined(User::class . '::STATUS_ACTIVE'), fn ($q) => $q->where('status', User::STATUS_ACTIVE))
                    ->orderBy('id')->first();

                $def['query'] = array_merge((array) ($def['query'] ?? []), (array) $item['query']);
                [$ok, $ms, $note] = WarmPages::warmPage($tenant, $user, $def);
                DataFreshness::finish($item['key']);
                $done++;
                $this->line(sprintf('  %s %-18s %-18s %s %7.1fs %s', $ok ? '✓' : '✗', $tenant->slug, $item['label'],
                    json_encode($item['query']), $ms / 1000, $note ?? ''));
            }
        } finally {
            $lock->release();
        }

        if ($done > 0) $this->info("Refreshed {$done} page(s).");
        return self::SUCCESS;
    }
}
