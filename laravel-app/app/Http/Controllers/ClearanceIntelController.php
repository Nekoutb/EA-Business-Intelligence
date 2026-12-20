<?php

namespace App\Http\Controllers;

use App\Models\TenantSetting;
use App\Services\ClearanceIntel\Report;
use App\Services\ClearanceIntel\Targets;
use Illuminate\Http\Request;

/**
 * Clearance Intelligence — management reporting on the clearance
 * application (Odoo 19 + elite_clearance). One page per module
 * (ci_overview … ci_library), all computed from one cached payload.
 * Read-only towards Odoo.
 */
class ClearanceIntelController extends Controller
{
    public const PAGES = [
        'overview'      => ['ci_overview', 'Executive overview'],
        'activity'      => ['ci_activity', 'Operational activity'],
        'productivity'  => ['ci_productivity', 'Productivity'],
        'efficiency'    => ['ci_efficiency', 'Efficiency & delays'],
        'profitability' => ['ci_profitability', 'Profitability'],
        'leakage'       => ['ci_leakage', 'Leakages & controls'],
        'trends'        => ['ci_trends', 'Trends'],
        'forecast'      => ['ci_forecast', 'Forecasts'],
        'files'         => ['ci_files', 'File drilldown'],
        'kpis'          => ['ci_library', 'KPI library & targets'],
    ];

    /** Warm-worker entry (config/warm.php): the overview for the default period. */
    public function index(Request $request)
    {
        return $this->page($request, 'overview');
    }

    public function page(Request $request, string $page)
    {
        abort_unless(isset(self::PAGES[$page]), 404);
        [$from, $to, $label, $filter] = $this->window($request);
        $data = null; $error = null;
        try {
            $data = Report::build($from, $to, $request->boolean('refresh'));
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            \Illuminate\Support\Facades\Log::warning('clearance intelligence failed', ['error' => $error]);
        }
        $followups = [];
        if ($page === 'efficiency') {
            try {
                foreach (\Illuminate\Support\Facades\DB::table('clri_followups')->where('tenant_id', tenant()->id)->orderBy('id')->get() as $c) {
                    // A note belongs to its FILE: keyed by the line it was typed on, it vanished
                    // from the page the day the file moved to another queue.
                    $followups[$c->file_id ? 'f:' . $c->file_id : $c->row_key][] = ['by' => $c->user_name, 'at' => \Illuminate\Support\Carbon::parse($c->created_at)->format('d/m/Y H:i'), 'text' => $c->body];
                }
            } catch (\Throwable $e) { /* table not migrated yet */ }
        }
        // Last 10 days of each queue (count, amount), recorded once a day when the page data is computed.
        $queueHistory = [];
        if ($page === 'efficiency') {
            try {
                $since = now('Africa/Douala')->subDays(9)->format('Y-m-d');
                foreach (\Illuminate\Support\Facades\DB::table('clri_queue_history')->where('tenant_id', tenant()->id)->where('day', '>=', $since)->orderBy('day')->get() as $h) {
                    $queueHistory[$h->queue][] = ['d' => \Illuminate\Support\Carbon::parse($h->day)->format('d/m'), 'n' => (int) $h->count, 'a' => (float) $h->amount];
                }
            } catch (\Throwable $e) { /* table not migrated yet */ }
        }
        $ttcTarget = 45.0;
        try { $v = TenantSetting::where('tenant_id', tenant()->id)->where('key', 'CLRI_TTC_TARGET')->value('value'); if (is_numeric($v)) $ttcTarget = (float) $v; } catch (\Throwable $e) {}
        return view('clearance-intel.' . $page, [
            'ttcTarget' => $ttcTarget, 'followups' => $followups, 'queueHistory' => $queueHistory, 'page' => $page, 'title' => self::PAGES[$page][1], 'data' => $data, 'error' => $error,
            'periodLabel' => $label, 'filter' => $filter, 'canEdit' => $this->canEditTargets(),
        ]);
    }

    public function file(Request $request, int $id)
    {
        [$from, $to, $label, $filter] = $this->window($request);
        $error = null; $rec = null; $fact = null;
        try {
            $rec = Report::file($id);
            $data = Report::build($from, $to);
            foreach ($data['files'] as $f) if ((int) $f['id'] === $id) { $fact = $f; break; }
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        abort_if(!$error && empty($rec['file']), 404);
        return view('clearance-intel.file', [
            'page' => 'files', 'title' => 'File ' . ($rec['file']['name'] ?? $id), 'rec' => $rec, 'fact' => $fact,
            'error' => $error, 'periodLabel' => $label, 'filter' => $filter, 'data' => null, 'canEdit' => false,
        ]);
    }

    public function saveTargets(Request $request)
    {
        // Follow-up comment on a worklist line (Efficacité et délais) - posted
        // here because this is the page's existing POST route.
        $fromEfficiency = $request->has('followup') || $request->has('ttc_target');
        $ctx = app(\App\Tenancy\TenantContext::class);
        abort_unless($ctx->has() && $ctx->moduleEnabled($fromEfficiency ? 'ci_efficiency' : 'ci_library'), 403,
            'Ce module n\'est pas activé pour cet espace de travail.');
        if ($request->has('followup')) return $this->saveFollowup($request);
        if ($request->has('ttc_target')) {
            $v = (float) str_replace([' ', ','], ['', '.'], (string) $request->input('ttc_target'));
            abort_unless(auth()->user() && $v > 0 && $v <= 3650, 422, 'Objectif invalide.');
            try {
                TenantSetting::updateOrCreate(['tenant_id' => tenant()->id, 'key' => 'CLRI_TTC_TARGET'], ['value' => (string) $v]);
            } catch (\Throwable $e) {
                report($e);
                return response()->json(['message' => 'Objectif non enregistré : ' . $e->getMessage()], 500);
            }
            return response()->json(['target' => $v]);
        }
        abort_unless($this->canEditTargets(), 403, 'Only an administrator can change targets.');
        $out = [];
        foreach ((array) config('clearance_intel.kpis') as $k => $def) {
            foreach (['target', 'trigger'] as $f) {
                $v = $request->input("kpi.{$k}.{$f}");
                if ($v !== null && $v !== '' && is_numeric(str_replace([' ', ','], ['', '.'], (string) $v))) {
                    $out[$k][$f] = (float) str_replace([' ', ','], ['', '.'], (string) $v);
                } elseif ($v === '') {
                    $out[$k][$f] = null;
                }
            }
        }
        foreach (array_keys((array) config('clearance_intel.triggers')) as $t) {
            $v = $request->input("trigger.{$t}");
            if ($v !== null && $v !== '' && ctype_digit((string) $v)) $out['t:' . $t] = (int) $v;
        }
        \Illuminate\Support\Facades\DB::table('tenant_settings')->updateOrInsert(
            ['tenant_id' => tenant()->id, 'key' => 'CLRI_TARGETS'],
            ['value' => json_encode($out), 'updated_at' => now(), 'created_at' => now()]
        );
        \App\Services\ClearanceIntel\Targets::forget();
        \App\Models\AuditLog::record('clearance_intel.targets.update', ['keys' => count($out)]);
        return redirect(tenant_url('/clearance/kpis'))->with('flash', ['type' => 'success', 'msg' => 'Targets saved. Every page now measures against them.']);
    }

    private function saveFollowup(Request $request)
    {
        $data = $request->validate([
            'row_key' => ['required', 'string', 'max:64'], 'followup' => ['required', 'string', 'max:2000'],
            'file_id' => ['nullable', 'integer'], 'file_name' => ['nullable', 'string', 'max:120'],
        ]);
        $u = auth()->user();
        abort_unless($u, 403);
        \Illuminate\Support\Facades\DB::table('clri_followups')->insert([
            'tenant_id' => tenant()->id, 'row_key' => $data['row_key'], 'file_id' => $data['file_id'] ?? null,
            'file_name' => $data['file_name'] ?? null, 'user_id' => $u->id, 'user_name' => $u->name,
            'body' => trim($data['followup']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        return response()->json(['by' => $u->name, 'at' => now('Africa/Douala')->format('d/m/Y H:i'), 'text' => trim($data['followup'])]);
    }

    private function canEditTargets(): bool
    {
        $u = auth()->user();
        return $u && ($u->isSuperAdmin() || $u->isTenantAdmin());
    }

    /** [from, to, label, filter-query]: ?from=&to= (days), ?period=YYYY-MM, else the master filter. */
    private function window(Request $request): array
    {
        $today = new \DateTimeImmutable('now', new \DateTimeZone('Africa/Douala'));
        $isDate = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && \DateTimeImmutable::createFromFormat('!Y-m-d', $v) !== false;
        $qFrom = $request->query('from');
        if ($isDate($qFrom)) {
            $qTo = $isDate($request->query('to')) ? $request->query('to') : $qFrom;
            if ($qTo < $qFrom) [$qFrom, $qTo] = [$qTo, $qFrom];
            $qTo = min($qTo, $today->format('Y-m-d'));
            $qFrom = min($qFrom, $qTo);
            $label = (new \DateTimeImmutable($qFrom))->format('d/m/Y') . ($qFrom === $qTo ? '' : ' – ' . (new \DateTimeImmutable($qTo))->format('d/m/Y'));
            return [$qFrom, $qTo, $label, ['from' => $qFrom, 'to' => $qTo]];
        }
        $period = current_period();
        $filter = [];
        if (preg_match('/^(\d{4})-(\d{2})$/', (string) $request->query('period', ''), $m)) {
            $period = ['type' => 'month', 'year' => (int) $m[1], 'month' => (int) $m[2]];
            $filter = ['period' => $m[0]];
        }
        [$from, $to, $label] = ea_resolve_period($today, $period);
        return [$from->format('Y-m-d'), $to->format('Y-m-d'), $label, $filter];
    }
}
