<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\User;
use App\Support\WarehouseReads;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Side-by-side check of warehouse reads against live Odoo, page by page
 * (efficiency step 4). Each page is computed once with live Odoo as the
 * source of truth while every read is also answered from the warehouse and
 * compared (shadow mode). Nothing is written except the page's normal saved
 * result, which is computed from live Odoo as usual.
 *
 * A page is ready to switch on (BMS_WAREHOUSE_READ_PAGES) when it shows
 * 0 differences on every client.
 *
 *   php artisan bms:warehouse-check                     every page in bi.warehouse_reads.pages, every client
 *   php artisan bms:warehouse-check --page=billing --tenant=kwr
 *   php artisan bms:warehouse-check --log               summarise storage/logs/warehouse-shadow.log
 *
 * Needs the client's Odoo keys, so it runs on production (read-only for
 * Odoo), not on dev or staging.
 */
final class WarehouseCheck extends Command
{
    protected $signature = 'bms:warehouse-check
                            {--tenant= : Only this tenant slug}
                            {--page=   : Only this warm.php label (comma list allowed)}
                            {--log     : Summarise the shadow log instead of running pages}
                            {--show=5  : Differences shown per page}';

    protected $description = 'Compare warehouse reads with live Odoo for each report page (shadow run)';

    public function handle(): int
    {
        if ($this->option('log')) return $this->summariseLog();

        @ini_set('memory_limit', '1536M');
        config(['bi.warehouse_reads.mode' => 'shadow']);
        $wanted = array_filter(array_map('trim', explode(',', (string) $this->option('page'))));
        if ($wanted === []) $wanted = (array) config('bi.warehouse_reads.pages', []);
        config(['bi.warehouse_reads.pages' => $wanted]);

        $q = Tenant::real();
        if (defined(Tenant::class . '::STATUS_SUSPENDED')) $q->where('status', '!=', Tenant::STATUS_SUSPENDED);
        if (($only = trim((string) $this->option('tenant'))) !== '') $q->where('slug', $only);

        $rows = [];
        $logStart = is_file(WarehouseReads::shadowLog()) ? filesize(WarehouseReads::shadowLog()) : 0;
        foreach ($q->orderBy('id')->get() as $tenant) {
            app(TenantContext::class)->set($tenant);
            \App\Odoo\Warehouse\Query::resetReadiness();
            $user = User::query()->where('tenant_id', $tenant->id)->orderBy('id')->first();
            foreach ((array) config('warm.pages', []) as $page) {
                $label = (string) ($page['label'] ?? '');
                if (!in_array($label, $wanted, true) && !in_array('*', $wanted, true)) continue;
                $module = $page['module'] ?? null;
                if ($module !== null && !$tenant->moduleEnabled($module)) continue;

                WarehouseReads::resetStats();
                [$ok, $ms, $note] = WarmPages::warmPage($tenant, $user, $page);
                $s = WarehouseReads::stats()[$label] ?? ['warehouse' => 0, 'live' => 0, 'error' => 0, 'mismatch' => 0, 'reasons' => []];
                $total = $s['warehouse'] + $s['live'] + $s['error'] + $s['mismatch'];
                arsort($s['reasons']);
                $rows[] = [
                    $tenant->slug, $label, $ok ? sprintf('%.1fs', $ms / 1000) : 'failed: ' . mb_substr((string) $note, 0, 40),
                    $total, $s['warehouse'], $s['mismatch'], $s['live'] + $s['error'],
                    $total > 0 && $s['mismatch'] === 0 && $s['live'] + $s['error'] === 0 ? 'READY' : ($s['mismatch'] === 0 ? 'partly' : 'DIFFERS'),
                    mb_substr((string) (array_key_first($s['reasons']) ?? ''), 0, 70),
                ];
            }
        }
        $this->table(['Client', 'Page', 'Time (live)', 'Reads', 'Equal', 'Differ', 'Still live', 'Status', 'Top reason'], $rows);
        $this->line('READY = every read answered by the warehouse with Odoo\'s figures. Differences: --log, or '
            . WarehouseReads::shadowLog());
        $this->showDiffs($logStart);
        return self::SUCCESS;
    }

    private function showDiffs(int $from): void
    {
        $path = WarehouseReads::shadowLog();
        if (!is_file($path)) return;
        $fh = fopen($path, 'r');
        fseek($fh, $from);
        $shown = [];
        $max = max(0, (int) $this->option('show'));
        while (($line = fgets($fh)) !== false) {
            $r = json_decode($line, true);
            if (!is_array($r) || !empty($r['ok'])) continue;
            $k = $r['tenant'] . '|' . $r['page'];
            if (($shown[$k] = ($shown[$k] ?? 0) + 1) > $max) continue;
            $this->warn(sprintf('%s %s %s.%s: %s', $r['tenant'], $r['page'], $r['model'], $r['method'],
                implode(' · ', array_slice((array) $r['diffs'], 0, 3))));
        }
        fclose($fh);
    }

    private function summariseLog(): int
    {
        $path = WarehouseReads::shadowLog();
        if (!is_file($path)) { $this->warn('No shadow log yet: ' . $path); return self::SUCCESS; }
        $agg = [];
        $fh = fopen($path, 'r');
        fseek($fh, max(0, filesize($path) - 32 * 1024 * 1024));
        while (($line = fgets($fh)) !== false) {
            $r = json_decode($line, true);
            if (!is_array($r)) continue;
            $k = $r['tenant'] . '|' . $r['page'];
            $agg[$k] ??= ['tenant' => $r['tenant'], 'page' => $r['page'], 'n' => 0, 'bad' => 0, 'wh' => 0, 'live' => 0, 'last' => ''];
            $agg[$k]['n']++;
            if (empty($r['ok'])) $agg[$k]['bad']++;
            $agg[$k]['wh'] += (int) ($r['ms_wh'] ?? 0);
            $agg[$k]['live'] += (int) ($r['ms_live'] ?? 0);
            $agg[$k]['last'] = substr((string) $r['ts'], 0, 16);
        }
        fclose($fh);
        $this->table(['Tenant id', 'Page', 'Compared reads', 'Differ', 'Warehouse time', 'Odoo time', 'Last'],
            array_map(fn ($a) => [$a['tenant'], $a['page'], $a['n'], $a['bad'],
                sprintf('%.1fs', $a['wh'] / 1000), sprintf('%.1fs', $a['live'] / 1000), $a['last']], array_values($agg)));
        return self::SUCCESS;
    }
}
