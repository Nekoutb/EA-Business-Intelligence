<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Background page-warmer (bms:warm)
    |--------------------------------------------------------------------------
    |
    | The async-data architecture: a worker sweeps every Odoo-heavy page for
    | every real tenant, recomputing each page's datasets from the CLI (where
    | Cloudflare's ~100s ceiling does not apply) and storing them in the
    | shared cache with a computed-at timestamp. Web requests then only ever
    | READ the cache — pages render in ~1–3s regardless of tenant size — and
    | the topbar shows "Data as of HH:MM" from the envelope timestamp.
    |
    | Scheduled every 3 minutes (routes/console.php). A sweep that takes
    | longer than the interval simply causes the next tick to skip (lock), so
    | freshness degrades gracefully to "as fast as the data can be computed".
    |
    | Each entry: label (metrics/log name), module (tenant module key that
    | gates the page — the worker skips pages whose module is disabled for a
    | tenant), controller (its index() is invoked exactly like a web hit),
    | query (request parameters — how Option-B hosted views are selected).
    | Order = priority: put the pages people actually open first.
    */

    'enabled' => (bool) env('BMS_WARM_ENABLED', true),

    /*
    | Efficiency step 5 — when pages are rebuilt.
    |
    |   after_sync  (default) each page of a client is rebuilt once, right
    |               after a warehouse sync that found new data for that
    |               client, as jobs on the "warm" queue run by `workers`
    |               workers in parallel; plus one full rebuild a day
    |               (00:20 Douala) so date-based filters roll over.
    |   loop        the old behaviour: bms:warm sweeps every page of every
    |               client, one after another, all day.
    |
    | BMS_WARM_MODE=loop switches back without a deploy of code.
    */
    'mode'    => env('BMS_WARM_MODE', 'after_sync'),
    'queue'   => env('BMS_WARM_QUEUE', 'warm'),
    'workers' => max(1, min(8, (int) env('BMS_WARM_WORKERS', 2))),

    'pages' => [
        ['period' => 'flow', 'label' => 'dashboard',         'module' => 'dashboard',             'controller' => \App\Http\Controllers\DashboardController::class,               'query' => ['period' => 'ytd']],
        ['period' => 'flow', 'label' => 'dashboard-mtd',     'module' => 'dashboard',             'controller' => \App\Http\Controllers\DashboardController::class,               'query' => ['period' => 'mtd']],
        // The master filter is remembered per user (RememberPeriod session)
        // and re-applied on landing — so the current-month variant must be
        // warm too, or a user whose filter says "Month" lands on a cold
        // variant and eats the full inline rebuild (the 524 class).
        ['period' => 'flow', 'label' => 'dashboard-month',   'module' => 'dashboard',             'controller' => \App\Http\Controllers\DashboardController::class,               'query' => ['period' => 'month']],
        ['period' => 'none', 'label' => 'treasury',          'module' => 'treasury',              'controller' => \App\Http\Controllers\TreasuryController::class,                'query' => []],
        ['period' => 'flow', 'label' => 'revenue',           'module' => 'revenue',               'controller' => \App\Http\Controllers\RevenueController::class,                 'query' => []],
        ['period' => 'as_at', 'label' => 'receivables',       'module' => 'receivables',           'controller' => \App\Http\Controllers\ReceivablesController::class,             'query' => []],
        ['period' => 'as_at', 'label' => 'payables',          'module' => 'payables',              'controller' => \App\Http\Controllers\PayablesController::class,                'query' => []],
        ['period' => 'flow', 'label' => 'profit-loss',       'module' => 'profit_loss',           'controller' => \App\Http\Controllers\ProfitLossController::class,              'query' => []],
        ['period' => 'flow', 'label' => 'profitability',     'module' => 'profitability',         'controller' => \App\Http\Controllers\ProfitLossController::class,              'query' => ['view' => 'profitability']],
        ['period' => 'flow', 'label' => 'billing',           'module' => 'billing',               'controller' => \App\Http\Controllers\BillingController::class,                 'query' => []],
        ['period' => 'flow', 'label' => 'operations',        'module' => 'operations',            'controller' => \App\Http\Controllers\OperationsController::class,              'query' => []],
        ['period' => 'flow', 'label' => 'logistics-dossiers','module' => 'logistics_dossiers',    'controller' => \App\Http\Controllers\LogisticsOpsController::class,            'query' => [], 'action' => 'dossiers'],
        ['period' => 'flow', 'label' => 'logistics-workflow','module' => 'logistics_workflow',    'controller' => \App\Http\Controllers\LogisticsOpsController::class,            'query' => [], 'action' => 'workflow'],
        ['period' => 'flow', 'label' => 'logistics-volumes', 'module' => 'logistics_volumes',     'controller' => \App\Http\Controllers\LogisticsOpsController::class,            'query' => [], 'action' => 'volumes'],
        ['period' => 'flow', 'label' => 'logistics-reports', 'module' => 'reports_logistics',     'controller' => \App\Http\Controllers\LogisticsOpsController::class,            'query' => [], 'action' => 'reports'],
        ['period' => 'flow', 'label' => 'logistics-oop',     'module' => 'logistics_oop',         'controller' => \App\Http\Controllers\LogisticsOpsController::class,            'query' => [], 'action' => 'oop'],
        ['period' => 'flow', 'label' => 'operations-tsa',    'module' => 'operations_tsa',        'controller' => \App\Http\Controllers\ScanningOpsController::class,             'query' => []],
        ['period' => 'none', 'label' => 'inventory',         'module' => 'inventory',             'controller' => \App\Http\Controllers\InventoryController::class,               'query' => []],
        ['period' => 'none', 'label' => 'reports',           'module' => 'reports',               'controller' => \App\Http\Controllers\InventoryController::class,               'query' => ['view' => 'reports']],
        ['period' => 'flow', 'label' => 'customer-insights', 'module' => 'customer_insights',     'controller' => \App\Http\Controllers\CustomerInsightsController::class,        'query' => []],
        ['period' => 'flow', 'label' => 'product-revenue',   'module' => 'product_revenue_tsd',   'controller' => \App\Http\Controllers\ProductRevenueTsdController::class,       'query' => []],
        ['period' => 'flow', 'label' => 'procurement',       'module' => 'procurement',           'controller' => \App\Http\Controllers\ProcurementController::class,             'query' => []],
        ['period' => 'as_at', 'label' => 'procurement-dash', 'module' => 'procurement_dashboard', 'controller' => \App\Http\Controllers\ProcurementController::class,             'query' => ['view' => 'dashboard']],
        ['period' => 'flow', 'label' => 'clearance-intel',   'module' => 'ci_overview',           'controller' => \App\Http\Controllers\ClearanceIntelController::class,          'query' => []],
        ['period' => 'none', 'label' => 'hr-productivity',   'module' => 'hr_productivity',       'controller' => \App\Http\Controllers\HrProductivityController::class,          'query' => []],
        ['period' => 'none', 'label' => 'fixed-assets',      'module' => 'fixed_assets',          'controller' => \App\Http\Controllers\FixedAssetsController::class,             'query' => []],
        ['period' => 'none', 'label' => 'working-capital',   'module' => 'working_capital',       'controller' => \App\Http\Controllers\WorkingCapitalController::class,          'query' => []],
        ['period' => 'none', 'label' => 'pl-forecast',       'module' => 'pl_forecast',           'controller' => \App\Http\Controllers\PLForecastController::class,              'query' => []],
        ['period' => 'flow', 'label' => 'trial-balance',     'module' => 'trial_balance',         'controller' => \App\Http\Controllers\TrialBalanceController::class,            'query' => []],
        ['period' => 'none', 'label' => 'gl-quality',        'module' => 'gl_quality',            'controller' => \App\Http\Controllers\GLQualityController::class,               'query' => []],
        ['period' => 'as_at', 'label' => 'balance-sheet',     'module' => 'balance_sheet',         'controller' => \App\Http\Controllers\BalanceSheetReviewController::class,      'query' => []],
        ['period' => 'as_at', 'label' => 'ohada-statements',  'module' => 'income_statement',      'controller' => \App\Http\Controllers\OhadaFinancialStatementsController::class,'query' => []],
        ['period' => 'none', 'label' => 'cashflow-forecast', 'module' => 'cashflow_forecast',     'controller' => \App\Http\Controllers\CashflowForecastController::class,        'query' => []],
        // Added 9 Dec 2026 (efficiency step 5): pages that were computed only
        // when someone opened them.
        ['period' => 'none', 'label' => 'tax-dashboard',          'module' => 'tax_dashboard',          'controller' => \App\Http\Controllers\Tax\TaxDashboardController::class,          'query' => []],
        ['period' => 'none', 'label' => 'income-tax-compliance',  'module' => 'income_tax_compliance',  'controller' => \App\Http\Controllers\Tax\IncomeTaxComplianceController::class,  'query' => []],
        ['period' => 'flow', 'label' => 'vat-invoice-compliance', 'module' => 'vat_invoice_compliance', 'controller' => \App\Http\Controllers\Tax\VATInvoiceComplianceController::class, 'query' => []],
        ['period' => 'none', 'label' => 'monthly-tax-return',     'module' => 'monthly_tax_return',     'controller' => \App\Http\Controllers\Tax\MonthlyTaxReturnController::class,     'query' => []],
        ['period' => 'none', 'label' => 'investment-analysis',    'module' => 'investment_analysis',    'controller' => \App\Http\Controllers\InvestmentAnalysisController::class,        'query' => []],
        // Business insights (super-admin reports, per client; saved per hour).
        ['period' => 'none', 'label' => 'business-insights-revenue',   'module' => 'dashboard', 'controller' => \App\Http\Controllers\Admin\BusinessInsightsController::class, 'query' => [], 'action' => 'revenueReport', 'params' => ['tenantId' => '{tenant}']],
        ['period' => 'none', 'label' => 'business-insights-inventory', 'module' => 'dashboard', 'controller' => \App\Http\Controllers\Admin\BusinessInsightsController::class, 'query' => [], 'action' => 'inventory',     'params' => ['tenantId' => '{tenant}']],
    ],
];
