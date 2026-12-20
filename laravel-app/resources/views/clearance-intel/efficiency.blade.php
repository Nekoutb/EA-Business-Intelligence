@extends('layouts.app')
@section('title', 'Clearance · ' . $title)
@section('page-title', 'Clearance Intelligence')
@section('content')
@include('clearance-intel._shell')
@if ($data)
    @php
        $T = $data['trends']; $B = $data['breakdowns'];
        $card = 'bg-white rounded-xl border border-[#e8e4de] p-4 shadow-sm';
        $h3 = 'text-[13px] font-semibold text-[#1e3d44]';
        $note = 'text-[11px] text-[#7c7466] mb-2';
        $th = 'px-2 py-2 text-[10px] font-semibold uppercase tracking-wide text-[#8a8578]';
        $td = 'px-2 py-1.5 text-[12px] text-[#2d3748]';
        $d1 = fn ($v) => $v === null ? '—' : number_format((float) $v, 1);
    @endphp
    @php $TT = $data['ttc'] ?? null; $DW = $data['delay_window'] ?? null; @endphp
    @if ($TT && $DW)
    <div class="{{ $card }} mb-5" id="ttc">
        <div class="flex flex-wrap items-start justify-between gap-3 mb-1">
            <div>
                <h3 class="{{ $h3 }}">Délai de clôture et retard par étape</h3>
                <p class="text-[15px] font-semibold text-[#1e3d44] mt-1" id="ttcHead"></p>
            </div>
            <form id="ttcForm" class="flex items-center gap-2 text-[12px]">
                <label for="ttcTarget" class="text-[#7c7466]">Objectif de délai de clôture</label>
                <input id="ttcTarget" type="number" min="0.1" step="0.5" value="{{ rtrim(rtrim(number_format($ttcTarget ?? 45, 1, '.', ''), '0'), '.') }}" class="w-20 border border-[#e8e4de] rounded-md px-2 py-1 text-right">
                <span class="text-[#7c7466]">jours</span>
                <button type="submit" class="border border-[#1e3d44] text-[#1e3d44] rounded-md px-2 py-1">Enregistrer</button>
                <span id="ttcSaved" class="text-[11px] text-[#7c7466]"></span>
            </form>
        </div>
        <p class="text-[11px] text-[#7c7466] mb-3">Délai de clôture = jours entre l'ouverture du dossier par le Service Client et sa clôture (facturé et clôturé). Retard moyen par étape = jours de dépassement par étape du workflow, une étape dans les délais comptant 0. Plus bas = mieux. <span id="ttcMode"></span></p>
        <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4" id="ttcTiles"></div>
        <div class="text-[12px] font-semibold text-[#1e3d44]">Délai de clôture</div>
        <div class="h-60 mb-3"><canvas id="ttcChart" aria-label="Délai de clôture"></canvas></div>
        <div class="text-[12px] font-semibold text-[#1e3d44]">Retard moyen par étape</div>
        <div class="h-32 mb-4"><canvas id="delayChart" aria-label="Retard moyen par étape"></canvas></div>
        <div class="grid lg:grid-cols-2 gap-6">
            <div>
                <h4 class="text-[13px] font-semibold text-[#1e3d44]">Où se perdent les jours</h4>
                <p class="text-[11px] text-[#7c7466] mb-2">Part de chaque étape dans le retard total de la période ({{ \Illuminate\Support\Carbon::parse($DW['from'])->format('d/m/Y') }} – {{ \Illuminate\Support\Carbon::parse($DW['to'])->format('d/m/Y') }}), avec son retard moyen.</p>
                <div id="ttcSteps"></div>
            </div>
            <div>
                <h4 class="text-[13px] font-semibold text-[#1e3d44]">Files d'attente, triées par montant bloqué</h4>
                <p class="text-[11px] text-[#7c7466] mb-2">Ancienneté : <span style="color:#3B6D11">■</span> 0–15 j <span style="color:#97C459">■</span> 16–30 <span style="color:#EF9F27">■</span> 31–40 <span style="color:#D85A30">■</span> 41–60 <span style="color:#E24B4A">■</span> 61–70 <span style="color:#791F1F">■</span> &gt; 70 j · cliquez pour la liste.</p>
                <div id="ttcQueues"></div>
            </div>
        </div>
    </div>
    <script>
    (function () {
        const TT = @json($TT), DW = @json($DW), WLQ = @json(array_values(($data['worklist']['queues'] ?? []))), POST = @json(tenant_url('/clearance/kpis')), CSRF = @json(csrf_token());
        let target = {{ (float) ($ttcTarget ?? 45) }};
        const esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
        const dur = v => v === null || v === undefined ? '—' : (Math.abs(v) < 1 ? Math.round(v * 24) + ' h' : Number(v).toLocaleString('fr-FR', {maximumFractionDigits: 1}) + ' j');
        const nf = v => Math.round(v).toLocaleString('fr-FR');
        const avgOf = pts => { let s = 0, n = 0; pts.forEach(p => { if (p.avg_ttc !== null) { s += p.avg_ttc * p.count; n += p.count; } }); return n ? s / n : null; };
        const P = DW.daily ? DW.points.filter(p => !p.future) : TT.months.map(m => ({label: m.label, avg_ttc: m.avg_ttc, median_ttc: m.median_ttc, count: m.count, delay_score: m.delay_score, steps: m.steps}));
        const ttcWin = DW.daily ? avgOf(P) : TT.ttc_12m, last = TT.months[TT.months.length - 1], prev = TT.months[TT.months.length - 2];
        const stuck = WLQ.filter(q => q.key !== 'loss').reduce((s, q) => s + Math.max(0, q.amount), 0);
        document.getElementById('ttcMode').textContent = DW.daily ? 'Vue journalière du mois (dimanches exclus).' : 'Vue mensuelle sur 12 mois — filtrez un mois pour la vue journalière.';
        let tChart;
        function tiles() {
            const gap = ttcWin === null ? null : ttcWin - target;
            const top = DW.steps[0];
            document.getElementById('ttcHead').textContent = `Délai de clôture : ${dur(ttcWin)} ${DW.daily ? 'sur le mois' : 'sur 12 mois'}, objectif ${dur(target)}.` + (top && top.contribution > 0 ? ` Le retard vient surtout de « ${top.label} ».` : '');
            const t = (l, v, sub, bg, fg, cls) => `<div class="rounded-lg p-3" style="background:${bg}"><div class="text-[11px]" style="color:${fg}">${l}</div><div class="text-[22px] font-semibold tabular-nums" style="color:${fg}">${v}</div><div class="text-[11px] ${cls || ''}" style="${cls ? '' : 'color:' + fg}">${sub}</div></div>`;
            const over = gap !== null && gap > 0;
            document.getElementById('ttcTiles').innerHTML =
                t(DW.daily ? 'Délai de clôture — mois filtré' : 'Délai de clôture — 12 mois', dur(ttcWin), gap === null ? '—' : (over ? '▲ ' + dur(gap) + ' au-dessus de l\'objectif' : '▼ ' + dur(-gap) + ' sous l\'objectif'), over ? '#FCEBEB' : '#EAF3DE', over ? '#791F1F' : '#27500A')
                + t('Délai de clôture — mois en cours', last.count ? dur(last.avg_ttc) : '<span class="text-[15px]">Aucun dossier clôturé</span>', prev && prev.avg_ttc !== null ? 'mois précédent : ' + dur(prev.avg_ttc) : '', '#E1F5EE', '#085041')
                + t('Retard moyen par étape — période', dur(DW.score), DW.measured + ' étape(s) mesurée(s)', '#FAEEDA', '#633806')
                + t('Montant bloqué (files d\'attente)', nf(stuck / 1e6) + ' M', 'FCFA, hors dossiers déficitaires', '#EEEDFE', '#3C3489');
        }
        function panels() {
            const max = Math.max(...DW.steps.map(s => s.contribution), 0.0001);
            document.getElementById('ttcSteps').innerHTML = DW.steps.length ? DW.steps.slice(0, 10).map((s, i) => `<div class="grid grid-cols-[1fr_auto] gap-2 items-center text-[12px] my-1.5" title="${s.n} étape(s), ${s.late_pct} % en retard, retard moyen ${dur(s.avg_late)}">
                <div><div class="text-[#2d3748] leading-tight">${esc(s.label)}</div><div class="h-3 rounded mt-0.5" style="width:${Math.max(2, 100 * s.contribution / max)}%;background:${['#D85A30', '#F0997B', '#F0997B', '#F5C4B3'][Math.min(i, 3)]}"></div></div>
                <div class="text-right tabular-nums w-24"><div class="font-semibold">${dur(s.contribution)}</div><div class="text-[10px] text-[#8a8578]">moy. ${dur(s.avg_late)}</div></div></div>`).join('')
                : '<p class="text-[12px] text-[#8a8578]">Aucune étape mesurée sur la période.</p>';
            const C = ['#3B6D11', '#97C459', '#EF9F27', '#D85A30', '#E24B4A', '#791F1F'];
            const qs = WLQ.filter(q => q.key !== 'loss' && q.count).sort((a, b) => b.amount - a.amount);
            document.getElementById('ttcQueues').innerHTML = qs.length ? qs.map(q => { const tot = q.buckets.reduce((a, b) => a + b, 0) || 1;
                return `<button type="button" data-goq="${q.key}" class="w-full grid grid-cols-[170px_1fr_70px_40px] gap-2 items-center text-[12px] my-1.5 text-left hover:bg-[#faf9f6] rounded">
                    <span class="leading-tight">${esc(q.label)}</span><span class="flex h-3 rounded overflow-hidden">${q.buckets.map((n, i) => n ? `<span style="width:${100 * n / tot}%;background:${C[i]}"></span>` : '').join('')}</span>
                    <span class="text-right tabular-nums">${q.amount_label !== '—' ? nf(q.amount / 1e6) + ' M' : '—'}</span><span class="text-right tabular-nums text-[#7c7466]">${q.count}</span></button>`; }).join('')
                : '<p class="text-[12px] text-[#8a8578]">Rien en attente.</p>';
        }
        document.getElementById('ttcQueues').addEventListener('click', e => {
            const b = e.target.closest('[data-goq]'); if (!b) return;
            const tile = document.querySelector('#wlTiles [data-q="' + b.dataset.goq + '"]');
            if (tile) { tile.click(); document.getElementById('wl').scrollIntoView({behavior: 'smooth'}); }
        });
        function charts() {
            if (!window.Chart) return setTimeout(charts, 200);
            const labels = P.map(p => p.label), small = P.map(p => p.count > 0 && p.count < 5);
            tChart = new Chart(document.getElementById('ttcChart'), {type: 'line',
                data: {labels, datasets: [
                    {label: 'Délai de clôture', data: P.map(p => p.avg_ttc), borderColor: '#0F6E56', backgroundColor: 'rgba(159,225,203,0.45)', fill: 'origin', borderWidth: 3, tension: .3, spanGaps: true,
                     pointRadius: 5, pointBorderWidth: 2,
                     pointBorderColor: P.map(p => p.avg_ttc !== null && p.avg_ttc > target ? '#E24B4A' : '#639922'),
                     pointBackgroundColor: P.map((p, i) => small[i] ? '#ffffff' : (p.avg_ttc !== null && p.avg_ttc > target ? '#E24B4A' : '#639922'))},
                    {label: 'Objectif', data: labels.map(() => target), borderColor: '#E24B4A', borderDash: [6, 4], borderWidth: 1.5, pointRadius: 0, fill: 'end', backgroundColor: 'rgba(252,235,235,0.55)'}]},
                options: {maintainAspectRatio: false, interaction: {mode: 'index', intersect: false},
                    plugins: {legend: {display: false}, tooltip: {callbacks: {label: c => c.datasetIndex ? 'Objectif : ' + dur(c.raw) : 'Délai de clôture : ' + dur(c.raw), afterBody: it => { const p = P[it[0].dataIndex]; return p.count + ' dossier(s) clôturé(s)' + (p.median_ttc !== null && p.median_ttc !== undefined ? ' · médiane ' + dur(p.median_ttc) : '') + (p.count && p.count < 5 ? ' · peu de dossiers, à lire avec prudence' : ''); }}}},
                    scales: {y: {beginAtZero: true, title: {display: true, text: 'jours'}}}}});
            new Chart(document.getElementById('delayChart'), {type: 'line',
                data: {labels, datasets: [{label: 'Retard moyen par étape', data: P.map(p => p.delay_score), borderColor: '#BA7517', backgroundColor: 'rgba(250,199,117,0.5)', fill: 'origin', pointBackgroundColor: '#BA7517', borderWidth: 2.5, tension: .3, pointRadius: 3, spanGaps: true}]},
                options: {maintainAspectRatio: false, plugins: {legend: {display: false}, tooltip: {callbacks: {label: c => 'Retard moyen : ' + dur(c.raw) + ' · ' + P[c.dataIndex].steps + ' étape(s)'}}},
                    scales: {y: {beginAtZero: true, ticks: {callback: v => dur(v)}}}}});
        }
        document.getElementById('ttcForm').addEventListener('submit', e => {
            e.preventDefault();
            const v = parseFloat(String(document.getElementById('ttcTarget').value).replace(',', '.')), msg = document.getElementById('ttcSaved');
            if (!(v > 0)) { msg.textContent = 'Saisissez un nombre de jours supérieur à 0.'; msg.className = 'text-[11px] text-rose-700'; return; }
            const fd = new FormData(); fd.append('_token', CSRF); fd.append('ttc_target', v);
            fetch(POST, {method: 'POST', body: fd, headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}})
                .then(r => r.ok ? r.json() : r.json().catch(() => ({})).then(j => Promise.reject(j.message || ('Erreur ' + r.status)))).then(() => {
                    target = v; msg.textContent = 'Objectif enregistré'; msg.className = 'text-[11px] text-emerald-700'; tiles();
                    if (tChart) { const c = P.map(p => p.avg_ttc !== null && p.avg_ttc > target ? '#E24B4A' : '#639922');
                        tChart.data.datasets[1].data = tChart.data.labels.map(() => target); tChart.data.datasets[0].pointBorderColor = c;
                        tChart.data.datasets[0].pointBackgroundColor = c.map((x, i) => P[i].count > 0 && P[i].count < 5 ? '#ffffff' : x); tChart.update(); }
                }).catch(m => { msg.textContent = typeof m === 'string' ? m : 'Objectif non enregistré. Réessayez.'; msg.className = 'text-[11px] text-rose-700'; });
        });
        tiles(); panels(); charts();
    })();
    </script>
    @endif

    @php $WL = $data['worklist'] ?? null; @endphp
    @if ($WL)
    <div class="{{ $card }} mb-5" id="wl">
        <div class="flex flex-wrap items-baseline justify-between gap-2 mb-3">
            <div>
                <h3 class="{{ $h3 }}">Ce qui bloque maintenant — dossier par dossier</h3>
                <p class="text-[11px] text-[#7c7466]">Situation au {{ \Illuminate\Support\Carbon::parse($WL['as_of'])->format('d/m/Y') }} (données extraites {{ $data['extracted'] }}), indépendante du filtre de période. Cliquez une tuile, une tranche d'âge, puis un dossier pour son détail.</p>
            </div>
            <div class="flex gap-2 items-center">
                <select id="wlClient" class="text-[12px] border border-[#e8e4de] rounded-md px-2 py-1"><option value="">Tous les clients</option>@foreach ($WL['clients'] as $c)<option>{{ $c['client'] }}</option>@endforeach</select>
                <button type="button" id="wlCsv" class="text-[12px] border border-[#e8e4de] rounded-md px-2 py-1 hover:bg-[#faf9f6]">Exporter (CSV)</button>
            </div>
        </div>
        <div id="wlTiles" class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-5 gap-2 mb-1"></div>
        <p class="text-[10px] text-[#8a8578] mb-4">Couleur selon le plus ancien : vert ≤ 15 j · orange 16–40 j · rouge &gt; 40 j. Survolez une tuile pour sa définition, un point de la courbe pour le relevé du jour (10 derniers jours).</p>
        <h4 class="text-[13px] font-semibold text-[#1e3d44]" id="wlTitle"></h4>
        <p class="text-[11px] text-[#7c7466] mb-2" id="wlDef"></p>
        <div id="wlPeople" class="mb-3"></div>
        <div class="overflow-x-auto mb-3"><table class="w-full" id="wlAge"></table></div>
        <div class="overflow-x-auto"><table class="w-full" id="wlList"></table></div>
        <p class="text-[11px] text-[#8a8578] mt-1" id="wlMore"></p>

        <h4 class="text-[13px] font-semibold text-[#1e3d44] mt-5 mb-1">Synthèse par client</h4>
        <p class="text-[11px] text-[#7c7466] mb-2">Nombre d'éléments par file d'attente. Cliquez un client pour filtrer la page.</p>
        <div class="overflow-x-auto"><table class="w-full" id="wlClients"></table></div>
    </div>
    <script>
    (function () {
        const WL = @json($WL), FILE = @json(tenant_url('/clearance/files/')), NOTES = @json((object) ($followups ?? [])), HIST = @json((object) ($queueHistory ?? [])), POST = @json(tenant_url('/clearance/kpis')), CSRF = @json(csrf_token());
        let open = null;
        const Q = Object.values(WL.queues), B = WL.buckets;
        const BL = ['0–15 j', '16–30 j', '31–40 j', '41–60 j', '61–70 j', '> 70 j'];
        const LIM = [[0,15],[16,30],[31,40],[41,60],[61,70],[71,1e9]];
        const nf = v => Math.round(v).toLocaleString('fr-FR');
        const esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
        const rag = a => a === null ? 'bg-slate-100 text-slate-600' : a > 40 ? 'bg-rose-50 text-rose-700' : a > 15 ? 'bg-amber-50 text-amber-700' : 'bg-emerald-50 text-emerald-700';
        const th = 'px-2 py-2 text-[10px] font-semibold uppercase tracking-wide text-[#8a8578]', td = 'px-2 py-1.5 text-[12px] text-[#2d3748] border-t border-[#f1ede5]';
        let cur = Q.find(q => q.count) ? Q.find(q => q.count).key : Q[0].key, bk = null, client = '', limit = 50;
        const rowsOf = q => WL.queues[q].rows.filter(r => !client || r.client === client);
        function stats(q) {
            const r = rowsOf(q), b = [0,0,0,0,0,0]; let old = null, nd = 0, amt = 0;
            r.forEach(x => { amt += x.amount; if (x.age === null) { nd++; return; } let i = 0; while (i < B.length && x.age > B[i]) i++; b[i]++; old = Math.max(old ?? 0, x.age); });
            return {n: r.length, amt, old, b, nd};
        }
        // 10-day trend of a queue: one point per day, hover a point for the day's figures.
        const spark = k => { const h = HIST[k] || []; if (!h.length) return '<div class="text-[10px] text-[#8a8578] mt-1">Évolution : dès le prochain relevé</div>';
            const W = 132, H = 28, mx = Math.max(...h.map(p => p.n)), mn = Math.min(...h.map(p => p.n)), sp = Math.max(1, mx - mn), bw = h.length > 1 ? W / (h.length - 1) : W;
            const xy = h.map((p, i) => [h.length > 1 ? 4 + i * (W - 8) / (h.length - 1) : W / 2, H - 5 - (p.n - mn) / sp * (H - 10)]);
            return `<svg viewBox="0 0 ${W} ${H}" width="${W}" height="${H}" class="mt-1 block" role="img" aria-label="Évolution sur ${h.length} jour(s)">`
                + (h.length > 1 ? `<polyline points="${xy.map(p => p[0].toFixed(1) + ',' + p[1].toFixed(1)).join(' ')}" fill="none" stroke="#1e3d44" stroke-width="1.5"/>` : '')
                + xy.map((p, i) => `<circle cx="${p[0].toFixed(1)}" cy="${p[1].toFixed(1)}" r="${i === xy.length - 1 ? 2.6 : 1.8}" fill="${i === xy.length - 1 ? '#BA7517' : '#1e3d44'}"/><rect x="${(p[0] - bw / 2).toFixed(1)}" y="0" width="${bw.toFixed(1)}" height="${H}" fill="transparent"><title>${esc(h[i].d)} : ${h[i].n} élément(s) · ${nf(h[i].a)} FCFA</title></rect>`).join('')
                + `</svg><div class="text-[10px] text-[#8a8578]">${h.length} dernier(s) jour(s) relevé(s), tous clients</div>`; };
        // Under « Approbations en attente »: what waits on each employee, as their own
        // My Tasks in the clearance application lists it. Click a name for the list.
        let who = null, pLimit = 50;
        function people() {
            const el = document.getElementById('wlPeople');
            if (cur !== 'approvals') { el.innerHTML = ''; return; }
            const PP = WL.people;
            if (!PP) { el.innerHTML = `<div class="text-[11px] text-[#8a8578] border border-dashed border-[#e8e4de] rounded-md p-2">Détail par employé : indisponible tant que l'application de dédouanement ne transmet pas la liste des tâches de chacun.</div>`; return; }
            const tot = PP.actions.length;
            let h = `<div class="rounded-lg border border-[#e8e4de] p-2.5"><div class="text-[12px] font-semibold text-[#1e3d44]">En attente par employé — ${tot} action(s) dans « Mes tâches », toutes files confondues</div>
                <div class="text-[11px] text-[#7c7466] mb-2">Ce que chaque employé a à approuver ou à faire dans l'application. Une action qui revient à un rôle figure chez chaque titulaire du rôle. Cliquez sur un nom.</div>
                <div class="flex flex-wrap gap-1.5">` + PP.people.map((p, i) => `<button type="button" data-p="${i}" class="text-[11px] rounded-md border px-2 py-1 ${who === i ? 'border-[#1e3d44] bg-[#f3efe7] font-semibold' : 'border-[#e8e4de] hover:bg-[#faf9f6]'}">${esc(p.name)} <span class="tabular-nums px-1 rounded ${rag(p.oldest)}">${p.n}</span></button>`).join('') + `</div>`;
            if (who !== null && PP.people[who]) {
                const p = PP.people[who], items = p.idx.map(i => PP.actions[i]), shown = items.slice(0, pLimit);
                h += `<div class="text-[12px] font-semibold text-[#1e3d44] mt-3">${esc(p.name)} — ${p.n} action(s)${p.amount ? ', ' + nf(p.amount) + ' FCFA' : ''}</div>
                    <div class="overflow-x-auto"><table class="w-full"><thead class="bg-[#faf9f6]"><tr><th class="${th} text-left">Action à mener</th><th class="${th} text-left">Dossier</th><th class="${th} text-left">Client</th><th class="${th} text-left">Depuis</th><th class="${th} text-right">Âge (j)</th><th class="${th} text-right">Montant</th><th class="${th} text-left">Détail</th></tr></thead>`
                    + shown.map(x => `<tr><td class="${td} font-semibold">${esc(x.action)}</td><td class="${td}">${x.file_id ? `<a class="text-brand-700 hover:underline" href="${FILE}${x.file_id}">${esc(x.file)}</a>` : esc(x.file)}</td><td class="${td}">${esc(x.client)}</td><td class="${td}">${esc(x.date)}</td>
                        <td class="${td} text-right"><span class="text-[11px] px-1.5 py-0.5 rounded ${rag(x.age)}">${x.age ?? '—'}</span></td><td class="${td} text-right tabular-nums">${x.amount ? nf(x.amount) : '—'}</td><td class="${td} whitespace-normal">${esc(x.detail)}</td></tr>`).join('')
                    + `</table></div>` + (items.length > pLimit ? `<div class="text-[11px] text-[#7c7466] mt-1">${pLimit} sur ${items.length} affichées · <button type="button" id="wlPAll" class="underline">tout afficher</button></div>` : '');
            }
            el.innerHTML = h + `</div>`;
        }
        document.getElementById('wlPeople').addEventListener('click', e => {
            const t = e.target.closest('[data-p],#wlPAll'); if (!t) return;
            if (t.id === 'wlPAll') pLimit = 1e9; else { who = who === +t.dataset.p ? null : +t.dataset.p; pLimit = 50; }
            people();
        });
        function draw() {
            people();
            document.getElementById('wlTiles').innerHTML = Q.map((q, i) => { const s = stats(q.key);
                return `<button type="button" data-q="${q.key}" title="${esc(q.definition)}" class="text-left rounded-lg border p-2.5 ${q.key === cur ? 'border-[#1e3d44] ring-1 ring-[#1e3d44]' : 'border-[#e8e4de] hover:bg-[#faf9f6]'}">
                    <div class="text-[11px] text-[#7c7466] leading-tight min-h-[28px]">${i + 1} · ${esc(q.label)}</div>
                    <div class="text-[20px] font-semibold text-[#1e3d44] tabular-nums">${s.n}</div>
                    <div class="text-[11px] text-[#7c7466] tabular-nums">${q.amount_label !== '—' ? nf(s.amt) + ' FCFA' : '&nbsp;'}</div>
                    <span class="inline-block mt-1 text-[10px] px-1.5 py-0.5 rounded ${rag(s.old)}">${s.n ? (s.old === null ? 'date manquante' : 'plus ancien ' + s.old + ' j') : 'rien en attente'}</span>${spark(q.key)}</button>`; }).join('');
            const q = WL.queues[cur], s = stats(cur);
            document.getElementById('wlTitle').textContent = q.label + (client ? ' — ' + client : '');
            document.getElementById('wlDef').textContent = q.definition;
            document.getElementById('wlAge').innerHTML = `<thead class="bg-[#faf9f6]"><tr>${BL.map(l => `<th class="${th} text-right">${l}</th>`).join('')}${s.nd ? `<th class="${th} text-right">Date manquante</th>` : ''}<th class="${th} text-right">Total</th></tr></thead>
                <tr>${s.b.map((n, i) => `<td class="${td} text-right tabular-nums"><button type="button" data-b="${i}" class="${bk === i ? 'font-bold underline' : ''} ${i >= 3 && n ? 'text-rose-700' : ''} hover:underline">${n}</button></td>`).join('')}${s.nd ? `<td class="${td} text-right">${s.nd}</td>` : ''}<td class="${td} text-right font-semibold">${s.n}</td></tr>`;
            let r = rowsOf(cur);
            if (bk !== null) r = r.filter(x => x.age !== null && x.age >= LIM[bk][0] && x.age <= LIM[bk][1]);
            const shown = r.slice(0, limit);
            const nc = k => (NOTES[k] || []).length;
            const nk = x => x.file_id ? 'f:' + x.file_id : x.key; // a note follows its file across queues
            document.getElementById('wlList').innerHTML = `<thead class="bg-[#faf9f6]"><tr><th class="${th} text-left">Dossier</th><th class="${th} text-left">Client</th><th class="${th} text-left">Origine</th><th class="${th} text-left">Date</th><th class="${th} text-right">Âge (j)</th><th class="${th} text-right">${esc(q.amount_label)}</th><th class="${th} text-left">Doit agir</th><th class="${th} text-left">Détail / motif</th><th class="${th} text-left">Situation actuelle</th><th class="${th} text-left">Suivi</th></tr></thead>`
                + (shown.length ? shown.map(x => `<tr><td class="${td} font-semibold">${x.file_id ? `<a class="text-brand-700 hover:underline" href="${FILE}${x.file_id}">${esc(x.file)}</a>` : esc(x.file)}</td><td class="${td}">${esc(x.client)}</td><td class="${td}"><span class="text-[10px] px-1.5 py-0.5 rounded ${x.origin === 'Legacy' ? 'bg-slate-100 text-slate-600' : 'bg-sky-50 text-sky-700'}">${x.origin === 'Legacy' ? 'Legacy' : (x.origin === 'Odoo' ? 'Odoo' : '—')}</span></td><td class="${td} whitespace-nowrap">${esc(x.date)}</td>
                    <td class="${td} text-right"><span class="text-[11px] px-1.5 py-0.5 rounded ${rag(x.age)}">${x.age ?? '—'}</span></td><td class="${td} text-right tabular-nums ${x.amount < 0 ? 'text-rose-700' : ''}">${x.amount ? nf(x.amount) : '—'}</td>
                    <td class="${td}">${esc(x.who)}</td><td class="${td} whitespace-normal">${esc(x.detail)}${x.note ? `<div class="text-[11px] text-[#5b5348] mt-0.5">Commentaire : « ${esc(x.note)} »</div>` : ''}</td>
                    <td class="${td} whitespace-normal min-w-[180px]">${esc(x.now || '—')}</td>
                    <td class="${td} min-w-[260px]">${(() => { const ns = NOTES[nk(x)] || [], l = ns[ns.length - 1];
                        return (l ? `<div class="text-[11px] text-[#5b5348] mb-1 whitespace-normal" title="${esc(ns.map(n => n.at + ' · ' + n.by + ' : ' + n.text).join('\n'))}"><span class="text-[#8a8578]">${esc(l.at)} · ${esc(l.by)} :</span> ${esc(l.text)}${ns.length > 1 ? ` <span class="text-[#8a8578]">(+${ns.length - 1})</span>` : ''}</div>` : '')
                        + `<div class="flex gap-1"><input data-ni="${esc(x.key)}" maxlength="2000" class="flex-1 min-w-0 text-[12px] border border-[#e8e4de] rounded-md px-2 py-0.5" placeholder="Note de suivi…">
                        <button type="button" data-save="${esc(x.key)}" data-fid="${x.file_id || ''}" data-fn="${esc(x.file)}" class="text-[11px] border border-[#1e3d44] text-[#1e3d44] rounded-md px-2">Enregistrer</button></div>`; })()}</td></tr>`).join('')
                : `<tr><td colspan="10" class="${td} text-[#8a8578] py-4">Rien dans cette sélection.</td></tr>`);
            document.getElementById('wlMore').innerHTML = r.length > limit ? `${limit} sur ${r.length} affichés · <button type="button" id="wlAll" class="underline">tout afficher</button>` : (bk !== null ? `Tranche ${BL[bk]} — cliquez à nouveau la tranche pour tout voir.` : '');
            const keys = Q.map(q => q.key);
            document.getElementById('wlClients').innerHTML = `<thead class="bg-[#faf9f6]"><tr><th class="${th} text-left">Client</th>${Q.map((q, i) => `<th class="${th} text-right" title="${esc(q.label)}">${i + 1}</th>`).join('')}<th class="${th} text-right">Bloqué (FCFA)</th><th class="${th} text-right">Plus ancien (j)</th></tr></thead>`
                + WL.clients.map(c => `<tr class="cursor-pointer hover:bg-[#faf9f6] ${c.client === client ? 'bg-[#f3efe7]' : ''}" data-c="${esc(c.client)}"><td class="${td}">${esc(c.client)}</td>${keys.map(k => `<td class="${td} text-right tabular-nums ${k === 'loss' && c.n[k] ? 'text-rose-700 font-semibold' : ''}">${c.n[k] || '·'}</td>`).join('')}<td class="${td} text-right tabular-nums">${nf(c.stuck)}</td><td class="${td} text-right">${c.oldest}</td></tr>`).join('');
        }
        document.getElementById('wl').addEventListener('click', e => {
            const t = e.target.closest('[data-q],[data-b],[data-c],[data-n],[data-save],#wlAll'); if (!t) return;
            if (t.dataset.save) {
                const inp = t.parentNode.querySelector('[data-ni]'), v = inp.value.trim();
                if (!v) { inp.placeholder = 'Saisissez une note d\'abord'; inp.focus(); return; }
                const fd = new FormData(); fd.append('_token', CSRF); fd.append('row_key', t.dataset.save); fd.append('followup', v);
                if (t.dataset.fid) fd.append('file_id', t.dataset.fid); fd.append('file_name', t.dataset.fn);
                t.disabled = true;
                fetch(POST, {method: 'POST', body: fd, headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}})
                    .then(r => r.ok ? r.json() : r.json().catch(() => ({})).then(j => Promise.reject(j.message || (r.status === 419 ? 'Session expirée : rechargez la page.' : 'Erreur ' + r.status))))
                    .then(n => { (NOTES[t.dataset.fid ? 'f:' + t.dataset.fid : t.dataset.save] ||= []).push(n); draw(); })
                    .catch(m => { t.disabled = false; t.textContent = 'Réessayer'; t.classList.add('text-rose-700'); const why = typeof m === 'string' ? m : 'réseau indisponible'; t.title = why; (t.parentNode.querySelector('[data-err]') || t.parentNode.appendChild(Object.assign(document.createElement('span'), {className: 'text-[10px] text-rose-700 self-center'}))).textContent = 'Non enregistré : ' + why; t.parentNode.lastChild.dataset.err = '1'; });
                return;
            }
            if (t.dataset.n) { open = open === t.dataset.n ? null : t.dataset.n; draw(); return; }
            if (t.id === 'wlAll') limit = 1e9;
            else if (t.dataset.q) { cur = t.dataset.q; bk = null; limit = 50; }
            else if (t.dataset.b !== undefined) { bk = bk === +t.dataset.b ? null : +t.dataset.b; limit = 50; }
            else { client = client === t.dataset.c ? '' : t.dataset.c; document.getElementById('wlClient').value = client; }
            draw();
        });
        document.getElementById('wl').addEventListener('keydown', e => {
            if (e.key === 'Enter' && e.target.dataset && e.target.dataset.ni !== undefined) { e.preventDefault(); e.target.parentNode.querySelector('[data-save]').click(); }
        });
        document.getElementById('wlClient').addEventListener('change', e => { client = e.target.value; draw(); });
        document.getElementById('wlCsv').addEventListener('click', () => {
            const q = WL.queues[cur], r = rowsOf(cur);
            const csv = [['Dossier','Client','Origine','Date','Age (j)',q.amount_label,'Doit agir','Detail','Commentaire','Situation actuelle','Suivi']].concat(r.map(x => [x.file, x.client, x.origin, x.date, x.age ?? '', x.amount, x.who, x.detail, x.note ?? '', x.now ?? '', (NOTES[nk(x)] || []).map(n => n.at + ' ' + n.by + ': ' + n.text).join(' | ')]))
                .map(l => l.map(v => '"' + String(v).replace(/"/g, '""') + '"').join(';')).join('\n');
            const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob(['\ufeff' + csv], {type: 'text/csv'})); a.download = 'efficacite-' + cur + '.csv'; a.click();
        });
        draw();
    })();
    </script>
    @endif

    <details class="mb-4">
    <summary class="cursor-pointer text-[13px] font-semibold text-[#1e3d44] mb-3">Tendances — délais moyens de la période, étapes et files d'attente</summary>
    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-5">
        @foreach (['turnaround_days', 'transit_days', 'open_to_start_days', 'start_to_ops_close_days', 'ops_to_bill_days', 'open_to_bill_days',
                   'steps_late_pct', 'expense_cycle_days', 'justification_days', 'tasks_open', 'tasks_oldest_days', 'docs_complete_pct'] as $key)
            @include('clearance-intel._kpi', ['key' => $key])
        @endforeach
    </div>

    <div class="grid lg:grid-cols-2 gap-4 mb-4">
        <div class="{{ $card }}">
            <h3 class="{{ $h3 }}">Where the days go — 12 months</h3>
            <p class="{{ $note }}">Average days per stage of a file, for files that completed each stage in the month.</p>
            @include('clearance-intel._chart', ['cfg' => ['type' => 'bar', 'fmt' => 'days', 'stacked' => true, 'labels' => array_column($T, 'label'), 'datasets' => [
                ['label' => 'Opening → started', 'data' => array_column($T, 'open_to_start_days'), 'color' => '#d9a866'],
                ['label' => 'Work → closed for operations', 'data' => array_column($T, 'start_to_ops_close_days'), 'color' => '#5b8c85'],
                ['label' => 'Closed for operations → invoiced', 'data' => array_column($T, 'ops_to_bill_days'), 'color' => '#c0392b'],
            ]]])
        </div>
        <div class="{{ $card }}">
            <h3 class="{{ $h3 }}">Steps over target and overall turnaround — 12 months</h3>
            <p class="{{ $note }}">Share of workflow steps late against the targets configured in the clearance application.</p>
            @include('clearance-intel._chart', ['cfg' => ['type' => 'line', 'fmt' => 'pct', 'labels' => array_column($T, 'label'), 'datasets' => [
                ['label' => 'Steps over target (%)', 'data' => array_column($T, 'steps_late_pct'), 'color' => '#c0392b'],
                ['label' => 'Overall turnaround (days)', 'data' => array_column($T, 'turnaround_days'), 'color' => '#1e3d44'],
            ]]])
        </div>
    </div>

    <div class="{{ $card }} mb-4">
        <h3 class="{{ $h3 }}">Turnaround by step against target</h3>
        <p class="{{ $note }}">Steps completed in the period (days elapsed), and steps still open now. Targets come from Clearance → Configuration → Turnaround targets.</p>
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead class="bg-[#faf9f6]"><tr>
                    <th class="{{ $th }} text-left">Step</th><th class="{{ $th }} text-right">Target (d)</th>
                    <th class="{{ $th }} text-right">Completed</th><th class="{{ $th }} text-right">Average (d)</th><th class="{{ $th }} text-right">Median</th>
                    <th class="{{ $th }} text-right">90th pct</th><th class="{{ $th }} text-right">Late %</th>
                    <th class="{{ $th }} text-right">Open now</th><th class="{{ $th }} text-right">Open and late</th>
                </tr></thead>
                <tbody>
                @forelse ($B['steps'] as $s)
                    @php $lateCls = $s['late_pct'] === null ? '' : ($s['late_pct'] > 25 ? 'text-rose-700 font-semibold' : ($s['late_pct'] > 10 ? 'text-amber-700' : 'text-emerald-700')); @endphp
                    <tr class="border-t border-[#f1ede5]">
                        <td class="{{ $td }}">{{ $s['label'] }}</td>
                        <td class="{{ $td }} text-right tabular-nums">{{ $d1($s['target_days']) }}</td>
                        <td class="{{ $td }} text-right tabular-nums">{{ $s['done'] }}</td>
                        <td class="{{ $td }} text-right tabular-nums">{{ $d1($s['avg']) }}</td>
                        <td class="{{ $td }} text-right tabular-nums">{{ $d1($s['median']) }}</td>
                        <td class="{{ $td }} text-right tabular-nums">{{ $d1($s['p90']) }}</td>
                        <td class="{{ $td }} text-right tabular-nums {{ $lateCls }}">{{ $s['late_pct'] === null ? '—' : $s['late_pct'] . ' %' }}</td>
                        <td class="{{ $td }} text-right tabular-nums">{{ $s['open'] }}</td>
                        <td class="{{ $td }} text-right tabular-nums {{ $s['open_late'] ? 'text-rose-700 font-semibold' : '' }}">{{ $s['open_late'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="{{ $td }} text-[#8a8578] py-4">No measured steps yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="{{ $card }}">
        <h3 class="{{ $h3 }}">Queues now — what is waiting, and for how long</h3>
        <p class="{{ $note }}">Every action waiting on somebody in the clearance application (My Tasks), by kind and age since it landed.</p>
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead class="bg-[#faf9f6]"><tr>
                    <th class="{{ $th }} text-left">Action</th><th class="{{ $th }} text-right">Waiting</th><th class="{{ $th }} text-right">Amount</th>
                    <th class="{{ $th }} text-right">≤ 1 d</th><th class="{{ $th }} text-right">2–3 d</th><th class="{{ $th }} text-right">4–7 d</th><th class="{{ $th }} text-right">&gt; 7 d</th>
                    <th class="{{ $th }} text-right">Oldest (d)</th>
                </tr></thead>
                <tbody>
                @forelse ($B['queues'] as $q)
                    <tr class="border-t border-[#f1ede5]">
                        <td class="{{ $td }}">{{ $q['kind'] }}</td>
                        <td class="{{ $td }} text-right tabular-nums font-semibold">{{ $q['count'] }}</td>
                        <td class="{{ $td }} text-right tabular-nums">{{ $q['amount'] ? \App\Services\ClearanceIntel\Fmt::xaf($q['amount']) : '—' }}</td>
                        @foreach ($q['b'] as $i => $n)<td class="{{ $td }} text-right tabular-nums {{ $i === 3 && $n ? 'text-rose-700 font-semibold' : '' }}">{{ $n }}</td>@endforeach
                        <td class="{{ $td }} text-right tabular-nums">{{ $q['oldest'] ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="{{ $td }} text-[#8a8578] py-4">Nothing is waiting.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
    </details>
@endif
@endsection
