<?php
declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Refresh what is out of date, when someone looks at it.
 *
 *  1. The warehouse sync calls markChanged() when a tenant's Odoo data really
 *     changed (a completed pass that found newer records).
 *  2. ea_cached() calls check() on every cache hit. A result computed before
 *     the change is still served at once (no inline recompute, no 524), the
 *     page is flagged stale for the topbar banner, and the page + period the
 *     user is looking at is put on a small refresh list.
 *  3. bms:refresh-stale (every minute) recomputes the listed pages.
 *
 * This covers any period a user picks (October, a past year…) without the
 * sweep having to know about it, and never clears a cache.
 */
final class DataFreshness
{
    private const QUEUE     = 'bms:refresh:queue';
    private const QUEUE_CAP = 3000;

    /** @var array<int,?int> per-request memo of tenant => changed-at */
    private static array $changedMemo = [];
    private static ?int $staleSince = null;
    private static bool $queued = false;
    private static bool $tried = false;

    public static function markChanged(int $tenantId): void
    {
        Cache::forever(self::changedKey($tenantId), time());
        unset(self::$changedMemo[$tenantId]);
    }

    public static function changedAt(?int $tenantId): ?int
    {
        if (!$tenantId) return null;
        if (!array_key_exists($tenantId, self::$changedMemo)) {
            try {
                $v = Cache::get(self::changedKey($tenantId));
                self::$changedMemo[$tenantId] = $v ? (int) $v : null;
            } catch (\Throwable $e) {
                self::$changedMemo[$tenantId] = null;
            }
        }
        return self::$changedMemo[$tenantId];
    }

    // ── Pages people open, recalculated every 6 hours (bms:refresh-saved) ──

    private const VIEWED = 'bms:viewed:pages';
    private static bool $remembered = false;

    /** Note that this page + filter was opened, so the 6-hourly refresh keeps it current. */
    public static function rememberView(int $tenantId): void
    {
        if (self::$remembered) return;
        self::$remembered = true;
        try {
            $page = self::currentPage();
            if ($page === null) return;
            $query = array_map(fn ($v) => is_string($v) && ctype_digit($v) ? (int) $v : $v, $page[1]);
            ksort($query);
            $key = $tenantId . '|' . $page[0] . '|' . md5(json_encode($query));
            $seen = (array) Cache::get(self::VIEWED, []);
            if (isset($seen[$key]) && $seen[$key]['seen'] > time() - 3600) return;   // written at most hourly
            Cache::lock(self::VIEWED . ':lock', 5)->block(3, function () use ($key, $tenantId, $page, $query) {
                $seen = (array) Cache::get(self::VIEWED, []);
                $seen[$key] = ['tenant_id' => $tenantId, 'label' => $page[0], 'query' => $query, 'seen' => time()];
                Cache::forever(self::VIEWED, $seen);
            });
        } catch (\Throwable $e) { /* never break a page view */ }
    }

    /** @return array<string,array> pages opened in the last $days days (older ones are dropped). */
    public static function viewedPages(int $days = 14): array
    {
        return (array) Cache::lock(self::VIEWED . ':lock', 5)->block(3, function () use ($days) {
            $seen = array_filter((array) Cache::get(self::VIEWED, []), fn ($v) => ($v['seen'] ?? 0) > time() - $days * 86400);
            Cache::forever(self::VIEWED, $seen);
            return $seen;
        });
    }

    /** Called by ea_cached() on a cache hit with the entry's computed-at time. */
    public static function check(int $computedAt, int $ttl = 0): void
    {
        $tid = optional(tenant())->id;
        if ($tid) self::rememberView((int) $tid);
        // Older than the normal lifetime: serve it, refresh it in the background.
        if ($ttl > 0 && $tid && time() - $computedAt > $ttl && !self::$tried) {
            self::$tried = true;
            self::$queued = self::enqueueCurrentRequest((int) $tid);
        }
        $changed = self::changedAt($tid);
        if ($changed === null || $computedAt >= $changed) return;

        self::$staleSince = max(self::$staleSince ?? 0, $changed);
        if (!self::$tried) {
            self::$tried = true;
            self::$queued = self::enqueueCurrentRequest((int) $tid);
        }
    }

    /** When the data behind this page changed, if the page shows older figures. */
    public static function staleSince(): ?int
    {
        return self::$staleSince;
    }

    /** Whether this page was put on the refresh list. */
    public static function queued(): bool
    {
        return self::$queued;
    }

    /**
     * Resolve the current request to a warm.php page and list it with the
     * period the user is looking at (RememberPeriod has already merged the
     * session's filter into the request).
     */
    private static function enqueueCurrentRequest(int $tenantId): bool
    {
        $page = self::currentPage();
        return $page !== null && self::enqueue($tenantId, $page[0], $page[1]);
    }

    /**
     * The warm.php page (label) and filter the current web request shows,
     * or null when it is not a warmed report page.
     *
     * @return array{0:string,1:array}|null
     */
    public static function currentPage(): ?array
    {
        try {
            $req = request();
            if (!$req->isMethod('GET') || !($route = $req->route())) return false;
            $action = (string) $route->getActionName();
            [$class, $method] = array_pad(explode('@', $action, 2), 2, 'index');
            $view = (string) $req->query('view', '');

            $label = null;
            foreach ((array) config('warm.pages', []) as $p) {
                if (($p['controller'] ?? '') !== $class) continue;
                if ((string) ($p['action'] ?? 'index') !== $method) continue;
                if ((string) ($p['query']['view'] ?? '') !== $view) continue;
                $label = (string) $p['label'];
                break;
            }
            // Pages whose route uses another controller than warm.php's entry
            // (profitability, reports, procurement dashboard): match the URL
            // segment after /t/{tenant}/ to the label instead.
            if ($label === null) {
                $seg = (string) (explode('/', trim((string) preg_replace('#^t/[^/]+/?#', '', trim($req->path(), '/')), '/'))[0] ?? '');
                $seg = ['procurement-dashboard' => 'procurement-dash', '' => 'dashboard'][$seg] ?? $seg;
                foreach ((array) config('warm.pages', []) as $p) {
                    if (($p['label'] ?? '') === $seg) { $label = $seg; break; }
                }
            }
            if ($label === null) return null;

            $query = array_filter(
                $req->only(['period', 'year', 'month', 'view', 'from', 'to', 'g']),
                fn ($v) => $v !== null && $v !== '' && !is_array($v)
            );
            return [$label, $query];
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ── Never compute a slow page inside a web request ────────────────────

    /** A page whose last background compute took longer is deferred on a cache miss. */
    private const SLOW_MS = 40000;
    private static ?array $deferred = null;

    /** Remember how long a page took to compute (written by the warm / refresh workers). */
    public static function recordCost(int $tenantId, string $label, float $ms): void
    {
        try { Cache::put("bms:pagecost:t{$tenantId}:{$label}", (int) $ms, 86400 * 14); } catch (\Throwable $e) {}
    }

    /**
     * Called by ea_cached() on a cache MISS in a web request. When the page
     * is known to be slow (or a previous miss on it was already deferred),
     * list it for bms:refresh-stale and return true: the caller then throws
     * instead of computing, and DeferSlowPages answers "preparing".
     */
    public static function shouldDefer(): bool
    {
        if (self::$deferred !== null) return true;
        $tid = optional(tenant())->id;
        if (!$tid || !($page = self::currentPage())) return false;
        $cost = (int) Cache::get("bms:pagecost:t{$tid}:{$page[0]}", 0);
        self::rememberView((int) $tid);
        // Switched off by default (owner's decision, 01/12/2026): pages are
        // prepared ahead (bms:prepare, bms:refresh-saved) and a miss is
        // calculated in the request instead of showing a waiting page.
        if (!config('bi.defer_slow_pages', false)) return false;
        if ($cost < self::SLOW_MS) return false;
        // The refresh list is full: answering "preparing" would promise a
        // calculation nobody will do. Calculate it now instead.
        if (!self::enqueue((int) $tid, $page[0], $page[1])) return false;
        self::$deferred = ['label' => $page[0], 'query' => $page[1], 'cost_ms' => $cost];
        return true;
    }

    /** @return array{label:string,query:array,cost_ms:int}|null */
    public static function deferred(): ?array
    {
        return self::$deferred;
    }

    /**
     * List a page + filter for recalculation. $background items (preparing
     * months ahead, the 6-hourly refresh) wait behind pages someone opened.
     */
    public static function enqueue(int $tenantId, string $label, array $query, bool $background = false): bool
    {
        // "9" (from a URL) and 9 (from the warm worker) are the same filter.
        $query = array_map(fn ($v) => is_string($v) && ctype_digit($v) ? (int) $v : $v, $query);
        ksort($query);
        $key = $tenantId . '|' . $label . '|' . md5(json_encode($query));
        return (bool) Cache::lock(self::QUEUE . ':lock', 5)->block(3, function () use ($key, $tenantId, $label, $query, $background) {
            $q = (array) Cache::get(self::QUEUE, []);
            if (isset($q[$key])) {                        // already listed or running
                if (!$background && !empty($q[$key]['bg'])) {   // someone is now looking: move it forward
                    $q[$key]['bg'] = false; $q[$key]['at'] = time();
                    Cache::forever(self::QUEUE, $q);
                }
                return true;
            }
            if (count($q) >= self::QUEUE_CAP) {
                // Full. A page someone is waiting for takes the place of the
                // newest background item (months prepared ahead, 6-hourly
                // refresh) that has not started; background items just wait
                // for the next round.
                if ($background) return false;
                $evict = null;
                foreach ($q as $k => $item) {
                    if (empty($item['bg']) || $item['started'] !== null) continue;
                    if ($evict === null || $item['at'] > $q[$evict]['at']) $evict = $k;
                }
                if ($evict === null) return false;
                unset($q[$evict]);
            }
            $q[$key] = ['key' => $key, 'tenant_id' => $tenantId, 'label' => $label,
                        'query' => $query, 'at' => time(), 'started' => null, 'bg' => $background];
            Cache::forever(self::QUEUE, $q);
            return true;
        });
    }

    /**
     * Oldest listed page not already being refreshed; marked as started so a
     * view arriving meanwhile does not list it twice. A start older than
     * 30 minutes is treated as a crashed run and handed out again.
     */
    public static function take(): ?array
    {
        return Cache::lock(self::QUEUE . ':lock', 5)->block(3, function () {
            $q = (array) Cache::get(self::QUEUE, []);
            $pick = null;
            foreach ($q as $k => $item) {
                if ($item['started'] !== null && $item['started'] > time() - 1800) continue;
                if ($pick === null) { $pick = $k; continue; }
                $a = [!empty($item['bg']) ? 1 : 0, $item['at']];
                $b = [!empty($q[$pick]['bg']) ? 1 : 0, $q[$pick]['at']];
                if ($a < $b) $pick = $k;                  // pages people opened first, then oldest
            }
            if ($pick === null) return null;
            $q[$pick]['started'] = time();
            Cache::forever(self::QUEUE, $q);
            return $q[$pick];
        });
    }

    public static function finish(string $key): void
    {
        Cache::lock(self::QUEUE . ':lock', 5)->block(3, function () use ($key) {
            $q = (array) Cache::get(self::QUEUE, []);
            unset($q[$key]);
            Cache::forever(self::QUEUE, $q);
        });
    }

    /** @return array<string,array> the current refresh list (ops / tests). */
    public static function pending(): array
    {
        return (array) Cache::get(self::QUEUE, []);
    }

    private static function changedKey(int $tenantId): string
    {
        return "bms:datachanged:t{$tenantId}";
    }
}
