<?php

namespace App\Http\Controllers;

use App\Odoo\OdooFactory;
use App\Services\ProfitLossService;
use Illuminate\Http\Request;

class ProfitLossController extends Controller
{
    public function index(Request $request)
    {
        // Profitability shares this already-cached route (its own
        // /profitability route 404s behind the host's stale route cache).
        // The ?view=profitability switch delegates to ProfitabilityController.
        if (strtolower((string) $request->query('view')) === 'profitability') {
            return app(ProfitabilityController::class)->index($request);
        }

        $today  = new \DateTimeImmutable();
        $period = [
            'type'  => $request->query('period', 'ytd'),
            'year'  => (int) $request->query('year',  $today->format('Y')),
            'month' => (int) $request->query('month', $today->format('m')),
        ];
        [,, $label] = ea_resolve_period($today, $period);

        $data = null; $error = null;
        try {
            $data = ea_cached('pl_' . md5(json_encode($period)), function () use ($period) {
                return (new ProfitLossService(OdooFactory::fromConfig()))->analyze(null, $period);
            });
        } catch (\Throwable $e) { $error = $e->getMessage(); }

        // Hover drill-down: largest journal lines making up 85% of a cell.
        // Served on this route (?drill=1) because new routes don't load
        // behind the host's route cache.
        if ($request->query('drill')) {
            return $this->drill($request);
        }

        $stmt = null; $stmtError = null;
        $year = $period['year'];
        try {
            $stmt = ea_cached('pl_stmt_v1_' . $year, function () use ($year) {
                $budget = null;
                try {
                    $tid = (int) (optional(tenant())->id ?? 0);
                    if ($tid > 0) $budget = app(\App\Services\BudgetService::class)->load($tid, $year);
                } catch (\Throwable $e) { $budget = null; }
                return (new ProfitLossService(OdooFactory::fromConfig()))->statement($year, null, $budget);
            });
        } catch (\Throwable $e) {
            $stmtError = $e->getMessage() === 'BMS_PAGE_DEFERRED'
                ? 'The statement for ' . $year . ' is being prepared in the background. Reload in a couple of minutes.'
                : $e->getMessage();
        }

        return view('profit-loss', [
            'stmt' => $stmt, 'stmtError' => $stmtError,
            'data' => $data, 'error' => $error,
            'active' => 'pl',   'aiPage' => 'pl',
            'period' => $period, 'periodLabel' => $label,
        ]);
    }

    private function drill(Request $request)
    {
        $from = (string) $request->query('from', '');
        $to   = (string) $request->query('to', '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            return response()->json(['error' => 'Bad dates'], 422);
        }
        $ids = array_slice(array_values(array_filter(array_map('intval', explode(',', (string) $request->query('acc', ''))))), 0, 500);
        $credit = $request->query('side') === 'credit';
        $key = 'pl_drill_' . md5(implode(',', $ids) . "|$from|$to|" . (int) $credit);
        try {
            $full = ea_cache_prefix() . $key;
            $res = ea_cache()->get($full);
            if (!is_array($res)) {
                $res = (new ProfitLossService(OdooFactory::fromConfig()))->topTransactions($ids, $from, $to, $credit);
                ea_cache()->put($full, $res, 3600);
            }
            return response()->json($res);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Could not load transactions'], 500);
        }
    }
}
