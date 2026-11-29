<?php

namespace App\Http\Controllers;

use App\Odoo\OdooFactory;
use App\Services\ReceivablesService;
use App\Services\RevenueService;
use Illuminate\Http\Request;

class ReceivablesController extends Controller
{
    public function index(Request $request)
    {
        // Receivables is YTD-only by product decision (snapshot data —
        // MTD/Month/YoY are not meaningful for AR). The master sidebar
        // filter is locked to YTD on this page (see view's
        // @section('mfilter-frozen', 'mtd,month,yoy')); the year is
        // honoured so users can review prior-year snapshots.
        $today = new \DateTimeImmutable();
        $year  = (int) $request->query('year', (int) $today->format('Y'));
        // Anchor "as_of" at year-end for past years, otherwise today.
        $asOf  = $year < (int) $today->format('Y')
            ? new \DateTimeImmutable(sprintf('%04d-12-31', $year))
            : $today;
        // The month picked with YTD sets the date (YTD September → AR at
        // 30/09). The default (current month) keeps today.
        $selMonth = (int) $request->query('month', (int) $today->format('m'));
        $monthEnd = ea_resolve_period($today, ['type' => 'ytd', 'year' => $year, 'month' => $selMonth])[1];
        if ($monthEnd < $asOf) $asOf = $monthEnd;
        $pastAsOf = $asOf->format('Y-m-d') < $today->format('Y-m-d');

        $period = ['type' => 'ytd', 'year' => $year, 'month' => (int) $today->format('m')];
        $periodLabel = $pastAsOf ? 'As at ' . $asOf->format('d/m/Y') : 'YTD ' . $year;

        $cacheKey = 'ar_' . md5(json_encode(['y' => $year])) . ($pastAsOf ? '_' . $asOf->format('Ymd') : '');
        $data = null; $error = null;
        try {
            $data = ea_cached($cacheKey, function () use ($asOf, $year, $pastAsOf) {
                $c = OdooFactory::fromConfig();
                $s = (string) config_env('REVENUE_SOURCE', 'invoice');
                $r = (new RevenueService($c, $s))->analyze(null, ['type' => 'ytd', 'year' => $year, 'month' => (int) $asOf->format('n')]);
                return (new ReceivablesService($c))->analyze(
                    (float) ($r['current']['total'] ?? 0),
                    (int)   ($r['period']['days']  ?? 1),
                    (string)($r['currency']         ?? 'USD'),
                    $pastAsOf ? $asOf->setTime(0, 0, 0) : null,
                );
            });
        } catch (\Throwable $e) { $error = $e->getMessage(); }

        // Logistics sector: open AR split into commission fees vs débours,
        // aged from the billing date, from the invoice warehouse.
        $logistics = null;
        $tenantId  = (int) (optional(app(\App\Tenancy\TenantContext::class)->has() ? app(\App\Tenancy\TenantContext::class)->tenant() : null)->id ?? 0);
        if (\App\Services\LogisticsOpsService::available($tenantId)) {
            $logistics = ea_cached('logi_ar_v1_' . $asOf->format('Y-m-d'),
                fn () => (new \App\Services\LogisticsOpsService($tenantId))->receivables($asOf));
        }

        return view('receivables', [
            'logistics'   => $logistics,
            'data'        => $data,
            'error'       => $error,
            'active'      => 'receivables',
            'aiPage'      => 'receivables',
            'period'      => $period,
            'periodLabel' => $periodLabel,
            'year'        => $year,
        ]);
    }
}
