<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\User;
use App\Support\CacheFreshness;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Filter checker: opens every report page a tenant can see with three period
 * selections and verifies each page renders and reacts to the filter the way
 * config/warm.php says it must ('period' key):
 *
 *   flow   figures for the period      → YTD M−1, YTD M and month M must differ
 *   as_at  balances at the period end  → YTD M−1 and YTD M must differ
 *   none   independent of the period   → only has to render
 *
 * M = last closed month. A page with no 'period' key is checked as 'flow',
 * so a new page cannot slip through. When the ledger has no entries in month
 * M the reaction test is skipped (reported "no data"), never failed.
 *
 * Pages are computed like the warm worker does (controller call, force
 * recompute), which also pre-warms these filter combinations. Results go to
 * storage/logs/filter-check.log with a one-line summary, so a run that found
 * nothing still says it ran.
 */
final class FilterCheck extends Command
{
    protected $signature = 'bms:filter-check
                            {--tenant= : Only this tenant slug}
                            {--page=   : Only pages whose label contains this}';

    protected $description = 'Check every report page renders and follows the period filter';

    public function handle(): int
    {
        $lock = Cache::lock('bms:filter-check:lock', 14400);
        if (!$lock->get()) { $this->line('A filter check is already running — skipped.'); return self::SUCCESS; }
        @ini_set('memory_limit', '1536M');

        $t0 = microtime(true);
        $m  = (new \DateTimeImmutable('first day of this month'))->modify('-1 month');   // last closed month
        $m1 = $m->modify('-1 month');
        $variants = [
            'ytd_prev'  => ['period' => 'ytd',   'year' => (int) $m1->format('Y'), 'month' => (int) $m1->format('n')],
            'ytd_last'  => ['period' => 'ytd',   'year' => (int) $m->format('Y'),  'month' => (int) $m->format('n')],
            'month_last'=> ['period' => 'month', 'year' => (int) $m->format('Y'),  'month' => (int) $m->format('n')],
        ];

        $q = Tenant::real();
        if (defined(Tenant::class . '::STATUS_SUSPENDED')) $q->where('status', '!=', Tenant::STATUS_SUSPENDED);
        if (($only = trim((string) $this->option('tenant'))) !== '') $q->where('slug', $only);
        $filter = trim((string) $this->option('page'));

        $lines = []; $ok = 0; $fail = 0; $skip = 0;
        try {
            foreach ($q->orderBy('id')->get() as $tenant) {
                app(TenantContext::class)->set($tenant);
                $user = User::query()->where('tenant_id', $tenant->id)
                    ->when(defined(User::class . '::STATUS_ACTIVE'), fn ($u) => $u->where('status', User::STATUS_ACTIVE))
                    ->orderBy('id')->first();
                $monthHasData = $this->monthHasEntries((int) $tenant->id, $m);

                foreach ((array) config('warm.pages', []) as $page) {
                    $label = (string) ($page['label'] ?? '?');
                    if ($filter !== '' && !str_contains($label, $filter)) continue;
                    if (($page['query']['period'] ?? 'ytd') !== 'ytd') continue;   // dashboard-mtd / -month: same page as 'dashboard'
                    $module = $page['module'] ?? null;
                    if ($module !== null && !$tenant->moduleEnabled($module)) continue;
                    $kind = (string) ($page['period'] ?? 'flow');

                    $fp = []; $err = null; $ms = 0.0;
                    foreach ($variants as $vk => $vq) {
                        if ($kind !== 'flow' && $vk === 'month_last') continue;
                        if ($kind === 'none' && $vk === 'ytd_prev') continue;
                        [$f, $e, $t] = $this->probe($tenant, $user, $page, $vq);
                        $ms += $t;
                        if ($e !== null) { $err = "{$vk}: {$e}"; break; }
                        $fp[$vk] = $f;
                    }

                    if ($err !== null) {
                        $status = 'FAIL'; $why = $err;
                    } elseif ($kind === 'none') {
                        $status = 'OK'; $why = 'renders (period-independent)';
                    } elseif ($kind !== 'none' && ($fp['ytd_prev'] ?? null) === 'zero' && ($fp['ytd_last'] ?? null) === 'zero') {
                        $status = 'SKIP'; $why = 'renders, but every figure is 0 (no data for this page)';
                    } elseif (!$monthHasData) {
                        $status = 'SKIP'; $why = 'no ledger entries in ' . $m->format('M Y');
                    } elseif ($fp['ytd_prev'] === $fp['ytd_last']) {
                        $status = 'FAIL'; $why = 'YTD ' . $m1->format('M') . ' = YTD ' . $m->format('M') . ' (ignores the selected month)';
                    } elseif ($kind === 'flow' && (int) $m->format('n') > 1 && $fp['month_last'] === $fp['ytd_last']) {
                        $status = 'FAIL'; $why = 'month ' . $m->format('M') . ' = YTD ' . $m->format('M') . ' (ignores the period type)';
                    } else {
                        $status = 'OK'; $why = $kind === 'as_at' ? 'balances follow the period end' : 'figures follow the filter';
                    }
                    $status === 'OK' ? $ok++ : ($status === 'FAIL' ? $fail++ : $skip++);
                    $line = sprintf('%-4s %-16s %-20s %-6s %6.1fs  %s', $status, $tenant->slug, $label, $kind, $ms / 1000, $why);
                    $lines[] = $line;
                    $this->line($line);
                }
            }
        } finally {
            CacheFreshness::force(false);
            $lock->release();
        }

        $summary = sprintf('[%s] filter check: %d OK, %d FAILED, %d skipped (no data) · %d min',
            date('Y-m-d H:i'), $ok, $fail, $skip, (int) round((microtime(true) - $t0) / 60));
        @file_put_contents(storage_path('logs/filter-check.log'),
            $summary . PHP_EOL . implode(PHP_EOL, $lines) . PHP_EOL . PHP_EOL, FILE_APPEND | LOCK_EX);
        Cache::forever('bms:filter-check:last', ['summary' => $summary, 'lines' => $lines]);
        $fail > 0 ? $this->error($summary) : $this->info($summary);
        return $fail > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Run one page for one filter selection and fingerprint the figures it
     * hands to its view. @return array{0:?string,1:?string,2:float} [fingerprint, error, ms]
     */
    private function probe(Tenant $tenant, ?User $user, array $page, array $query): array
    {
        $t0 = microtime(true);
        CacheFreshness::reset();
        try {
            $req = Request::create('/t/' . $tenant->slug . '/' . $page['label'], 'GET', array_merge((array) ($page['query'] ?? []), $query));
            app()->instance('request', $req);
            try { $s = app('session')->driver(); $s->start(); $req->setLaravelSession($s); } catch (\Throwable $e) {}
            try { Auth::forgetGuards(); if ($user) Auth::login($user); } catch (\Throwable $e) {}
            CacheFreshness::force(true);
            $resp = app()->call([app((string) $page['controller']), (string) ($page['action'] ?? 'index')]);
            $ms = (microtime(true) - $t0) * 1000;

            if ($resp instanceof \Illuminate\Http\RedirectResponse) return ['redirect', null, $ms];
            if (!$resp instanceof \Illuminate\View\View) return [null, 'unexpected response ' . get_class($resp), $ms];
            $data = $resp->getData();
            foreach (['error', 'apError', 'arError'] as $k) {
                if (!empty($data[$k]) && is_string($data[$k])) return [null, 'page error: ' . mb_substr($data[$k], 0, 120), $ms];
            }
            $nums = [];
            $walk = function ($v) use (&$walk, &$nums) {
                if (is_int($v) || is_float($v)) { $nums[] = round((float) $v, 2); return; }
                if (is_array($v)) { foreach ($v as $x) $walk($x); return; }
                if (is_object($v) && method_exists($v, 'toArray')) { $walk($v->toArray()); }
            };
            foreach ($data as $k => $v) {
                if (in_array($k, ['period', 'year', 'month', 'monthFilter', 'periodType'], true)) continue;   // the inputs, not the figures
                $walk($v);
            }
            if ($nums === []) return [null, 'no figures on the page', $ms];
            if (array_filter($nums, fn ($n) => $n != 0.0) === []) return ['zero', null, $ms];   // renders, but every figure is 0
            return [md5(json_encode($nums)), null, $ms];
        } catch (\Throwable $e) {
            return [null, get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 140), (microtime(true) - $t0) * 1000];
        } finally {
            CacheFreshness::force(false);
        }
    }

    /** Whether the tenant's ledger copy has entries in month $m (else the reaction test is moot). */
    private function monthHasEntries(int $tenantId, \DateTimeImmutable $m): bool
    {
        try {
            $from = $m->format('Y-m-01'); $to = $m->format('Y-m-t');
            $n = ea_tdb()->table('wh_fact_gl_line')->where('tenant_id', $tenantId)
                ->whereBetween('gl_date', [$from, $to])->limit(1)->count();
            if ($n > 0) return true;
            // No warehouse copy for this tenant: assume data exists (test, don't skip).
            return !ea_tdb()->table('wh_fact_gl_line')->where('tenant_id', $tenantId)->limit(1)->exists();
        } catch (\Throwable $e) {
            return true;
        }
    }
}
