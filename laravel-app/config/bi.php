<?php
/**
 * Elite Advisors Management Suite (EAMS) — app-specific config.
 * Accessed via config('bi.odoo.url') etc.
 *
 * The 'bi.*' key is kept for backward-compat with existing helpers; the
 * brand metadata now reflects the parent suite, while individual services
 * (Business Intelligence, Tax Compliance, etc.) are described in
 * config/modules.php under the 'services' array.
 */
return [
    'suite_name' => env('APP_SUITE_NAME', 'Elite Advisors Business Management Suite'),
    'brand' => env('APP_BRAND', 'Elite Advisors Business Management Suite'),
    'logo'  => env('APP_LOGO', ''),

    'auth' => [
        // ── SECURITY ──────────────────────────────────────────────
        // The shared-password fallback (one credential that logs into
        // ANY tenant as tenant_admin) is DISABLED by default. It was a
        // rollout convenience while tenants set up real DB users; now
        // that real users exist it's a universal-account-takeover risk.
        //
        // Path 1 (real DB users) is unaffected — everyone with a real
        // account keeps logging in normally. This only governs the
        // legacy Path 2 fallback.
        //
        // To re-enable it (NOT recommended), you must BOTH:
        //   1. set BI_AUTH_FALLBACK_ENABLED=true, and
        //   2. set APP_USER + APP_PASSWORD to non-default, non-empty
        //      values (the shipped 'admin'/'changeme' are rejected even
        //      when the flag is on — see AuthController::resolveUser).
        'fallback_enabled' => (bool) env('BI_AUTH_FALLBACK_ENABLED', false),
        // No insecure defaults — empty means "no fallback credential".
        'user'     => env('APP_USER', ''),
        'password' => env('APP_PASSWORD', ''),
    ],

    'odoo' => [
        'url'      => env('ODOO_URL', ''),
        'db'       => env('ODOO_DB', ''),
        'username' => env('ODOO_USERNAME', ''),
        'api_key'  => env('ODOO_API_KEY', ''),
        'protocol' => env('ODOO_PROTOCOL', 'json2'),
    ],

    'revenue_source' => env('REVENUE_SOURCE', 'invoice'),

    'ai' => [
        'provider' => env('AI_PROVIDER', 'claude'),
        'model'    => env('AI_MODEL', 'claude-sonnet-4-20250514'),
        'api_key'  => env('AI_API_KEY', ''),
    ],

    /**
     * Daily Business Insights — super-admin section on /admin.
     *
     * Cheapest tier by default (Haiku ~$1/MTok input, $5/MTok output).
     * For ~30 tenants × ~3K input + ~2K output tokens per day, that's
     * ~$0.10 fleet-wide per day at Haiku — and prompt caching cuts the
     * input side by ~80% across a fleet pass. Swap to Sonnet / Opus
     * via AI_BUSINESS_INSIGHTS_MODEL when the cost head-room allows.
     */
    'business_insights' => [
        'model' => env('AI_BUSINESS_INSIGHTS_MODEL', 'claude-haiku-4-5'),
    ],

    /**
     * GL-backed DSO calculation (ReceivablesService).
     *
     *   DSO = (class-{ar_prefix} balance today
     *          ÷ class-{sales_prefix} credit over trailing window_days)
     *         × window_days
     *
     * Defaults match OHADA / SYSCOHADA practice — class 41 for clients,
     * class 70 for ventes, 90-day rolling window. Override via .env if
     * the firm uses a different chart prefix or wants 60 / 120 days.
     */
    'dso_window_days'  => (int) env('DSO_WINDOW_DAYS', 90),
    'dso_ar_prefix'    => env('DSO_AR_PREFIX', '41'),
    'dso_sales_prefix' => env('DSO_SALES_PREFIX', '70'),

    /**
     * Reconciliation buckets: batched (a handful of grouped Odoo calls for
     * the whole window) vs the original per-month loop (~13 calls per month).
     * Kept as a switch so the old path is one config change away if a figure
     * ever looks wrong. Verified equal by the reconcheck diagnostic.
     */
    'recon_batched' => (bool) env('BI_RECON_BATCHED', true),

    /**
     * Revenue: derive totals, the daily series and per-customer aggregates
     * from grouped queries, and fetch only discounted lines, instead of
     * downloading every document and every line for two years. Same figures;
     * set false to restore the row fetch. Verified by the revcheck diagnostic.
     */
    'revenue_batched' => (bool) env('BI_REVENUE_BATCHED', true),

    /**
     * P3 — read the open-AR set from the local warehouse instead of Odoo.
     *
     * ON since 13 Aug 2026: the p3check dual-run gate reported 0.00 variance
     * on both tenants across headline figures, the whole 8-month evolution
     * series and the 10-customer offender scorecard. Set false to fall back
     * to reading account.move over the network; the service also falls back
     * on its own for any tenant that has not been synced yet.
     *
     * Note this only re-points the invoice FETCH. DSO's denominator still
     * comes from Odoo via GLAccountService, and that — not the invoice set —
     * is now the floor on this page (~0.8s regardless of AR size). It clears
     * once GL move lines land in the warehouse.
     */
    'warehouse_receivables' => (bool) env('BI_WAREHOUSE_RECEIVABLES', true),

    /**
     * P3 — read GL balances (debit/credit by account-code prefix) from the
     * warehouse instead of Odoo. This is what the DSO denominator, the
     * Treasury liquidity snapshot and the short-term-debt figures all go
     * through, so it is the fixed per-page cost that re-pointing the
     * invoice fetch alone left behind.
     *
     * ON since 13 Aug 2026: glcheck reports 0.00 on both tenants across all
     * seven prefixes and the per-account listing, and the GL fact table ties
     * to Odoo exactly (140,163 of 140,163 rows on transatlanticd, nothing
     * missing, no NULLs in the accounting columns).
     *
     * Set false to send GL reads back over the network; the service also
     * falls back on its own for a tenant with no GL rows synced yet.
     *
     * Worth knowing if a figure ever looks wrong here: this path depends on
     * wh_dim_account as much as on the lines, because the account dimension
     * is what resolves a code prefix to the set of accounts. A stale
     * dimension shows up as ONE prefix disagreeing while every other figure
     * ties — which is exactly how the class-6 expense variance presented
     * before the dimension was resynced.
     */
    'warehouse_gl' => (bool) env('BI_WAREHOUSE_GL', true),

    /**
     * P3 — revenue's document aggregates (daily series, per-customer totals,
     * active months) from wh_fact_invoice instead of three Odoo read_groups
     * per window, twice per analyse.
     *
     * Invoice source only: a tenant on sale.order or pos.order has no local
     * table for it and keeps using Odoo regardless of this flag.
     *
     * Line-level metrics — the outfit count and discount totals — still go to
     * Odoo. wh_fact_gl_line cannot answer them yet because reconcileLineDates()
     * overwrites move_type with the parent document's type, which discards the
     * display_type needed to exclude section, note and tax lines from a
     * product-line count.
     *
     * ON since 13 Aug 2026: revwhcheck reports 0.00 on both tenants across
     * the headline figures, all 196 days of the daily series and the top 25
     * customers by name and amount (226 comparisons each).
     * kwr 3.80s -> 1.64s, transatlanticd 16.49s -> 5.59s.
     */
    'warehouse_revenue' => (bool) env('BI_WAREHOUSE_REVENUE', true),

    /**
     * Efficiency step 4 — the ~40 report services that still read live
     * from Odoo answer their reads from the warehouse instead
     * (App\Odoo\WarehouseOdooClient). Per call: what the warehouse cannot
     * answer exactly (a model, field or operator it does not hold) still
     * goes to Odoo, so a page is never wrong for lack of a table, only slower.
     *
     *   mode  off     every report reads live Odoo (as before)
     *         shadow  reports still show live Odoo's figures, and every read
     *                 is also answered by the warehouse and compared; the
     *                 differences go to storage/logs/warehouse-shadow.log
     *                 (php artisan bms:warehouse-check). Use it to prove a
     *                 page before switching it on.
     *         on      warehouse first, live Odoo for the rest
     *   pages config/warm.php labels it applies to, slowest first; "*" = all
     *
     * Production and staging: off. Dev: on (it has no Odoo keys, so a page
     * that still needs Odoo shows an error there instead of figures).
     */
    'warehouse_reads' => [
        'mode'  => env('BMS_WAREHOUSE_READS', 'off'),
        'pages' => array_values(array_filter(array_map('trim', explode(',', (string) env('BMS_WAREHOUSE_READ_PAGES',
            'billing,treasury,dashboard,dashboard-mtd,dashboard-month,payables,trial-balance,balance-sheet,ohada-statements,receivables'))))),
    ],

    // Efficiency step 7: how often the warehouse sync runs (15min | hourly |
    // daily, at daily_at Douala time). The super-admin page
    // /admin/settings/sync overrides it without a deploy.
    'warehouse_sync' => [
        'interval' => env('BMS_WAREHOUSE_SYNC_INTERVAL', 'hourly'),
        'daily_at' => env('BMS_WAREHOUSE_SYNC_DAILY_AT', '02:00'),
    ],

    // Sync the extra GL line / account columns the warehouse reads need
    // (partner, residual, due date, company…). false = sync as before.
    'warehouse_ext_columns' => (bool) env('BMS_WAREHOUSE_EXT_COLUMNS', true),

    /**
     * How long a computed dataset may be SERVED, not how often it refreshes.
     * The bms:warm worker recomputes pages as fast as it can sweep; this TTL
     * is only the stale-serve ceiling if that worker stalls. It must exceed
     * the worst sweep duration — 30 min proved too short (entries expired
     * before the sweep cycled back and visitors paid inline rebuilds again,
     * observed 30 Jul). Freshness is communicated by the "Data as of" stamp,
     * not by expiring data.
     */
    'cache_ttl' => (int) env('BI_CACHE_TTL', 21600), // 6 hours

    // "Preparing these figures" page for a slow report opened on a filter
    // with no saved result. Off: such a page is calculated in the request.
    'defer_slow_pages' => (bool) env('BMS_DEFER_SLOW_PAGES', false),

    'cache_schema_version' => env('BI_CACHE_SCHEMA_VERSION', 'v1'),

    // Clear only the saved reports an action affects (budget upload/delete,
    // product budget, settings save, donation categories) instead of every
    // saved report of the client. Budget-dependent reports carry a budget
    // fingerprint in their key, so a new budget lands on a fresh entry by
    // itself. false = the old behaviour: any of those actions wipes all of
    // the client's saved reports.
    'targeted_cache_clear' => (bool) env('BMS_TARGETED_CACHE_CLEAR', true),

    // Groups of saved datasets that can be cleared on their own, by cache
    // key prefix (ea_cache_clear(['group'])).
    'cache_groups' => [
        // Partner / line donation categories and supporting documents.
        'donations'  => ['income_tax_donations'],
        // Monthly tax return + reconciliation (declarant header from settings).
        'tax_return' => ['monthly_tax_return_'],
    ],

    // Reports switched off for every client on this site, by module key from
    // config/modules.php (comma-separated, e.g. "gl_quality"). A switched-off
    // report leaves the menu, its pages answer "not activated", the
    // background jobs (bms:warm, bms:prepare, bms:refresh-stale) skip it and
    // the dashboard does not compute its KPI. Empty (the default, and what
    // production and staging use): nothing is switched off. Dev sets it in
    // deploy/server/bms-env.sh. Remove the value to switch a report back on.
    'switched_off_modules' => array_values(array_filter(array_map('trim',
        explode(',', (string) env('BMS_SWITCHED_OFF_MODULES', ''))))),
];
