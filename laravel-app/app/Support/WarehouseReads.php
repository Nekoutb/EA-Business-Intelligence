<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Switches and bookkeeping for reading report data from the warehouse
 * instead of live Odoo (App\Odoo\WarehouseOdooClient).
 *
 * config bi.warehouse_reads:
 *   mode   off | shadow | on   (env BMS_WAREHOUSE_READS, default off)
 *   pages  config/warm.php labels the mode applies to
 *          (env BMS_WAREHOUSE_READ_PAGES; "*" = every page)
 *
 * The page is the warm.php label of what is being computed: set explicitly
 * by the background workers (WarmPages::warmPage), resolved from the route
 * for a web request.
 */
final class WarehouseReads
{
    private static ?string $page = null;

    /** @var array<string, array{warehouse:int, live:int, error:int, mismatch:int, ms:float, reasons:array<string,int>}> */
    private static array $stats = [];

    public static function setPage(?string $label): void
    {
        self::$page = $label;
    }

    public static function page(): ?string
    {
        if (self::$page !== null) return self::$page;
        if (app()->runningInConsole()) return null;
        $p = DataFreshness::currentPage();
        return $p[0] ?? null;
    }

    public static function mode(): string
    {
        $m = strtolower((string) config('bi.warehouse_reads.mode', 'off'));
        return in_array($m, ['on', 'shadow'], true) ? $m : 'off';
    }

    /** Mode for the page being computed now ('off' when it is not listed). */
    public static function modeFor(?string $page): string
    {
        $mode = self::mode();
        if ($mode === 'off' || $page === null) return 'off';
        $pages = (array) config('bi.warehouse_reads.pages', []);
        return in_array('*', $pages, true) || in_array($page, $pages, true) ? $mode : 'off';
    }

    public static function note(string $page, string $model, string $method, string $how, ?string $reason, float $ms = 0.0): void
    {
        $s = &self::$stats[$page];
        $s ??= ['warehouse' => 0, 'live' => 0, 'error' => 0, 'mismatch' => 0, 'ms' => 0.0, 'reasons' => []];
        $s[$how] = ($s[$how] ?? 0) + 1;
        $s['ms'] += $ms;
        if ($reason !== null) {
            $k = "{$model}.{$method}: {$reason}";
            $s['reasons'][$k] = ($s['reasons'][$k] ?? 0) + 1;
        }
        if ($how === 'error') {
            \Illuminate\Support\Facades\Log::warning('warehouse read failed; used live Odoo', compact('page', 'model', 'method', 'reason'));
        }
    }

    /** @return array<string, array> stats per page since the last reset */
    public static function stats(): array
    {
        return self::$stats;
    }

    public static function resetStats(): void
    {
        self::$stats = [];
    }

    // ── Shadow comparison ───────────────────────────────────────────────

    /**
     * Compare a warehouse answer with live Odoo's and log the outcome.
     * Numbers must agree within 0.01 (Odoo rounds to the currency, the
     * warehouse stores 2 decimals); many2one values are compared by id
     * (display names are reported but do not count as a mismatch).
     */
    public static function compare(string $page, int $tenantId, string $model, string $method, array $args,
                                   mixed $local, mixed $remote, float $msLocal, float $msLive): void
    {
        $diffs = self::diff($method, $local, $remote, $args);
        $ok = $diffs === [];
        self::note($page, $model, $method, $ok ? 'warehouse' : 'mismatch', $ok ? null : 'differs from Odoo', $msLocal);
        $line = json_encode([
            'ts' => date('c'), 'tenant' => $tenantId, 'page' => $page, 'model' => $model, 'method' => $method,
            'ok' => $ok, 'ms_wh' => (int) $msLocal, 'ms_live' => (int) $msLive,
            'args' => self::trimArgs($args), 'diffs' => array_slice($diffs, 0, 10), 'n_diffs' => count($diffs),
        ], JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        @file_put_contents(self::shadowLog(), $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    public static function shadowLog(): string
    {
        $p = storage_path('logs/warehouse-shadow.log');
        if (is_file($p) ? is_writable($p) : is_writable(dirname($p))) return $p;
        return rtrim(sys_get_temp_dir(), '/\\') . '/bms-warehouse-shadow.log';
    }

    /** @return list<string> human-readable differences, empty when equal */
    public static function diff(string $method, mixed $a, mixed $b, array $args = []): array
    {
        if ($method === 'search_count') {
            return (int) $a === (int) $b ? [] : ["count warehouse={$a} odoo={$b}"];
        }
        $a = is_array($a) ? array_values($a) : [];
        $b = is_array($b) ? array_values($b) : [];

        if ($method === 'read_group') {
            $gb = $args['groupby'] ?? [];
            $gb = is_string($gb) ? [$gb] : array_values((array) $gb);
            $key = function (array $r) use ($gb) {
                $k = [];
                foreach ($gb as $g) {
                    $v = $r[$g] ?? false;
                    if (is_array($v)) $v = $v[0] ?? null;
                    if (str_contains((string) $g, ':') || in_array($g, ['date', 'invoice_date'], true)) {
                        $v = $r['__range'][$g]['from'] ?? $r['__range'][explode(':', (string) $g)[0]]['from'] ?? $v;
                    }
                    $k[] = is_bool($v) ? ($v ? 'T' : 'F') : (string) $v;
                }
                return implode('|', $k);
            };
        } else {
            $key = fn (array $r) => (string) ($r['id'] ?? '');
        }

        $ia = []; foreach ($a as $r) if (is_array($r)) $ia[$key($r)] = $r;
        $ib = []; foreach ($b as $r) if (is_array($r)) $ib[$key($r)] = $r;
        $out = [];
        foreach (array_diff_key($ib, $ia) as $k => $r) $out[] = "missing in warehouse: {$k}";
        foreach (array_diff_key($ia, $ib) as $k => $r) $out[] = "extra in warehouse: {$k}";
        // Odoo may omit empty groups; a warehouse group of zeros is not a
        // difference if Odoo has no such group and every number is 0.
        $out = array_values(array_filter($out, function ($d) use ($ia) {
            if (!str_starts_with($d, 'extra in warehouse: ')) return true;
            $r = $ia[substr($d, 20)] ?? [];
            foreach ($r as $k => $v) if (is_float($v) && abs($v) >= 0.01) return true;
            return false;
        }));
        if ($method === 'search_read' && !empty($args['options']['order']) && array_keys($ia) !== array_keys($ib) && $out === []) {
            $out[] = 'same rows, different order';
        }
        foreach (array_intersect_key($ia, $ib) as $k => $ra) {
            $rb = $ib[$k];
            foreach ($ra as $f => $va) {
                if (str_starts_with((string) $f, '__')) continue;
                if (!array_key_exists($f, $rb)) continue;
                $vb = $rb[$f];
                if (is_float($va) || is_int($va) || is_float($vb) || is_int($vb)) {
                    if (is_numeric($va) || is_numeric($vb) || is_bool($va) || is_bool($vb)) {
                        if (abs((float) $va - (float) $vb) >= 0.01) $out[] = "{$k}.{$f}: warehouse={$va} odoo=" . json_encode($vb);
                        continue;
                    }
                }
                if (is_array($va) || is_array($vb)) {
                    $ida = is_array($va) ? ($va[0] ?? null) : $va;
                    $idb = is_array($vb) ? ($vb[0] ?? null) : $vb;
                    if ($ida != $idb) $out[] = "{$k}.{$f}: warehouse=" . json_encode($va) . ' odoo=' . json_encode($vb);
                    continue;
                }
                if ((string) ($va === false ? '' : $va) !== (string) ($vb === false ? '' : $vb)) {
                    // Labels of date groups are locale-formatted by Odoo.
                    if (str_contains((string) $f, ':')) continue;
                    $out[] = "{$k}.{$f}: warehouse=" . json_encode($va) . ' odoo=' . json_encode($vb);
                }
            }
        }
        return $out;
    }

    private static function trimArgs(array $args): array
    {
        array_walk_recursive($args, function (&$v) {
            if (is_string($v) && strlen($v) > 80) $v = substr($v, 0, 80) . '…';
        });
        foreach (['ids'] as $k) {
            if (isset($args[$k]) && is_array($args[$k]) && count($args[$k]) > 10) {
                $args[$k] = array_slice($args[$k], 0, 10) + ['…' => count($args[$k])];
            }
        }
        return $args;
    }
}
