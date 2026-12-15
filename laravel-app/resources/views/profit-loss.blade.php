@extends('layouts.app')
@section('title', ($profMode ?? false) ? 'Profitability' : 'Profit & Loss')
@section('page-title', ($profMode ?? false) ? 'Profitability' : 'Profit & Loss')
@section('content')
{{-- Logistics sector: unit economics + débours reconciliation, computed
     from the dossier warehouse. Rendered above the classic sections and
     independent of the Odoo-based analysis (which logistics tenants lack). --}}
@includeWhen(!empty($logistics), 'logistics.profitability-section', ['logistics' => $logistics ?? null])
@if ($profMode ?? false)
    {{-- ====================== PROFITABILITY ======================
         Rendered through this (already-compiled) P&L view on purpose: the
         host can't compile a brand-new template at runtime, so a dedicated
         profitability.blade.php 500s. Same markup, hosted here. --}}
    @php
        $ccy   = $data['currency'] ?? 'XAF';
        $money = fn ($v) => $v === null ? '—' : ea_money_short((float) $v, $ccy);
        $thisYear = (int) date('Y');
    @endphp

    <div class="flex items-center justify-between gap-3 flex-wrap mb-4">
        <div class="text-[11px] text-[#7c7466]">
            @if ($data){{ $data['period']['label'] ?? '' }} · unit economics on actuals; trend shows the full year @endif
        </div>
        <div class="inline-flex items-center gap-1 bg-white border border-[#e8e4de] rounded-lg p-1 shadow-sm">
            @foreach (range($thisYear - 2, $thisYear) as $y)
                <a href="{{ tenant_url('/profit-loss?view=profitability&year=' . $y) }}"
                   class="px-2.5 py-1 text-[11px] font-semibold rounded {{ (int) $year === $y ? 'bg-brand-600 text-white' : 'text-[#7c7466] hover:bg-[#f5f2ec]' }}">{{ $y }}</a>
            @endforeach
        </div>
    </div>

    @if ($error)
        <div class="bg-coral-50 border border-coral-200 text-coral-800 rounded-xl p-4 text-sm mb-6">
            <strong>Could not load profitability:</strong> {{ $error }}
        </div>
    @elseif (!$data)
        <div class="bg-warm-50 border border-warm-200 rounded-xl p-5">
            <div class="text-sm font-semibold text-[#7a5a1a]">Awaiting data</div>
            <p class="text-xs text-[#7c7466] mt-1">No profitability data is available yet.</p>
        </div>
    @else
        @php
            $tot = $data['totals']; $scans = $data['scans']; $ps = $data['per_scan']; $g = $data['growth'];
            $n = (int) ($scans['total'] ?? 0);
            $isFile = ($data['unit'] ?? 'scan') === 'file';
            $u  = $isFile ? 'file' : 'scan';
            $us = $isFile ? 'files' : 'scans';
            $scanSub = $isFile
                ? \App\Services\FileCounts::basisLabel()
                : number_format($n) . ' scans' . ($n > 0
                    ? ' · ' . number_format($scans['containers'] ?? 0) . ' cont · ' . number_format($scans['vehicles'] ?? 0) . ' veh · ' . number_format($scans['wood'] ?? 0) . ' wood'
                    : '');
            $unitHint = $isFile
                ? 'files (distinct invoice references on revenue accounts 70 — one invoice with several revenue streams counts once)'
                : 'scans (containers + vehicles + wood)';
        @endphp

        <h2 class="text-[12px] font-semibold text-[#1e3d44] uppercase tracking-wide mb-2">Unit economics · per {{ $u }}</h2>
        <div class="grid grid-cols-1 sm:grid-cols-2 {{ $isFile ? 'lg:grid-cols-4' : 'lg:grid-cols-3' }} gap-4 mb-3">
            <x-kpi :title="'Revenue / ' . $u" :value="$money($ps['revenue'])"
                   :sub="$money($tot['revenue']) . ' ÷ ' . number_format($n) . ' ' . $us"
                   :vsPy="$ps['revenue_vs_py']" prefer="up" color="indigo"
                   :hint="'Total revenue divided by the total number of ' . $unitHint . ' in the period.'" />
            <x-kpi :title="'Cost / ' . $u" :value="$money($ps['cost'])"
                   :sub="$money($tot['total_cost']) . ' ÷ ' . number_format($n) . ' ' . $us"
                   :vsPy="$ps['cost_vs_py']" prefer="down" color="amber"
                   :hint="'Total operating cost (COGS + OpEx + D&A) divided by total ' . $us . '. Lower is better.'" />
            <x-kpi :title="'Employee cost / ' . $u" :value="$money($ps['fte'])"
                   :sub="$money($tot['employee_cost']) . ' ÷ ' . number_format($n) . ' ' . $us"
                   :vsPy="$ps['fte_vs_py']" prefer="down" color="slate"
                   :hint="'SYSCOHADA class-66 personnel cost divided by total ' . $us . '. Lower is better.'" />
            @if ($isFile)
                <x-kpi title="EBITDA / file" :value="$money($ps['ebitda'] ?? null)"
                       :sub="'margin ' . (($ps['ebitda_margin'] ?? null) === null ? '—' : number_format((float) $ps['ebitda_margin'], 1) . '%') . ' · ' . $money($tot['ebitda']) . ' ÷ ' . number_format($n) . ' files'"
                       :vsPy="$ps['ebitda_vs_py'] ?? null" prefer="up" color="emerald"
                       hint="EBITDA (revenue − COGS − OpEx) per file; the margin is EBITDA ÷ revenue." />
            @endif
        </div>

        @if (!($scans['available'] ?? false))
            <div class="bg-warm-50 border border-warm-200 text-[#7a5a1a] rounded-lg p-3 text-[11px] mb-4">
                No {{ $u }}-count source is available for this workspace, so per-{{ $u }} figures can't be computed.
                The growth and revenue-per-day sections below are unaffected.
            </div>
        @endif

        <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-6 text-[11px]">
            <div class="bg-white border border-[#e8e4de] rounded-lg px-3 py-2">
                <div class="text-[#8a8578] uppercase tracking-wide">Total revenue</div>
                <div class="text-[15px] font-bold text-[#2d3748] tabular-nums">{{ $money($tot['revenue']) }}</div>
            </div>
            <div class="bg-white border border-[#e8e4de] rounded-lg px-3 py-2">
                <div class="text-[#8a8578] uppercase tracking-wide">Total cost</div>
                <div class="text-[15px] font-bold text-[#2d3748] tabular-nums">{{ $money($tot['total_cost']) }}</div>
            </div>
            <div class="bg-white border border-[#e8e4de] rounded-lg px-3 py-2">
                <div class="text-[#8a8578] uppercase tracking-wide">Employee cost</div>
                <div class="text-[15px] font-bold text-[#2d3748] tabular-nums">{{ $money($tot['employee_cost']) }}</div>
            </div>
            <div class="bg-white border border-[#e8e4de] rounded-lg px-3 py-2">
                <div class="text-[#8a8578] uppercase tracking-wide">Total {{ $us }}</div>
                <div class="text-[15px] font-bold text-[#2d3748] tabular-nums">{{ number_format($n) }}</div>
                <div class="text-[10px] text-[#a09d95] truncate">{{ $scanSub }}</div>
            </div>
        </div>

        <h2 class="text-[12px] font-semibold text-[#1e3d44] uppercase tracking-wide mb-2">Profit growth · vs prior year</h2>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-4">
            <x-kpi title="Revenue" :value="$money($tot['revenue'])" :vsPy="$g['revenue_pct']" prefer="up" color="indigo" />
            <x-kpi title="EBITDA"  :value="$money($tot['ebitda'])"  :vsPy="$g['ebitda_pct']"  prefer="up" color="emerald" />
            <x-kpi title="EBIT"    :value="$money($tot['ebit'])"    :vsPy="$g['ebit_pct']"    prefer="up" color="amber" />
        </div>

        <div class="bg-white rounded-xl border border-[#e8e4de] p-5 shadow-sm mb-6">
            <h2 class="text-sm font-semibold text-[#1e3d44] mb-1">Revenue · EBITDA · EBIT — monthly trend</h2>
            <p class="text-[11px] text-[#7c7466] mb-3">Solid = actuals · dashed = forecast, read directly from the P&amp;L Forecast for months not yet closed. Figures in {{ $ccy }}.</p>
            <div class="h-80"><canvas id="profTrend"></canvas></div>
        </div>

        <div class="bg-white rounded-xl border border-[#e8e4de] p-5 shadow-sm mb-6">
            <div class="flex items-start justify-between gap-3 flex-wrap mb-1">
                <h2 class="text-sm font-semibold text-[#1e3d44]">Unit economics per {{ $u }} — monthly</h2>
                @if (!$isFile)
                <label class="inline-flex items-center gap-2 text-[11px] font-medium text-[#5a6a70] cursor-pointer select-none">
                    <input type="checkbox" id="profExEmpty" class="rounded border-[#cbc7be] text-brand-600 focus:ring-brand-500">
                    Exclude empty containers
                </label>
                @endif
            </div>
            @if ($isFile)
            <p class="text-[11px] text-[#7c7466] mb-3">Revenue per file and cost per file, by month since January (closed months only — the month's actual revenue/cost ÷ files invoiced that month). Figures in {{ $ccy }}.</p>
            @else
            <p class="text-[11px] text-[#7c7466] mb-3">Revenue per scan and cost per scan, by month since January (closed months only — actual revenue/cost ÷ actual scans). Empty containers are scanned but earn no revenue; tick the box to exclude them from the denominator. Figures in {{ $ccy }}.</p>
            @endif
            <div class="h-72"><canvas id="profUnitMonthly"></canvas></div>
        </div>

        <div class="bg-white rounded-xl border border-[#e8e4de] p-5 shadow-sm mb-6">
            <h2 class="text-sm font-semibold text-[#1e3d44] mb-1">Revenue per day — monthly</h2>
            <p class="text-[11px] text-[#7c7466] mb-3">Monthly revenue ÷ calendar days in the month. Solid = actuals, dashed = forecast.</p>
            <div class="h-72"><canvas id="profRpd"></canvas></div>
        </div>

        @if (!empty($data['notes']))
            <div class="bg-[#f5f2ec] border border-[#e8e4de] text-[#7c7466] rounded-lg p-3 text-[11px]">
                <span class="font-semibold">Notes:</span> {{ implode(' ', $data['notes']) }}
            </div>
        @endif

        @push('scripts')
        <script>
        (function () {
            const trend = @json($data['trend']);
            const rpd   = @json($data['rev_per_day']);
            const thru  = +(@json($data['trend']['thru_month'] ?? 0)) || 0;

            const fmt = v => { v = Math.abs(+v || 0);
                return v >= 1e9 ? (v/1e9).toFixed(2)+'B' : v >= 1e6 ? (v/1e6).toFixed(1)+'M' : v >= 1e3 ? (v/1e3).toFixed(0)+'K' : Math.round(v); };
            const dashForecast = { borderDash: ctx => ctx.p0DataIndex >= thru - 1 ? [5,4] : undefined };
            const baseOpts = {
                responsive:true, maintainAspectRatio:false,
                interaction:{ mode:'index', intersect:false },
                plugins:{ legend:{ labels:{ font:{size:11}, usePointStyle:true } },
                          tooltip:{ backgroundColor:'#1e3d44', callbacks:{ label: c => c.dataset.label + ': ' + fmt(c.parsed.y) } } },
                scales:{ x:{ grid:{display:false}, ticks:{font:{size:10}} },
                         y:{ grid:{color:'#f1ede5'}, ticks:{font:{size:10}, callback:fmt} } }
            };
            const line = (label, data, color) => ({
                label, data, borderColor:color, backgroundColor:color,
                tension:0.3, borderWidth:2, pointRadius:2, pointHoverRadius:4, fill:false, segment: dashForecast,
            });

            new Chart(document.getElementById('profTrend'), {
                type:'line',
                data:{ labels: trend.labels, datasets:[
                    line('Revenue', trend.revenue, '#2f6f76'),
                    line('EBITDA',  trend.ebitda,  '#6a994e'),
                    line('EBIT',    trend.ebit,    '#d98c3f'),
                ]},
                options: baseOpts,
            });
            new Chart(document.getElementById('profRpd'), {
                type:'line',
                data:{ labels: rpd.labels, datasets:[
                    Object.assign(line('Revenue / day', rpd.values, '#2f6f76'), { fill:true, backgroundColor:'rgba(47,111,118,0.08)' }),
                ]},
                options: Object.assign({}, baseOpts, { plugins: Object.assign({}, baseOpts.plugins, { legend:{display:false} }) }),
            });

            const ups = @json($data['monthly_per_scan']);
            const unitL = @json($u);
            const upsChart = new Chart(document.getElementById('profUnitMonthly'), {
                type:'line',
                data:{ labels: ups.labels, datasets:[
                    { label:'Revenue / ' + unitL, data: ups.revenue, borderColor:'#2f6f76', backgroundColor:'#2f6f76', tension:0.3, borderWidth:2, pointRadius:3, pointHoverRadius:5, spanGaps:false, fill:false },
                    { label:'Cost / ' + unitL,    data: ups.cost,    borderColor:'#d98c3f', backgroundColor:'#d98c3f', tension:0.3, borderWidth:2, pointRadius:3, pointHoverRadius:5, spanGaps:false, fill:false },
                ]},
                options: baseOpts,
            });
            const exToggle = document.getElementById('profExEmpty');
            if (exToggle) exToggle.addEventListener('change', function () {
                const ex = this.checked;
                upsChart.data.datasets[0].data = ex ? ups.revenue_ex_empty : ups.revenue;
                upsChart.data.datasets[1].data = ex ? ups.cost_ex_empty    : ups.cost;
                upsChart.data.datasets[0].label = ex ? 'Revenue / scan (ex-empty)' : 'Revenue / scan';
                upsChart.data.datasets[1].label = ex ? 'Cost / scan (ex-empty)'    : 'Cost / scan';
                upsChart.update();
            });
        })();
        </script>
        @endpush
    @endif
    @includeWhen(!empty($deboursMargin), 'profitability-debours', ['dm' => $deboursMargin ?? null, 'year' => $year])
@else
    {{-- ====================== PROFIT & LOSS (existing) ====================== --}}
    @if ($error)
        <div class="bg-rose-50 border border-rose-200 text-rose-700 rounded-xl p-4 text-sm">{{ $error }}</div>
    @elseif ($data)
        @php $cur = $data['current'] ?? []; $ccy = $data['currency'] ?? 'USD'; @endphp

        <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-4 mb-6">
            <x-kpi title="Revenue"      :value="ea_money_short((float)($cur['revenue'] ?? 0), $ccy)" color="indigo"/>
            <x-kpi title="Gross Profit" :value="ea_money_short((float)($cur['gross_profit'] ?? 0), $ccy)"
                   :sub="'GM ' . number_format((float)($cur['gross_margin_pct'] ?? $cur['gross_margin'] ?? 0), 1) . '%'" color="emerald"/>
            <x-kpi title="EBITDA"       :value="ea_money_short((float)($cur['ebitda'] ?? 0), $ccy)"
                   :sub="number_format((float)($cur['ebitda_margin_pct'] ?? $cur['ebitda_margin'] ?? 0), 1) . '%'" color="indigo"/>
            <x-kpi title="EBIT"         :value="ea_money_short((float)($cur['ebit'] ?? 0), $ccy)"
                   :sub="number_format((float)($cur['ebit_margin_pct'] ?? $cur['ebit_margin'] ?? 0), 1) . '%'" color="amber"/>
            <x-kpi title="Net Profit"   :value="ea_money_short((float)($cur['net_profit'] ?? 0), $ccy)"
                   :sub="number_format((float)($cur['net_margin_pct'] ?? $cur['net_margin'] ?? 0), 1) . '%'"
                   :color="($cur['net_profit'] ?? 0) >= 0 ? 'emerald' : 'rose'"/>
            <x-kpi title="OpEx"         :value="ea_money_short((float)($cur['opex'] ?? 0), $ccy)" color="slate"/>
        </div>

        {{-- ====== P&L statement: 12 months, compare 2 months, actual vs budget ======
             Inline on purpose (the host can't compile a new partial at runtime). --}}
        @if ($stmtError ?? null)
            <div class="bg-warm-50 border border-warm-200 text-[#7a5a1a] rounded-xl p-4 text-sm">{{ $stmtError }}</div>
        @elseif (!empty($stmt))
        <div class="bg-white rounded-xl border border-[#e8e4de] p-5 shadow-sm">
            <div class="flex items-center gap-2 flex-wrap mb-3 text-[12px]">
                <h2 class="text-sm font-semibold text-[#1e3d44] mr-2">Profit &amp; loss statement · {{ $stmt['year'] }}</h2>
                <label class="text-[#7c7466]" for="plsView">View</label>
                <select id="plsView" class="border border-[#e8e4de] rounded px-2 py-1 text-[12px]">
                    <option value="all">12 months</option>
                    <option value="cmp">Compare 2 months</option>
                    <option value="bud">Actual vs budget</option>
                </select>
                <span id="plsCtl" class="inline-flex items-center gap-2">
                    <select id="plsA" class="border border-[#e8e4de] rounded px-2 py-1 text-[12px]"></select>
                    <span id="plsVs" class="text-[#7c7466]">vs</span>
                    <select id="plsB" class="border border-[#e8e4de] rounded px-2 py-1 text-[12px]"></select>
                    <select id="plsBasis" class="border border-[#e8e4de] rounded px-2 py-1 text-[12px]"></select>
                </span>
                <span class="ml-auto inline-flex items-center gap-1 bg-[#eef4f5] text-[#1e3d44] rounded px-2.5 py-1 text-[11px] font-semibold">
                    Figures in millions of {{ $stmt['currency'] }}
                </span>
            </div>
            <div id="plsWrap" class="relative">
                <div class="overflow-x-auto"><table id="plsTable" class="pls w-full"></table></div>
                <div id="plsTip" class="pls-tip"></div>
            </div>
            <p id="plsNote" class="text-[11px] text-[#7c7466] mt-3"></p>
        </div>

        @push('scripts')
        <style>
            .pls{border-collapse:collapse;font-size:12px}
            .pls td,.pls th{padding:5px 8px;border-bottom:1px solid #f1ede5;text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
            .pls th{font-weight:600;color:#7c7466;font-size:11px;background:#faf8f4}
            .pls td:first-child,.pls th:first-child{text-align:left;position:sticky;left:0;background:#fff}
            .pls th:first-child{background:#faf8f4}
            .pls tr.tot td{font-weight:700;background:#f5f2ec;color:#1e3d44}
            .pls tr.mg td{color:#7c7466;font-size:11px;font-style:italic}
            .pls tr.sub td:first-child{padding-left:24px;color:#5a6a70}
            .pls td[data-k]{cursor:help}
            .pls td[data-k]:hover{background:#eef4f5}
            .pls .up{color:#2f7d4f}.pls .dn{color:#b4432f}
            .pls-tip{position:absolute;display:none;z-index:30;background:#fff;border:1px solid #d8d2c6;border-radius:8px;padding:8px 10px;font-size:11px;min-width:300px;max-width:440px;box-shadow:0 6px 20px rgba(0,0,0,.10);pointer-events:none}
            .pls-tip table{width:100%;border-collapse:collapse}.pls-tip td{padding:2px 4px;vertical-align:top}
        </style>
        <script>
        (function () {
            const S = @json($stmt);
            const DRILL = @json(tenant_url('/profit-loss'));
            const M = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
            const Y = S.year, THRU = S.thru, DAYS = S.days, DIM = S.dim;
            const OL = S.opex_lines || [];
            const $ = id => document.getElementById(id);
            const KEYS = ['r','c','g','o','tc','e','int','da','nonop','pbt','tx','ni'];

            const fin = (r, c, sub, int, da, tx, oTot) => {
                const o = oTot !== undefined ? oTot : sub.reduce((a, b) => a + (b || 0), 0);
                const g = r - c, e = g - o, pbt = e - int - da;
                return { r, c, g, o, tc: c + o, sub, e, int, da, nonop: int + da, pbt, tx, ni: pbt - tx };
            };
            const act = {};
            for (let m = 1; m <= 12; m++) {
                const d = S.months[m] || S.months[String(m)] || {};
                act[m] = fin(+d.r || 0, +d.c || 0, (d.sub || []).map(Number), +d.int || 0, +d.da || 0, +d.tx || 0);
            }
            const B = S.budget;
            const bud = {};
            if (B) for (let m = 1; m <= 12; m++) {
                const d = B[m] || B[String(m)] || {};
                bud[m] = fin(+d.r || 0, +d.c || 0, OL.map(() => null), +d.int || 0, +d.da || 0, +d.tx || 0, +d.o || 0);
            }
            const sum = arr => {
                const o = {}; KEYS.forEach(k => o[k] = arr.reduce((t, d) => t + d[k], 0));
                o.sub = OL.map((_, j) => arr.some(d => d.sub[j] === null) ? null : arr.reduce((t, d) => t + d.sub[j], 0));
                return o;
            };
            const scale = (d, s) => { const o = {}; KEYS.forEach(k => o[k] = d[k] * s); o.sub = d.sub.map(x => x === null ? null : x * s); return o; };
            const rng = (a, b) => { const r = []; for (let i = a; i <= b; i++) r.push(i); return r; };
            const ytdA = m => sum(rng(1, m).map(i => act[i]));
            const budPer = (m, y) => {
                const pr = (m === THRU && DIM > 0) ? scale(bud[m], DAYS / DIM) : bud[m];
                return y ? sum(rng(1, m - 1).map(i => bud[i]).concat([pr])) : pr;
            };

            const last = THRU || 12;
            for (let m = 1; m <= 12; m++) {
                $('plsA').add(new Option(M[m-1] + ' ' + Y, m));
                $('plsB').add(new Option(M[m-1] + ' ' + Y, m));
            }
            $('plsA').value = last; $('plsB').value = Math.max(1, last - 1);
            if (!B) $('plsView').querySelector('option[value="bud"]').textContent = 'Actual vs budget (no budget uploaded)';

            const mn = v => (v === null || v === undefined) ? '–' : (v / 1e6).toLocaleString(undefined, { minimumFractionDigits: 1, maximumFractionDigits: 1 });
            const pct = (a, b) => b ? (a / b * 100).toFixed(1) + '%' : '–';
            const pad = n => String(n).padStart(2, '0');
            const monthEnd = m => new Date(Y, m, 0).getDate();
            const rangeOf = (m, ytd) => {
                const endDay = (m === THRU && DAYS) ? DAYS : monthEnd(m);
                return [ytd ? Y + '-01-01' : Y + '-' + pad(m) + '-01', Y + '-' + pad(m) + '-' + pad(endDay)];
            };

            let open = true, lastView = '';
            function render() {
                const v = $('plsView').value;
                if (v !== lastView) {
                    const bs = $('plsBasis'); bs.innerHTML = '';
                    (v === 'bud' ? [['m','Month to date'],['y','Year to date']] : [['m','Month only'],['y','Year to date']])
                        .forEach(o => bs.add(new Option(o[1], o[0])));
                    lastView = v;
                }
                $('plsCtl').style.visibility = v === 'all' ? 'hidden' : 'visible';
                $('plsB').style.display = v === 'cmp' ? '' : 'none';
                $('plsVs').style.display = v === 'cmp' ? '' : 'none';
                const y = $('plsBasis').value === 'y', a = +$('plsA').value;
                const cmp = v !== 'all' && !(v === 'bud' && !B);
                let cols, va = null, vb = null;
                if (v === 'cmp') {
                    const b = +$('plsB').value;
                    va = y ? ytdA(a) : act[a]; vb = y ? ytdA(b) : act[b];
                    cols = [{ h: (y ? 'YTD to ' : '') + M[a-1], d: va, m: a, y }, { h: (y ? 'YTD to ' : '') + M[b-1], d: vb, m: b, y }];
                } else if (v === 'bud') {
                    va = y ? ytdA(a) : act[a];
                    const lab = (y ? 'YTD to ' : (a === THRU ? 'MTD ' : '')) + M[a-1];
                    cols = [{ h: 'Actual ' + lab, d: va, m: a, y }];
                    if (B) { vb = budPer(a, y); cols.push({ h: 'Budget ' + lab, d: vb, m: a, bud: 1 }); }
                } else {
                    cols = rng(1, 12).map(i => ({ h: M[i-1], d: act[i], m: i, y: false, fut: THRU && i > THRU }))
                        .concat([{ h: 'YTD', d: ytdA(last), m: last, y: true }]);
                }

                let h = '<tr><th>Line</th>' + cols.map(c => '<th>' + c.h + '</th>').join('') + (cmp ? '<th>Var</th><th>Var %</th>' : '') + '</tr>';
                const row = (lbl, k, cls, cost, j) => {
                    const g = d => j === undefined ? d[k] : d.sub[j];
                    const tog = k === 'o' && cls === '';
                    const acc = j !== undefined ? OL[j].accounts : (['r','c','int','da','tx'].includes(k) || tog ? (S.accounts[k] || []) : null);
                    let s = '<tr class="' + (cls || '') + '"><td' + (tog ? ' id="plsTog" style="cursor:pointer"' : '') + '>' + (tog ? (open ? '▾ ' : '▸ ') : '') + lbl + '</td>';
                    s += cols.map(c => {
                        const val = g(c.d);
                        if (c.fut) return '<td>–</td>';
                        const drill = acc && acc.length && !c.bud && val ? ' data-k="' + k + '" data-acc="' + acc.join(',') + '" data-m="' + c.m + '" data-y="' + (c.y ? 1 : 0) + '" data-l="' + lbl.replace(/"/g, '&quot;') + '" data-h="' + c.h + '"' : '';
                        return '<td' + drill + '>' + mn(val) + '</td>';
                    }).join('');
                    if (cmp) {
                        const x = g(va), z = g(vb);
                        if (x === null || z === null) s += '<td>–</td><td>–</td>';
                        else {
                            const d = x - z, p = z ? d / Math.abs(z) * 100 : null, good = cost ? d <= 0 : d >= 0;
                            const cl = Math.abs(d) < 1 ? '' : (good ? 'up' : 'dn');
                            s += '<td class="' + cl + '">' + (d >= 0 ? '▲ ' : '▼ ') + mn(Math.abs(d)) + '</td><td class="' + cl + '">' + (p === null ? '–' : p.toFixed(1) + '%') + '</td>';
                        }
                    }
                    return s + '</tr>';
                };
                const mg = (lbl, k) => '<tr class="mg"><td>&nbsp;&nbsp;' + lbl + '</td>' + cols.map(c => '<td>' + (c.fut ? '–' : pct(c.d[k], c.d.r)) + '</td>').join('') +
                    (cmp ? '<td colspan="2">' + ((va.r && vb.r) ? ((va[k] / va.r - vb[k] / vb.r) * 100).toFixed(1) + ' pts' : '–') + '</td>' : '') + '</tr>';

                h += row('Revenue', 'r', 'tot') + row('Direct costs', 'c', '', 1) + row('Gross profit', 'g', 'tot') + mg('Gross margin', 'g')
                   + row('Operating expenditure', 'o', '', 1);
                if (open) OL.forEach((x, j) => h += row(x.label, 'o', 'sub', 1, j));
                h += row('Total operating costs', 'tc', 'tot', 1) + row('Operating profit (EBITDA)', 'e', 'tot') + mg('EBITDA margin', 'e')
                   + row('Interest (net)', 'int', '', 1) + row('Depreciation and amortisation', 'da', '', 1) + row('Total non-operating', 'nonop', 'tot', 1)
                   + row('Profit before tax', 'pbt', 'tot') + mg('PBT margin', 'pbt') + row('Tax', 'tx', '', 1)
                   + row('Net income', 'ni', 'tot') + mg('Net margin', 'ni');
                $('plsTable').innerHTML = h;
                const t = $('plsTog'); if (t) t.onclick = () => { open = !open; render(); };

                let note = 'Total operating costs = direct costs + operating expenditure. Interest is financial expense (67) net of financial income (77). Hover an actual amount to see the transactions that make up 85% of it.';
                if (v === 'bud' && !B) note = 'No budget is uploaded for ' + Y + '. Upload one on the Budget page to compare.';
                else if (v === 'bud' && a === THRU && DIM) note += ' ' + M[a-1] + ' budget is prorated to ' + DAYS + ' of ' + DIM + ' days.';
                if (v === 'bud' && B) note += ' The budget has no split of operating expenditure, so its lines show –.';
                $('plsNote').textContent = note;
            }

            // Hover drill-down
            const tip = $('plsTip'), wrap = $('plsWrap'), memo = {};
            let cur = null;
            const esc = s => String(s == null ? '' : s).replace(/[&<>"]/g, c => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;' })[c]);
            function place(td) {
                const wr = wrap.getBoundingClientRect(), tr = td.getBoundingClientRect();
                let x = tr.left - wr.left; if (x + 440 > wr.width) x = Math.max(0, wr.width - 440);
                tip.style.left = x + 'px'; tip.style.top = (tr.bottom - wr.top + 4) + 'px';
            }
            function show(td, html) { tip.innerHTML = html; tip.style.display = 'block'; place(td); }
            $('plsTable').addEventListener('mouseover', e => {
                const td = e.target.closest('td[data-k]');
                if (!td) { tip.style.display = 'none'; cur = null; return; }
                if (cur === td) return; cur = td;
                const m = +td.dataset.m, [from, to] = rangeOf(m, td.dataset.y === '1');
                const side = td.dataset.k === 'r' ? 'credit' : 'debit';
                const head = '<div style="font-weight:600;margin-bottom:4px;color:#1e3d44">' + esc(td.dataset.l) + ' · ' + esc(td.dataset.h) + '</div>';
                const key = td.dataset.acc + '|' + from + '|' + to + '|' + side;
                const draw = r => {
                    if (!r || r.error) return head + '<div style="color:#b4432f">' + esc(r && r.error || 'Could not load transactions') + '</div>';
                    if (!r.lines.length) return head + '<div style="color:#7c7466">No posted transactions.</div>';
                    let s = head + '<table>';
                    r.lines.forEach(l => {
                        s += '<tr><td style="color:#7c7466">' + esc(l.date) + '</td><td>' + esc(l.who) + (l.what ? '<div style="color:#8a8578">' + esc(l.what) + '</div>' : '') +
                             '<div style="color:#a09d95">' + esc(l.ref) + '</div></td><td style="text-align:right;font-weight:600">' + mn(l.amount) + '</td><td style="text-align:right;color:#7c7466">' + (l.cum_pct === null ? '' : Math.round(l.cum_pct) + '%') + '</td></tr>';
                    });
                    const last = r.lines[r.lines.length - 1].cum_pct;
                    s += '</table><div style="color:#7c7466;margin-top:4px">' + r.lines.length + ' transactions = ' + (last === null ? '–' : Math.round(last) + '%') + ' of ' + mn(r.total) +
                         (!r.reached && r.more ? ' · +' + r.more + ' more needed to reach 85%' : '') + '</div>';
                    return s;
                };
                if (memo[key]) { show(td, draw(memo[key])); return; }
                show(td, head + '<div style="color:#7c7466">Loading transactions…</div>');
                const u = DRILL + (DRILL.includes('?') ? '&' : '?') + 'drill=1&side=' + side + '&from=' + from + '&to=' + to + '&acc=' + encodeURIComponent(td.dataset.acc);
                fetch(u, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                    .then(r => r.json()).catch(() => ({ error: 'Could not load transactions' }))
                    .then(r => { if (!r.error) memo[key] = r; if (cur === td) show(td, draw(r)); });
            });
            $('plsTable').addEventListener('mouseleave', () => { tip.style.display = 'none'; cur = null; });

            ['plsView','plsA','plsB','plsBasis'].forEach(id => $(id).addEventListener('change', render));
            render();
        })();
        </script>
        @endpush
        @endif
    @endif
@endif
@endsection
