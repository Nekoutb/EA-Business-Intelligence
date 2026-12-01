<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\DataFreshness;
use Illuminate\Console\Command;

/**
 * Every 6 hours: put every page + filter that someone opened in the last
 * 14 days on the refresh list, so bms:refresh-stale recalculates and saves it
 * again. Saved results are therefore never more than about 6 hours old,
 * whether or not anyone opens them in between. (The default periods are
 * already recalculated continuously by bms:warm.)
 */
final class RefreshSavedPages extends Command
{
    protected $signature = 'bms:refresh-saved {--days=14 : Pages opened within this many days}';

    protected $description = 'List every recently opened page + filter for recalculation (6-hourly)';

    public function handle(): int
    {
        $n = 0;
        foreach (DataFreshness::viewedPages(max(1, (int) $this->option('days'))) as $p) {
            if (DataFreshness::enqueue((int) $p['tenant_id'], (string) $p['label'], (array) $p['query'], true)) $n++;
        }
        $this->info(sprintf('[%s] listed %d saved page(s) for recalculation.', date('Y-m-d H:i'), $n));
        return self::SUCCESS;
    }
}
