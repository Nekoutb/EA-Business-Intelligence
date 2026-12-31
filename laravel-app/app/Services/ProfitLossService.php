<?php
declare(strict_types=1);

namespace App\Services;

use App\Odoo\OdooClient;

/**
 * Profit & Loss KPIs computed directly from Odoo's general ledger.
 *
 * Methodology (SYSCOHADA / OHADA chart of accounts — version-agnostic):
 *   Revenue    = -Σ balance on accounts whose code starts with 7 (excl. 79
 *                — provision reversals are not operating revenue)
 *   COGS       =  Σ balance on accounts whose code starts with 60
 *                (Achats: direct costs / cost of sales)
 *   D&A        =  Σ balance on accounts whose code starts with 68
 *                (Dotations aux amortissements et provisions)
 *   OpEx       =  Σ balance on class-6 accounts NOT in the COGS or D&A
 *                buckets, AND excluding 69 (HAO / income-tax-related)
 *
 *   Gross Profit = Revenue - COGS
 *   EBITDA       = Revenue - COGS - OpEx
 *   EBIT         = EBITDA - D&A
 *   Net Profit   = EBIT  (no separate interest/tax bucket here; income tax
 *                         lives in account 89 and is surfaced separately
 *                         on the Tax Dashboard)
 *
 * Why code prefixes (not Odoo's account_type)?
 *   `account_type` on `account.account` was introduced in Odoo 17. On
 *   Odoo 14-16 the equivalent is `user_type_id` (a Many2one to a separate
 *   model), which differs in shape. Filtering by `code` works identically
 *   on every Odoo version (14 → 19+) and matches the OHADA-canonical
 *   classification more precisely than Odoo's generic categories anyway.
 *
 * Caveats:
 *   - Interest charges live in 67. They're classified here as OpEx, so
 *     EBIT approximates pre-tax pre-interest profit. If a client wants
 *     interest broken out, that's a small addition (separate '67' bucket).
 *   - Income tax expense (account 89) is intentionally excluded from
 *     OpEx — it's reported on the Tax Dashboard.
 */
final class ProfitLossService
{
    /** Accounts whose code starts with these are revenue (class 7 except 79). */
    private const REVENUE_PREFIXES        = ['7'];
    private const REVENUE_EXCLUDE_PREFIXES = ['79'];

    /** Direct cost / Cost of Sales — SYSCOHADA Class 60 (Achats). */
    private const COGS_PREFIXES = ['60'];

    /** Depreciation & Amortization — SYSCOHADA Class 68. */
    private const DA_PREFIXES = ['68'];

    /**
     * Operating expense = class 6 EXCEPT direct costs (60), D&A (68),
     * HAO/income tax-related (69). Other class-6 sub-classes (61..67)
     * fall through here.
     */
    private const OPEX_PREFIXES = ['6'];
    private const OPEX_EXCLUDE_PREFIXES = ['60', '68', '69'];

    /** People costs — SYSCOHADA class 66 (Charges de personnel). */
    private const PEOPLE_PREFIX = '66';

    /** Lines shown under operating expenditure before "Other". */
    private const OPEX_LINES_SHOWN = 6;

    private OdooClient $odoo;

    public function __construct(OdooClient $odoo)
    {
        $this->odoo = $odoo;
    }

    public function analyze(?\DateTimeImmutable $today = null, array $period = []): array
    {
        $today  = $today  ?? new \DateTimeImmutable('today');
        [$cyFrom, $cyTo, $periodLabel] = ea_resolve_period($today, $period);
        $pyFrom = $cyFrom->modify('-1 year');
        $pyTo   = $cyTo->modify('-1 year');

        // 1. Pull every account in classes 6 + 7 once and bucket by code prefix.
        // Single Odoo call — works on any Odoo version (14..19+) because we
        // only use the universally-stable `code` field, never `account_type`.
        $accounts = null;
        if (($whT = $this->whTenantId()) !== null) {
            try {
                $accounts = ea_tdb()->table('wh_dim_account')
                    ->where('tenant_id', $whT)
                    ->where(function ($q) {
                        $q->where('code', 'like', '6%')->orWhere('code', 'like', '7%');
                    })
                    ->orderBy('code')
                    ->get(['odoo_id', 'code'])
                    ->map(fn ($r) => ['id' => (int) $r->odoo_id, 'code' => (string) $r->code])
                    ->all();
                if ($accounts === []) $accounts = null;
            } catch (\Throwable $e) { $accounts = null; }
        }
        if ($accounts === null) {
            $accounts = $this->odoo->searchRead('account.account',
                [
                    '|',
                    ['code', '=like', '6%'],
                    ['code', '=like', '7%'],
                ],
                ['id', 'code'], []);
        }
        if ($accounts === []) {
            return $this->emptyResult();
        }

        $bucketOf = $this->bucketAccountsByCode($accounts);
        if ($bucketOf === []) {
            return $this->emptyResult();
        }
        $accountIds = array_keys($bucketOf);

        $cy = $this->fetchWindow($cyFrom, $cyTo, $accountIds, $bucketOf);
        $py = $this->fetchWindow($pyFrom, $pyTo, $accountIds, $bucketOf);

        return [
            'currency' => $this->detectCurrency(),
            'period'   => [
                'from'  => $cyFrom->format('Y-m-d'),
                'to'    => $cyTo->format('Y-m-d'),
                'label' => $periodLabel,
            ],
            'current'  => $cy,
            'previous' => $py,
            'delta'    => [
                'revenue_pct'      => $this->pct($cy['revenue'],       $py['revenue']),
                'gross_profit_pct' => $this->pct($cy['gross_profit'],  $py['gross_profit']),
                'ebitda_pct'       => $this->pct($cy['ebitda'],        $py['ebitda']),
                'ebit_pct'         => $this->pct($cy['ebit'],          $py['ebit']),
                'net_pct'          => $this->pct($cy['net_profit'],    $py['net_profit']),
                'gross_margin_pp'  => $cy['gross_margin_pct'] - $py['gross_margin_pct'],
                'ebitda_margin_pp' => $cy['ebitda_margin_pct'] - $py['ebitda_margin_pct'],
                'ebit_margin_pp'   => $cy['ebit_margin_pct']   - $py['ebit_margin_pct'],
                'net_margin_pp'    => $cy['net_margin_pct']    - $py['net_margin_pct'],
            ],
        ];
    }

    /**
     * Classify each account into one of {revenue, cogs, da, opex} based on
     * its `code` prefix, longest-match-wins so '60'/'68'/'69' beat '6'.
     *
     * Returns: [account_id => bucket_label] for every classified account.
     */
    /**
     * Warehouse GL usable for this tenant, or null to use Odoo.
     * Shares bi.warehouse_gl with the other GL readers — same table, gated
     * together, and a nightly reconcile keeps deletions from accumulating.
     */
    private function whTenantId(): ?int
    {
        if (!config('bi.warehouse_gl', false)) return null;
        try {
            $id = (int) (optional(tenant())->id ?? 0);
            if ($id <= 0) return null;
            return ea_tdb()->table('wh_fact_gl_line')
                ->where('tenant_id', $id)->limit(1)->exists() ? $id : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function bucketAccountsByCode(array $accounts): array
    {
        $bucketOf = [];
        foreach ($accounts as $a) {
            $code = (string) ($a['code'] ?? '');
            if ($code === '') continue;

            // Revenue (class 7 except 79).
            if ($this->codeMatches($code, self::REVENUE_PREFIXES, self::REVENUE_EXCLUDE_PREFIXES)) {
                $bucketOf[(int) $a['id']] = 'revenue';
                continue;
            }
            // COGS (60*) — longest prefix wins.
            if ($this->codeMatches($code, self::COGS_PREFIXES, [])) {
                $bucketOf[(int) $a['id']] = 'cogs';
                continue;
            }
            // D&A (68*).
            if ($this->codeMatches($code, self::DA_PREFIXES, [])) {
                $bucketOf[(int) $a['id']] = 'da';
                continue;
            }
            // OpEx — class 6 minus the more specific buckets above.
            if ($this->codeMatches($code, self::OPEX_PREFIXES, self::OPEX_EXCLUDE_PREFIXES)) {
                $bucketOf[(int) $a['id']] = 'opex';
                continue;
            }
            // Else: unclassified (e.g. 89* income tax — handled in TaxDashboardService).
        }
        return $bucketOf;
    }

    private function codeMatches(string $code, array $includePrefixes, array $excludePrefixes): bool
    {
        foreach ($excludePrefixes as $p) if (str_starts_with($code, $p)) return false;
        foreach ($includePrefixes as $p) if (str_starts_with($code, $p)) return true;
        return false;
    }

    /**
     * Aggregate move-line balances for a window, grouped by account, then
     * by code-prefix-derived bucket. One server-side read_group call.
     */
    private function fetchWindow(\DateTimeImmutable $from, \DateTimeImmutable $to, array $accountIds, array $bucketOf): array
    {
        $domain = [
            ['parent_state', '=', 'posted'],
            ['date', '>=', $from->format('Y-m-d')],
            ['date', '<=', $to->format('Y-m-d')],
            ['account_id', 'in', $accountIds],
        ];

        // P3 — same aggregation locally, emitted in read_group's shape so the
        // bucket-and-sign logic below is untouched. balance is debit - credit
        // by definition, which is what the sign convention downstream assumes.
        $rows = null;
        if (($whT = $this->whTenantId()) !== null) {
            try {
                $rows = [];
                foreach (ea_tdb()->table('wh_fact_gl_line')
                    ->where('tenant_id', $whT)
                    ->where('parent_state', 'posted')
                    ->whereNotNull('gl_date')
                    ->whereBetween('gl_date', [$from->format('Y-m-d'), $to->format('Y-m-d')])
                    ->whereIn('account_odoo_id', $accountIds)
                    ->selectRaw('account_odoo_id AS aid, SUM(debit) - SUM(credit) AS bal')
                    ->groupBy('account_odoo_id')->get() as $r) {
                    $rows[] = ['account_id' => [(int) $r->aid, ''], 'balance' => (float) $r->bal];
                }
                if ($rows === []) $rows = null;
            } catch (\Throwable $e) { $rows = null; }
        }
        if ($rows === null) {
            // read_group aggregates on the server so we avoid pulling every line.
            $rows = $this->odoo->callModel('account.move.line', 'read_group', [
                'domain'  => $domain,
                'fields'  => ['account_id', 'balance:sum'],
                'groupby' => ['account_id'],
                'lazy'    => false,
            ]);
        }

        $sums = [
            'revenue' => 0.0,    // class 7 except 79 (credit-positive → negative balance in Odoo)
            'cogs'    => 0.0,    // 60* (debit-positive)
            'da'      => 0.0,    // 68*
            'opex'    => 0.0,    // class 6 except 60, 68, 69
        ];
        foreach ($rows as $r) {
            if (!isset($r['account_id']) || !is_array($r['account_id'])) continue;
            $aid = (int) $r['account_id'][0];
            $bal = (float) ($r['balance'] ?? 0);
            $bucket = $bucketOf[$aid] ?? null;
            if ($bucket === null || !isset($sums[$bucket])) continue;
            $sums[$bucket] += $bal;
        }

        // Balance sign convention: revenue is credit-positive (stored as
        // negative in Odoo's debit-positive `balance` field) — flip the
        // sign to get a positive revenue magnitude.
        $revenue = -$sums['revenue'];
        $cogs    =  $sums['cogs'];
        $da      =  $sums['da'];
        $opex    =  $sums['opex'];

        $grossProfit = $revenue - $cogs;
        $ebitda      = $revenue - $cogs - $opex;
        $ebit        = $ebitda - $da;
        $netProfit   = $ebit;   // no separate interest/tax bucket by default

        $gm = $revenue > 0 ? ($grossProfit / $revenue) * 100.0 : 0.0;
        $em = $revenue > 0 ? ($ebitda      / $revenue) * 100.0 : 0.0;
        $im = $revenue > 0 ? ($ebit        / $revenue) * 100.0 : 0.0;
        $nm = $revenue > 0 ? ($netProfit   / $revenue) * 100.0 : 0.0;

        return [
            'revenue'           => $revenue,
            'cogs'              => $cogs,
            'opex'              => $opex,
            'd_and_a'           => $da,
            // Same figure under the key the waterfalls (and the demo facts)
            // read — they looked for `depreciation` only, so live D&A
            // (class 68) was charted as 0 and EBITDA → Net didn't bridge.
            'depreciation'      => $da,
            'gross_profit'      => $grossProfit,
            'ebitda'            => $ebitda,
            'ebit'              => $ebit,
            'net_profit'        => $netProfit,
            'gross_margin_pct'  => $gm,
            'ebitda_margin_pct' => $em,
            'ebit_margin_pct'   => $im,
            'net_margin_pct'    => $nm,
        ];
    }

    /**
     * Full-year P&L statement, month by month, for the statement table.
     *
     * Lines (SYSCOHADA code prefixes):
     *   revenue      class 7 except 77 (financial income) and 79 (reversals)
     *   direct       60
     *   opex         61–66: people costs (all of 66) as one item, then the
     *                other accounts; the largest items show, the rest are "Other"
     *   interest     67 expense net of 77 income
     *   da           68
     *   tax          89
     * 69 and HAO (81–88) stay out, as on the rest of the P&L.
     *
     * Every amount is a positive magnitude (revenue as earned, costs as
     * spent), so the view can add and subtract without sign juggling.
     *
     * @return array{year:int, thru:int, days:int, dim:int, currency:string,
     *               months:array, opex_lines:array, accounts:array, budget:?array}
     */
    public function statement(int $year, ?\DateTimeImmutable $today = null, ?array $budget = null): array
    {
        $today = $today ?? new \DateTimeImmutable('today');
        $isCur = $year === (int) $today->format('Y');
        $thru  = $isCur ? (int) $today->format('n') : ($year < (int) $today->format('Y') ? 12 : 0);

        $accounts = $this->statementAccounts();
        $lineOf = []; $nameOf = []; $peopleIds = [];
        foreach ($accounts as $a) {
            $code = (string) ($a['code'] ?? '');
            $line = $this->statementLine($code);
            if ($line === null) continue;
            $lineOf[(int) $a['id']] = $line;
            $nameOf[(int) $a['id']] = trim((string) ($a['name'] ?? ''));
            if (str_starts_with($code, self::PEOPLE_PREFIX)) $peopleIds[] = (int) $a['id'];
        }

        // [month][account] => debit - credit
        $bal = $this->monthlyBalances($year, array_keys($lineOf));

        $months = []; $opexTotals = [];
        for ($m = 1; $m <= 12; $m++) {
            $row = ['revenue' => 0.0, 'direct' => 0.0, 'opex' => 0.0, 'fin_exp' => 0.0, 'fin_inc' => 0.0, 'da' => 0.0, 'tax' => 0.0, 'opex_acc' => []];
            foreach ($bal[$m] ?? [] as $aid => $b) {
                $line = $lineOf[$aid] ?? null;
                if ($line === null) continue;
                $v = in_array($line, ['revenue', 'fin_inc'], true) ? -$b : $b;
                $row[$line] += $v;
                if ($line === 'opex') {
                    $row['opex_acc'][$aid] = ($row['opex_acc'][$aid] ?? 0) + $v;
                    $opexTotals[$aid] = ($opexTotals[$aid] ?? 0) + $v;
                }
            }
            $months[$m] = $row;
        }

        $opexIds   = array_keys(array_filter($lineOf, fn ($l) => $l === 'opex'));
        $opexLines = self::groupOpex($opexTotals, $opexIds, $peopleIds, $nameOf);

        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $r = $months[$m];
            $sub = [];
            foreach ($opexLines as $i => $ol) {
                $s = 0.0;
                foreach ($ol['accounts'] as $aid) $s += $r['opex_acc'][$aid] ?? 0;
                $sub[$i] = round($s, 2);
            }
            $out[$m] = [
                'r' => round($r['revenue'], 2), 'c' => round($r['direct'], 2), 'sub' => $sub,
                'int' => round($r['fin_exp'] - $r['fin_inc'], 2), 'da' => round($r['da'], 2), 'tx' => round($r['tax'], 2),
            ];
        }

        // Account ids per line, for the hover drill-down.
        $acc = ['r' => [], 'c' => [], 'int' => [], 'da' => [], 'tx' => [], 'o' => []];
        $map = ['revenue' => 'r', 'direct' => 'c', 'fin_exp' => 'int', 'fin_inc' => 'int', 'da' => 'da', 'tax' => 'tx', 'opex' => 'o'];
        foreach ($lineOf as $aid => $line) $acc[$map[$line]][] = $aid;

        return [
            'year'       => $year,
            'thru'       => $thru,
            'days'       => $isCur ? (int) $today->format('j') : 0,
            'dim'        => $isCur ? (int) $today->format('t') : 0,
            'currency'   => $this->detectCurrency(),
            'months'     => $out,
            'opex_lines' => array_map(fn ($l) => ['label' => $l['label'], 'accounts' => $l['accounts']], $opexLines),
            'accounts'   => $acc,
            'budget'     => $this->normaliseBudget($budget),
        ];
    }

    /**
     * Lines shown under operating expenditure. People costs (all 66 accounts)
     * count as one item; every other account is an item of its own. The
     * largest items over the year get a line, the rest go to "Other".
     * People costs always keep their own line, however small.
     *
     * @param array<int,float>  $totals    account id => amount over the year
     * @param int[]             $opexIds   every operating-expense account
     * @param int[]             $peopleIds the 66 accounts among them
     * @param array<int,string> $names     account id => account name
     * @return list<array{label:string, accounts:int[]}>
     */
    public static function groupOpex(array $totals, array $opexIds, array $peopleIds, array $names): array
    {
        $people = array_values(array_intersect($opexIds, $peopleIds));
        $others = array_values(array_diff($opexIds, $people));

        $items = [];
        foreach ($others as $aid) {
            if (!isset($totals[$aid])) continue;
            $name = $names[$aid] ?? '';
            $items[] = ['label' => $name !== '' ? $name : 'Unnamed account', 'accounts' => [$aid], 'total' => $totals[$aid]];
        }
        usort($items, fn ($a, $b) => $b['total'] <=> $a['total']);

        $peopleTotals = array_intersect_key($totals, array_flip($people));
        $slots = self::OPEX_LINES_SHOWN - ($peopleTotals !== [] ? 1 : 0);
        $shown = array_slice($items, 0, $slots);
        if ($peopleTotals !== []) {
            $shown[] = ['label' => 'People costs', 'accounts' => $people, 'total' => array_sum($peopleTotals)];
            usort($shown, fn ($a, $b) => $b['total'] <=> $a['total']);
        }

        $lines = array_map(fn ($i) => ['label' => $i['label'], 'accounts' => $i['accounts']], $shown);
        $used  = array_merge([], ...array_column($lines, 'accounts'));
        $rest  = array_values(array_diff($opexIds, $used));
        if ($rest !== []) $lines[] = ['label' => 'Other operating expenses', 'accounts' => $rest];

        return $lines;
    }

    /**
     * Largest posted journal lines on the given accounts in a window, enough
     * to cover 85% of the window's amount (capped at 10 lines).
     */
    public function topTransactions(array $accountIds, string $from, string $to, bool $creditSide): array
    {
        $accountIds = array_values(array_filter(array_map('intval', $accountIds)));
        if ($accountIds === []) return ['lines' => [], 'total' => 0.0, 'more' => 0];

        $domain = [
            ['parent_state', '=', 'posted'],
            ['date', '>=', $from], ['date', '<=', $to],
            ['account_id', 'in', $accountIds],
        ];
        $rows = $this->odoo->searchRead('account.move.line', $domain,
            ['date', 'move_name', 'name', 'partner_id', 'balance'],
            ['order' => $creditSide ? 'balance asc' : 'balance desc', 'limit' => 200]);

        $total = 0.0;
        $agg = $this->odoo->callModel('account.move.line', 'read_group', [
            'domain' => $domain, 'fields' => ['balance:sum'], 'groupby' => [], 'lazy' => false,
        ]);
        $total = (float) ($agg[0]['balance'] ?? 0);
        if ($creditSide) $total = -$total;

        $lines = []; $cum = 0.0; $count = 0;
        foreach ($rows as $r) {
            $amt = (float) ($r['balance'] ?? 0) * ($creditSide ? -1 : 1);
            if ($amt <= 0) continue;
            $count++;
            if ($total > 0 && $cum >= 0.85 * $total) continue;
            if (count($lines) >= 10) continue;
            $cum += $amt;
            $partner = is_array($r['partner_id'] ?? null) ? (string) ($r['partner_id'][1] ?? '') : '';
            $label = trim((string) ($r['name'] ?? ''));
            $lines[] = [
                'date'    => (string) ($r['date'] ?? ''),
                'ref'     => (string) ($r['move_name'] ?? ''),
                'who'     => $partner !== '' ? $partner : $label,
                'what'    => $partner !== '' ? $label : '',
                'amount'  => round($amt, 2),
                'cum_pct' => $total > 0 ? round($cum / $total * 100, 1) : null,
            ];
        }
        return ['lines' => $lines, 'total' => round($total, 2), 'more' => max(0, $count - count($lines)), 'reached' => $total > 0 && $cum >= 0.85 * $total];
    }

    private function statementLine(string $code): ?string
    {
        if ($code === '') return null;
        if (str_starts_with($code, '77')) return 'fin_inc';
        if (str_starts_with($code, '79')) return null;
        if (str_starts_with($code, '7'))  return 'revenue';
        if (str_starts_with($code, '60')) return 'direct';
        if (str_starts_with($code, '67')) return 'fin_exp';
        if (str_starts_with($code, '68')) return 'da';
        if (str_starts_with($code, '69')) return null;
        if (str_starts_with($code, '6'))  return 'opex';
        if (str_starts_with($code, '89')) return 'tax';
        return null;
    }

    private function statementAccounts(): array
    {
        if (($whT = $this->whTenantId()) !== null) {
            try {
                $rows = ea_tdb()->table('wh_dim_account')->where('tenant_id', $whT)
                    ->where(function ($q) { foreach (['6', '7', '89'] as $p) $q->orWhere('code', 'like', $p . '%'); })
                    ->get(['odoo_id', 'code', 'name'])
                    ->map(fn ($r) => ['id' => (int) $r->odoo_id, 'code' => (string) $r->code, 'name' => (string) ($r->name ?? '')])
                    ->all();
                if ($rows !== []) return $rows;
            } catch (\Throwable $e) { /* fall through */ }
        }
        return $this->odoo->searchRead('account.account',
            ['|', '|', ['code', '=like', '6%'], ['code', '=like', '7%'], ['code', '=like', '89%']],
            ['id', 'code', 'name'], []);
    }

    /** @return array<int, array<int, float>> month => account id => debit - credit */
    private function monthlyBalances(int $year, array $accountIds): array
    {
        $out = [];
        if ($accountIds === []) return $out;
        if (($whT = $this->whTenantId()) !== null) {
            try {
                $rows = ea_tdb()->table('wh_fact_gl_line')
                    ->where('tenant_id', $whT)->where('parent_state', 'posted')
                    ->whereBetween('gl_date', [$year . '-01-01', $year . '-12-31'])
                    ->whereIn('account_odoo_id', $accountIds)
                    ->selectRaw('account_odoo_id AS aid, MONTH(gl_date) AS m, SUM(debit) - SUM(credit) AS bal')
                    ->groupBy('account_odoo_id', 'm')->get();
                foreach ($rows as $r) $out[(int) $r->m][(int) $r->aid] = (float) $r->bal;
                if ($out !== []) return $out;
            } catch (\Throwable $e) { $out = []; }
        }
        // One server-side read_group per month: avoids parsing Odoo's
        // locale-dependent "date:month" group labels.
        for ($m = 1; $m <= 12; $m++) {
            $from = sprintf('%04d-%02d-01', $year, $m);
            $to   = (new \DateTimeImmutable($from))->modify('last day of this month')->format('Y-m-d');
            $rows = $this->odoo->callModel('account.move.line', 'read_group', [
                'domain'  => [['parent_state', '=', 'posted'], ['date', '>=', $from], ['date', '<=', $to], ['account_id', 'in', $accountIds]],
                'fields'  => ['account_id', 'balance:sum'],
                'groupby' => ['account_id'],
                'lazy'    => false,
            ]);
            foreach ($rows as $r) {
                if (!is_array($r['account_id'] ?? null)) continue;
                $out[$m][(int) $r['account_id'][0]] = (float) ($r['balance'] ?? 0);
            }
        }
        return $out;
    }

    /**
     * Budget lines as positive magnitudes per month, or null without one.
     * Uploaded budgets may carry costs as negatives (the forecast's sign
     * convention) or positives; costs are taken as absolute values. Net
     * financial result is income − expense, so interest cost = −net.
     */
    private function normaliseBudget(?array $b): ?array
    {
        if ($b === null) return null;
        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $out[$m] = [
                'r'   => abs((float) ($b['revenue'][$m] ?? 0)),
                'c'   => abs((float) ($b['direct_costs'][$m] ?? 0)),
                'o'   => abs((float) ($b['opex'][$m] ?? 0)),
                'int' => -((float) ($b['net_financial'][$m] ?? 0)),
                'da'  => abs((float) ($b['depreciation'][$m] ?? 0)),
                'tx'  => abs((float) ($b['income_tax'][$m] ?? 0)),
            ];
        }
        return $out;
    }

    private function emptyResult(): array
    {
        $zero = [
            'revenue' => 0.0, 'cogs' => 0.0, 'opex' => 0.0, 'd_and_a' => 0.0, 'depreciation' => 0.0,
            'gross_profit' => 0.0, 'ebitda' => 0.0, 'ebit' => 0.0, 'net_profit' => 0.0,
            'gross_margin_pct' => 0.0, 'ebitda_margin_pct' => 0.0,
            'ebit_margin_pct' => 0.0, 'net_margin_pct' => 0.0,
        ];
        return [
            'currency' => 'USD',
            'period'   => ['from' => '', 'to' => ''],
            'current'  => $zero,
            'previous' => $zero,
            'delta'    => [
                'revenue_pct' => null, 'gross_profit_pct' => null,
                'ebitda_pct' => null, 'ebit_pct' => null, 'net_pct' => null,
                'gross_margin_pp' => 0.0, 'ebitda_margin_pp' => 0.0,
                'ebit_margin_pp' => 0.0, 'net_margin_pp' => 0.0,
            ],
        ];
    }

    private function detectCurrency(): string
    {
        try {
            $user = $this->odoo->read('res.users', [$this->odoo->authenticate()], ['company_id']);
            $cid = isset($user[0]['company_id'][0]) ? (int) $user[0]['company_id'][0] : 1;
            $co  = $this->odoo->read('res.company', [$cid], ['currency_id']);
            $crid = isset($co[0]['currency_id'][0]) ? (int) $co[0]['currency_id'][0] : 0;
            if ($crid > 0) {
                $c = $this->odoo->read('res.currency', [$crid], ['name']);
                if (isset($c[0]['name'])) return (string) $c[0]['name'];
            }
        } catch (\Throwable $e) { /* fall through */ }
        return 'XAF';
    }

    private function pct(float $cur, float $prev): ?float
    {
        if ($prev == 0.0) return $cur == 0.0 ? 0.0 : null;
        return (($cur - $prev) / abs($prev)) * 100.0;
    }
}
