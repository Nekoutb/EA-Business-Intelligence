<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Support\DataFreshness;
use Illuminate\Console\Command;

/**
 * Prepare the figures for every month of the current year before anyone asks:
 * every report page each tenant can see, for "YTD to end of month M" and
 * "month M alone", January up to the last closed month (newest first).
 *
 * Pages are only listed; bms:refresh-stale calculates and saves them in the
 * background, after any page a user is waiting for. Results are kept 14 days
 * and refreshed every 6 hours once opened, so a filter change shows saved
 * figures instead of a calculation. Runs on the 1st of each month (the new
 * closed month) and can be run by hand.
 */
final class PreparePeriods extends Command
{
    protected $signature = 'bms:prepare
                            {--tenant= : Only this tenant slug}
                            {--months= : Only the last N closed months (default: the whole year)}';

    protected $description = 'List every report page × month of the year for background calculation';

    public function handle(): int
    {
        $last  = (new \DateTimeImmutable('first day of this month'))->modify('-1 month');
        $first = $last->modify('first day of January');
        if (($n = (int) $this->option('months')) > 0) {
            $cand = $last->modify('-' . ($n - 1) . ' months');
            if ($cand > $first) $first = $cand;
        }

        $q = Tenant::real();
        if (defined(Tenant::class . '::STATUS_SUSPENDED')) $q->where('status', '!=', Tenant::STATUS_SUSPENDED);
        if (($only = trim((string) $this->option('tenant'))) !== '') $q->where('slug', $only);
        $tenants = $q->orderBy('id')->get();

        $listed = 0;
        // Newest month first across all tenants, so the months people look at
        // most are ready first.
        for ($m = $last; $m >= $first; $m = $m->modify('-1 month')) {
            foreach ($tenants as $tenant) {
                foreach ((array) config('warm.pages', []) as $page) {
                    if (($page['query']['period'] ?? 'ytd') !== 'ytd') continue;  // dashboard-mtd / -month: same page as 'dashboard'
                    $kind = (string) ($page['period'] ?? 'flow');
                    if ($kind === 'none') continue;                                 // same figures whatever the filter
                    $module = $page['module'] ?? null;
                    if ($module !== null && !$tenant->moduleEnabled($module)) continue;

                    $base = array_diff_key((array) ($page['query'] ?? []), ['period' => 1]);
                    $types = $kind === 'flow' ? ['ytd', 'month'] : ['ytd'];
                    foreach ($types as $type) {
                        $query = $base + ['period' => $type, 'year' => (int) $m->format('Y'), 'month' => (int) $m->format('n')];
                        if (DataFreshness::enqueue((int) $tenant->id, (string) $page['label'], $query, true)) $listed++;
                    }
                }
            }
        }

        $this->info(sprintf('[%s] listed %d page × month combinations (%s → %s) for background calculation.',
            date('Y-m-d H:i'), $listed, $first->format('M Y'), $last->format('M Y')));
        return self::SUCCESS;
    }
}
