<?php

namespace App\Services\ClearanceIntel;

use App\Services\Clearance\ClearanceData as CD;
use App\Services\Clearance\Rules;

/**
 * Clearance Intelligence calculations: per-file facts, the KPI library
 * for any window, breakdowns, 12-month trends, forecasts and triggers.
 * Pure computation over a loaded Dataset — no I/O.
 */
final class Engine
{
    public const LIVE = ['draft', 'in_progress', 'ops_closed'];
    private const FEE_KINDS = ['customs_fee', 'commission', 'file_fee', 'other'];

    /** @var array<int,array{date:string,file:?int,kind:string,amount:float}> */
    private array $events = [];
    /** @var array<int,array> file id → facts */
    public array $facts = [];
    /** @var array<int,string> file id → local date it was first invoiced */
    private array $billedDate = [];
    /** @var array<string,?float> 'Y-m' → operating cost per file billed */
    private array $ohPerFile = [];
    /** @var array<int,mixed> file id → who issued its first standing invoice (m2o) */
    private array $billedBy = [];

    public function __construct(private Dataset $ds, private string $asOf)
    {
        $this->normalizeDates();
        $this->prepareEvents();
        $this->prepareFacts();
    }

    // ── helpers ────────────────────────────────────────────────────────
    // Hot paths: tens of thousands of rows are measured for ~30 windows
    // (period, previous, 12 trend months, 12 forecast months), so dates
    // are converted once and compared as strings.
    private static array $localMemo = [];
    private static array $dayNo = [];

    /**
     * Odoo date ('Y-m-d') or UTC datetime → local 'Y-m-d'. Africa/Douala is
     * UTC+1 all year (no daylight saving): 23:00 UTC and later is the next day.
     */
    public static function d($v): ?string
    {
        if (!$v || !is_string($v)) return null;
        if (strlen($v) <= 10) return $v;
        return self::$localMemo[$v] ??= ((int) substr($v, 11, 2) >= 23
            ? gmdate('Y-m-d', strtotime(substr($v, 0, 10) . ' 00:00:00 UTC') + 86400)
            : substr($v, 0, 10));
    }

    private static function in($v, string $from, string $to): bool
    {
        $d = self::d($v);
        return $d !== null && $d >= $from && $d <= $to;
    }

    /** Whole days between two Odoo dates/datetimes (local), or null. */
    public static function days($a, $b): ?int
    {
        $a = self::d($a); $b = self::d($b);
        if (!$a || !$b) return null;
        $na = self::$dayNo[$a] ??= intdiv((int) strtotime($a . ' 00:00:00 UTC'), 86400);
        $nb = self::$dayNo[$b] ??= intdiv((int) strtotime($b . ' 00:00:00 UTC'), 86400);
        return $nb - $na;
    }

    /** Convert every date/datetime the engine compares to local dates, once. */
    private function normalizeDates(): void
    {
        $conv = function (array &$rows, array $fields) {
            foreach ($rows as &$r) foreach ($fields as $f) if (isset($r[$f]) && is_string($r[$f]) && strlen($r[$f]) > 10) $r[$f] = self::d($r[$f]);
            unset($r);
        };
        $conv($this->ds->turnaround, ['started', 'completed']);
        $conv($this->ds->expenses, ['date_submitted', 'date_approved', 'date_settlement_submitted', 'date_settlement_approved',
            'date_settled', 'date_documents_submitted', 'date_justification_submitted', 'date_justified', 'date_cancelled', 'date_cancel_requested']);
        $conv($this->ds->tasks, ['date_landed']);
        $conv($this->ds->reopenings, ['date']);
        $conv($this->ds->files, ['date_started', 'date_ops_closed', 'date_billed', 'date_closed', 'commercial_invoice_received',
            'documents_received_on', 'transit_start', 'transit_end']);
    }

    private static function avg(array $v): ?float
    {
        $v = array_values(array_filter($v, fn ($x) => $x !== null));
        return $v ? round(array_sum($v) / count($v), 1) : null;
    }

    private static function div($a, $b, int $dp = 1): ?float
    {
        return ($b === null || (float) $b == 0.0 || $a === null) ? null : round((float) $a / (float) $b, $dp);
    }

    private static function workingDays(string $from, string $to): int
    {
        $n = 0;
        for ($t = new \DateTimeImmutable($from); $t->format('Y-m-d') <= $to; $t = $t->modify('+1 day')) {
            if ((int) $t->format('N') <= 5) $n++;
        }
        return $n;
    }

    private static function months(string $from, string $to): float
    {
        $days = (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1;
        return max(1 / 30.44, $days / 30.44);
    }

    public function label(string $model, string $field, $value): string
    {
        return (string) ($this->ds->selection["{$model}.{$field}"][(string) $value] ?? ($value ?: '—'));
    }

    // ── preparation ───────────────────────────────────────────────────
    private function prepareEvents(): void
    {
        $counted = Rules::countedMoveIds($this->ds->moves);
        foreach ($this->ds->lines as $l) {
            $mid = CD::m2oId($l['move_id'] ?? false);
            if (!$mid || !isset($counted[$mid])) continue;
            $m = $this->ds->moves[$mid];
            $sign = ($m['move_type'] ?? '') === 'out_refund' ? -1 : 1;
            $amt = $sign * (float) ($l['price_subtotal'] ?? 0);
            $cat = $l['clearance_category'] ?? false;
            $kind = null;
            if ($cat === 'prestation') {
                $sk = (string) ($l['clearance_service_kind'] ?? '');
                if ($sk === 'handling' || !empty($l['is_handling'])) continue; // due back to the customer
                $kind = in_array($sk, self::FEE_KINDS, true) ? $sk : 'other';
            } elseif ($cat === 'adjustment') {
                $kind = $amt < 0 ? 'undercharge' : 'overcharge';
            } elseif ($cat === 'debours') {
                if (!empty($l['is_handling'])) continue; // due back to the customer
                $kind = 'debours';
            }
            if ($kind === null || $amt == 0.0) continue;
            $this->events[] = ['date' => (string) self::d($m['invoice_date'] ?? null), 'file' => CD::m2oId($m['logistics_file_id'] ?? false),
                               'kind' => $kind, 'amount' => $amt];
        }
    }

    private function prepareFacts(): void
    {
        $byFile = [];
        foreach ($this->events as $e) {
            if ($e['file']) $byFile[$e['file']][$e['kind']] = ($byFile[$e['file']][$e['kind']] ?? 0.0) + $e['amount'];
        }
        // A file is billed once a standing customer invoice carries it: the
        // billed date is its first invoice's date (the file's own Invoiced On
        // stamp is used only when no invoice is linked).
        $firstInv = []; $invCount = [];
        foreach ($this->ds->moves as $m) {
            if (($m['move_type'] ?? '') !== 'out_invoice' || !Rules::billStands($m)) continue;
            $fid = CD::m2oId($m['logistics_file_id'] ?? false);
            $d = self::d($m['invoice_date'] ?? null);
            if (!$fid || !$d) continue;
            $invCount[$fid] = ($invCount[$fid] ?? 0) + 1;
            if (!isset($firstInv[$fid]) || $d < $firstInv[$fid]) { $firstInv[$fid] = $d; $this->billedBy[$fid] = $m['create_uid'] ?? false; }
        }
        $this->billedDate = [];
        foreach ($this->ds->files as $id => $f) {
            $b = $firstInv[$id] ?? self::d($f['date_billed'] ?? null);
            if ($b) $this->billedDate[$id] = $b;
        }
        // Operating cost per file billed, per month.
        $billedByMonth = [];
        foreach ($this->billedDate as $d) $billedByMonth[substr($d, 0, 7)] = ($billedByMonth[substr($d, 0, 7)] ?? 0) + 1;
        foreach ($this->ds->overheadByMonth as $ym => $oh) {
            $this->ohPerFile[$ym] = !empty($billedByMonth[$ym]) ? $oh / $billedByMonth[$ym] : null;
        }

        $advByFile = []; $expCount = [];
        foreach ($this->ds->expenses as $e) {
            $fid = CD::m2oId($e['file_id'] ?? false);
            if (!$fid) continue;
            if (($e['state'] ?? '') !== 'cancel') $expCount[$fid] = ($expCount[$fid] ?? 0) + 1;
            if (Rules::isOpenAdvance($e)) {
                $age = self::days($e['date_settled'] ?? null, $this->asOf);
                $advByFile[$fid] = max($advByFile[$fid] ?? 0, (int) $age);
            }
        }
        $overdueByFile = [];
        foreach ($this->ds->moves as $m) {
            if (($m['move_type'] ?? '') !== 'out_invoice' || !Rules::billStands($m) || (float) ($m['amount_residual'] ?? 0) <= 0) continue;
            $fid = CD::m2oId($m['logistics_file_id'] ?? false);
            $late = self::days($m['invoice_date_due'] ?? null, $this->asOf);
            if ($fid && $late !== null) $overdueByFile[$fid] = max($overdueByFile[$fid] ?? 0, $late);
        }
        $lateSteps = [];
        foreach ($this->ds->turnaround as $t) {
            if (!empty($t['is_late']) && ($fid = CD::m2oId($t['file_id'] ?? false))) $lateSteps[$fid] = ($lateSteps[$fid] ?? 0) + 1;
        }
        $reopened = [];
        foreach ($this->ds->reopenings as $r) if ($fid = CD::m2oId($r['file_id'] ?? false)) $reopened[$fid] = ($reopened[$fid] ?? 0) + 1;

        $td = fn ($n) => Targets::triggerDays($n);
        foreach ($this->ds->files as $id => $f) {
            $k = $byFile[$id] ?? [];
            $fees = 0.0;
            foreach (self::FEE_KINDS as $fk) $fees += $k[$fk] ?? 0.0;
            $over = $k['overcharge'] ?? 0.0; $under = -($k['undercharge'] ?? 0.0);
            $contribution = $fees + $over - $under;
            $billed = $this->billedDate[$id] ?? null;
            $oh = $billed ? ($this->ohPerFile[substr($billed, 0, 7)] ?? null) : null;
            $net = $billed && $oh !== null ? $contribution - $oh : null;

            $state = (string) ($f['state'] ?? '');
            $incurred = (float) ($f['debours_incurred'] ?? 0);
            // Débours billed = the débours lines of the file's standing invoices, credit notes deducted.
            $dbBilled = $k['debours'] ?? 0.0;
            $unbilledDebours = ($billed || in_array($state, ['ops_closed', 'done'], true)) ? max(0.0, $incurred - $dbBilled) : 0.0;

            $svcRate = (float) ($f['commission_rate'] ?? 0);
            $billedRate = (float) ($f['billing_commission_rate'] ?? 0);
            $waived = 0.0;
            if ($billed && $svcRate > 0 && $dbBilled > 0) {
                if (!empty($f['billing_commission_skipped'])) $waived = $svcRate / 100 * $dbBilled;
                elseif ($billedRate > 0 && $billedRate < $svcRate) $waived = ($svcRate - $billedRate) / 100 * $dbBilled;
            }

            $opened = self::d($f['date_opened'] ?? null);
            $started = self::d($f['date_started'] ?? null);
            $opsClosed = self::d($f['date_ops_closed'] ?? null);
            $flags = [];
            if ($state === 'draft' && $opened && self::days($opened, $this->asOf) > $td('not_started')) $flags[] = 'not_started';
            if ($state === 'in_progress' && $started && self::days($started, $this->asOf) > $td('wip_long')) $flags[] = 'wip_long';
            if ($state === 'ops_closed' && !$billed && $opsClosed && self::days($opsClosed, $this->asOf) > $td('unbilled')) $flags[] = 'unbilled';
            if ($unbilledDebours > 0.5) $flags[] = 'debours_left';
            if ($net !== null && $net < 0) $flags[] = 'loss';
            if ($under > 0.5) $flags[] = 'absorbed';
            if ($waived > 0.5) $flags[] = 'commission_off';
            if (isset($advByFile[$id]) && $advByFile[$id] > $td('advance_open')) $flags[] = 'advance_open';
            if (isset($overdueByFile[$id]) && $overdueByFile[$id] > $td('overdue')) $flags[] = 'overdue';
            if (!empty($reopened[$id]) || (int) ($f['reopen_count'] ?? 0) > 0) $flags[] = 'reopened';
            if (($f['waiver_state'] ?? '') === 'approved' || ($f['advance_waiver_state'] ?? '') === 'approved') $flags[] = 'waived';
            if (!empty($lateSteps[$id])) $flags[] = 'late_steps';

            $this->facts[$id] = [
                'id' => $id, 'name' => (string) ($f['name'] ?? ''), 'client' => CD::m2oName($f['partner_id'] ?? false),
                'client_id' => CD::m2oId($f['partner_id'] ?? false),
                'service' => CD::m2oName($f['service_type_id'] ?? false), 'service_id' => CD::m2oId($f['service_type_id'] ?? false),
                'regime' => $this->label('logistics.file', 'customs_regime', $f['customs_regime'] ?? ''),
                'port' => CD::m2oName($f['port_id'] ?? false), 'owner' => CD::m2oName($f['user_id'] ?? false),
                'owner_id' => CD::m2oId($f['user_id'] ?? false),
                'creator_id' => CD::m2oId($f['create_uid'] ?? false), 'creator' => CD::m2oName($f['create_uid'] ?? false),
                'state' => $state, 'state_label' => $this->label('logistics.file', 'state', $state),
                'shipment' => $this->label('logistics.file', 'shipment_type', $f['shipment_type'] ?? ''),
                'sitting_with' => (string) ($f['stage_owner'] ?: '—'), 'waiting_for' => (string) ($f['stage_detail'] ?: ''),
                'opened' => $opened, 'started' => $started, 'ops_closed' => $opsClosed, 'billed' => $billed,
                'closed' => self::d($f['date_closed'] ?? null), 'delivered' => self::d($f['delivery_date'] ?? null),
                'eq_containers' => (int) ($f['equivalent_container_count'] ?? 0), 'weight' => (float) ($f['weight_kg'] ?? 0),
                'fee_had' => $k['customs_fee'] ?? 0.0, 'fee_commission' => $k['commission'] ?? 0.0,
                'fee_file' => $k['file_fee'] ?? 0.0, 'fee_other' => $k['other'] ?? 0.0, 'fees' => $fees,
                'overcharge' => $over, 'undercharge' => $under, 'contribution' => $contribution,
                'overhead' => $oh, 'net' => $net,
                'debours_incurred' => $incurred, 'debours_billed' => $dbBilled, 'unbilled_debours' => $unbilledDebours,
                'commission_waived' => $waived, 'unjustified' => (float) ($f['unjustified_advance_total'] ?? 0),
                'balance_due' => (float) ($f['invoice_balance_due'] ?? 0),
                'open_to_start' => self::days($opened, $started), 'start_to_ops' => self::days($started, $opsClosed),
                'ops_to_bill' => self::days($opsClosed, $billed), 'open_to_bill' => self::days($opened, $billed),
                'turnaround' => !empty($f['delivery_date']) ? (float) ($f['overall_turnaround_days'] ?: 0) : null,
                'transit' => !empty($f['transit_end']) ? (float) ($f['transit_days'] ?: 0) : null,
                'transit_end' => self::d($f['transit_end'] ?? null),
                'age' => $opened ? self::days($opened, $this->asOf) : null,
                'expenses' => $expCount[$id] ?? 0, 'invoices' => $invCount[$id] ?? 0, 'reopens' => max($reopened[$id] ?? 0, (int) ($f['reopen_count'] ?? 0)),
                'docs_complete' => !empty($f['documents_complete']), 'late_steps' => $lateSteps[$id] ?? 0,
                'flags' => $flags,
            ];
        }
    }

    // ── KPI values for one window ──────────────────────────────────────
    public function kpis(string $from, string $to): array
    {
        $F = $this->facts; $asOf = min($to, $this->asOf);
        $cnt = fn (string $field) => count(array_filter($F, fn ($f) => $f[$field] && $f[$field] >= $from && $f[$field] <= $to));
        $billedFiles = array_filter($F, fn ($f) => $f['billed'] && $f['billed'] >= $from && $f['billed'] <= $to);
        $nBilled = count($billedFiles);
        $months = self::months($from, $to);

        $ev = array_fill_keys(array_merge(self::FEE_KINDS, ['overcharge', 'undercharge', 'debours']), 0.0);
        foreach ($this->events as $e) if ($e['date'] >= $from && $e['date'] <= $to) $ev[$e['kind']] += $e['amount'];
        $fees = $ev['customs_fee'] + $ev['commission'] + $ev['file_fee'] + $ev['other'];
        $under = -$ev['undercharge'];
        $contribution = $fees + $ev['overcharge'] - $under;
        $overhead = 0.0; $ohKnown = false;
        foreach ($this->ds->overheadByMonth as $ym => $v) {
            if ($ym >= substr($from, 0, 7) && $ym <= substr($to, 0, 7)) { $overhead += $v; $ohKnown = true; }
        }
        $net = $contribution - $overhead;

        // Headcount: average of the manual months in the window, else profiles.
        $hc = [];
        foreach ($this->ds->headcountByMonth as $ym => $n) if ($ym >= substr($from, 0, 7) && $ym <= substr($to, 0, 7)) $hc[] = $n;
        $headcount = $hc ? array_sum($hc) / count($hc) : ($this->ds->headcountProfiles ?: null);

        $live = array_filter($F, fn ($f) => in_array($f['state'], self::LIVE, true));
        $owners = count(array_unique(array_filter(array_column($billedFiles, 'owner_id'))));

        // Turnaround view: steps completed in the window.
        $done = 0; $late = 0;
        foreach ($this->ds->turnaround as $t) {
            if (empty($t['is_done']) || !self::in($t['completed'] ?? null, $from, $to)) continue;
            $done++; if (!empty($t['is_late'])) $late++;
        }

        // Disbursements.
        $paid = 0; $engaged = 0.0; $cycle = []; $just = []; $cancelled = 0; $cash = 0.0; $adv = 0.0; $advAged = 0;
        foreach ($this->ds->expenses as $e) {
            $st = (string) ($e['state'] ?? '');
            if ($st !== 'cancel' && self::in($e['date_settled'] ?? null, $from, $to)) {
                $paid++; $engaged += (float) ($e['amount'] ?? 0);
                $cycle[] = self::days($e['date_requested'] ?? null, $e['date_settled'] ?? null);
            }
            if (self::in($e['date_justified'] ?? null, $from, $to)) $just[] = self::days($e['date_settled'] ?? null, $e['date_justified'] ?? null);
            if (self::in($e['date_cancelled'] ?? null, $from, $to)) $cancelled++;
            if (in_array($st, ['approved', 'settlement_submitted', 'settlement_approved'], true)) $cash += (float) ($e['amount'] ?? 0);
            if (Rules::isOpenAdvance($e)) {
                $adv += (float) ($e['amount'] ?? 0);
                if ((self::days($e['date_settled'] ?? null, $asOf) ?? 0) > Targets::triggerDays('advance_open')) $advAged++;
            }
        }

        $keyed = 0; $keyedErr = 0; $reassigned = 0;
        foreach ($this->ds->expenses as $e) {
            if (self::in($e['date_requested'] ?? null, $from, $to)) {
                $keyed++;
                if (($e['state'] ?? '') === 'cancel' && ($e['cancel_reason'] ?? '') === 'error') $keyedErr++;
            }
            if (($e['cancel_reason'] ?? '') === 'reassignment' && self::in($e['date_cancelled'] ?? null, $from, $to)) $reassigned++;
        }

        // Tasks waiting now (ongoing-file rows are a list, not an action).
        $tasks = array_filter($this->ds->tasks, fn ($t) => ($t['kind'] ?? '') !== 'ongoing_file');
        $oldest = null;
        foreach ($tasks as $t) { $a = self::days($t['date_landed'] ?? null, $this->asOf); if ($a !== null) $oldest = max($oldest ?? 0, $a); }

        // Invoices: credit notes, voids, receivables.
        $cn = 0.0; $voided = 0; $open = 0.0; $overdue = 0.0; $ttc90 = 0.0;
        $d90 = (new \DateTimeImmutable($asOf))->modify('-90 days')->format('Y-m-d');
        foreach ($this->ds->moves as $m) {
            $idate = self::d($m['invoice_date'] ?? null);
            if (($m['state'] ?? '') === 'posted' && !empty($m['clearance_voided']) && $idate && $idate >= $from && $idate <= $to) $voided++;
            if (!Rules::billStands($m)) continue;
            if (($m['move_type'] ?? '') === 'out_refund' && $idate >= $from && $idate <= $to) $cn += (float) ($m['amount_untaxed'] ?? 0);
            if (($m['move_type'] ?? '') === 'out_invoice') {
                $res = (float) ($m['amount_residual'] ?? 0);
                $open += $res;
                if ($res > 0 && ($due = self::d($m['invoice_date_due'] ?? null)) && $due < $this->asOf) $overdue += $res;
                if ($idate && $idate > $d90 && $idate <= $asOf) $ttc90 += (float) ($m['amount_total'] ?? 0);
            }
        }
        $reopens = count(array_filter($this->ds->reopenings, fn ($r) => self::in($r['date'] ?? null, $from, $to)));

        $waivers = count(array_filter($F, fn ($f) => in_array('waived', $f['flags'], true)
            && (($f['started'] && $f['started'] >= $from && $f['started'] <= $to) || ($f['billed'] && $f['billed'] >= $from && $f['billed'] <= $to))));

        $col = fn (array $rows, string $k) => array_column($rows, $k);
        $inW = fn (string $field) => array_filter($F, fn ($f) => $f[$field] && $f[$field] >= $from && $f[$field] <= $to);
        $delivered = $inW('delivered');
        $opsClosedIn = $inW('ops_closed');
        $startedIn = $inW('started');

        $v = [
            'files_opened' => $cnt('opened'), 'files_started' => $cnt('started'), 'files_ops_closed' => $cnt('ops_closed'),
            'files_billed' => $nBilled, 'files_closed' => $cnt('closed'), 'wip_files' => count($live),
            'eq_containers' => array_sum($col($inW('opened'), 'eq_containers')),
            'backlog_months' => $nBilled ? round(count($live) / ($nBilled / $months), 1) : null,

            'files_per_employee' => self::div($nBilled, $headcount),
            'files_per_employee_month' => $headcount ? self::div($nBilled / $months, $headcount) : null,
            'revenue_per_employee' => self::div($fees, $headcount, 0),
            'files_per_responsible' => self::div($nBilled, $owners),
            'billing_per_day' => self::div($nBilled, self::workingDays($from, $to)),
            'disbursements_paid' => $paid,
            'keyed_error_pct' => Rules::pct($keyedErr, $keyed), 'reassignments' => $reassigned,

            'turnaround_days' => self::avg($col($delivered, 'turnaround')),
            'transit_days' => self::avg($col($inW('transit_end'), 'transit')),
            'open_to_start_days' => self::avg($col($startedIn, 'open_to_start')),
            'start_to_ops_close_days' => self::avg($col($opsClosedIn, 'start_to_ops')),
            'ops_to_bill_days' => self::avg($col($billedFiles, 'ops_to_bill')),
            'open_to_bill_days' => self::avg($col($billedFiles, 'open_to_bill')),
            'steps_late_pct' => Rules::pct($late, $done),
            'expense_cycle_days' => self::avg($cycle),
            'justification_days' => self::avg($just),
            'tasks_open' => count($tasks),
            'tasks_oldest_days' => $oldest,
            'docs_complete_pct' => Rules::pct(count(array_filter($live, fn ($f) => $f['docs_complete'])), count($live)),

            'fees' => $fees, 'fee_had' => $ev['customs_fee'], 'fee_commission' => $ev['commission'],
            'fee_file' => $ev['file_fee'], 'fee_other' => $ev['other'],
            'revenue_per_file' => self::div($fees, $nBilled, 0),
            'contribution' => $contribution,
            'overhead' => $ohKnown ? $overhead : null,
            'overhead_per_file' => $ohKnown ? self::div($overhead, $nBilled, 0) : null,
            'net_margin' => $ohKnown ? $net : null,
            'net_margin_pct' => null, // set below (can be negative)
            'net_margin_per_file' => $ohKnown ? self::div($net, $nBilled, 0) : null,
            'loss_files_pct' => Rules::pct(count(array_filter($billedFiles, fn ($f) => $f['net'] !== null && $f['net'] < 0)), $nBilled),
            'commission_yield_pct' => Rules::pct($ev['commission'], $ev['debours']),
            'debours_engaged' => $engaged,

            'ar_open' => $open, 'ar_overdue_pct' => Rules::pct($overdue, $open),
            'dso' => $ttc90 > 0 ? round($open / $ttc90 * 90, 1) : null,

            'unbilled_debours' => array_sum($col($F, 'unbilled_debours')),
            'ops_closed_unbilled' => count(array_filter($F, fn ($f) => in_array('unbilled', $f['flags'], true))),
            'undercharge' => $under,
            'commission_waived' => array_sum($col($billedFiles, 'commission_waived')),
            'unjustified_advances' => $adv, 'advances_aged' => $advAged, 'waivers' => $waivers,
            'reopen_rate' => Rules::pct($reopens, $nBilled), 'credit_notes' => $cn, 'voided_invoices' => $voided,
            'cancelled_debours' => $cancelled,
            'cash_need' => $cash,
        ];
        // Net margin % can be negative: Rules::pct only handles the positive case cleanly.
        if ($ohKnown) $v['net_margin_pct'] = $fees > 0 ? round(100 * $net / $fees, 1) : null;
        return $v;
    }

    /** Previous window of the same length (a whole month → the previous month). */
    public static function previousWindow(string $from, string $to): array
    {
        $f = new \DateTimeImmutable($from);
        if (substr($from, 8) === '01' && $to === (new \DateTimeImmutable($to))->format('Y-m-t') && substr($from, 0, 7) === substr($to, 0, 7)) {
            $p = $f->modify('first day of previous month');
            return [$p->format('Y-m-d'), $p->format('Y-m-t')];
        }
        $len = $f->diff(new \DateTimeImmutable($to))->days;
        if (substr($from, 5) === '01-01') { // year to date → same span last year
            return [$f->modify('-1 year')->format('Y-m-d'), (new \DateTimeImmutable($to))->modify('-1 year')->format('Y-m-d')];
        }
        return [$f->modify('-' . ($len + 1) . ' days')->format('Y-m-d'), $f->modify('-1 day')->format('Y-m-d')];
    }

    // ── breakdowns ─────────────────────────────────────────────────────
    public function breakdowns(string $from, string $to): array
    {
        $F = $this->facts;
        $opened = array_filter($F, fn ($f) => $f['opened'] && $f['opened'] >= $from && $f['opened'] <= $to);
        $billed = array_filter($F, fn ($f) => $f['billed'] && $f['billed'] >= $from && $f['billed'] <= $to);
        $live = array_filter($F, fn ($f) => in_array($f['state'], self::LIVE, true));
        $group = function (array $rows, string $by, array $sum = []) {
            $out = [];
            foreach ($rows as $r) {
                $k = (string) ($r[$by] ?: '—');
                $out[$k]['label'] = $k;
                $out[$k]['files'] = ($out[$k]['files'] ?? 0) + 1;
                foreach ($sum as $s) $out[$k][$s] = ($out[$k][$s] ?? 0) + (float) ($r[$s] ?? 0);
            }
            usort($out, fn ($a, $b) => $b['files'] <=> $a['files']);
            return array_values($out);
        };
        $profit = ['fees', 'fee_had', 'fee_commission', 'fee_file', 'fee_other', 'contribution', 'undercharge', 'debours_billed', 'net'];
        $prof = function (array $rows) {
            foreach ($rows as &$r) {
                $r['fee_per_file'] = $r['files'] ? $r['fees'] / $r['files'] : null;
                $r['net_per_file'] = $r['files'] ? $r['net'] / $r['files'] : null;
                $r['margin_pct'] = $r['fees'] > 0 ? round(100 * $r['net'] / $r['fees'], 1) : null;
            }
            usort($rows, fn ($a, $b) => $b['fees'] <=> $a['fees']);
            return $rows;
        };

        // Turnaround per step (completed in window) + steps late in progress.
        $steps = [];
        foreach ($this->ds->turnaround as $t) {
            $s = (string) ($t['step'] ?? '');
            $steps[$s] ??= ['step' => $s, 'label' => $this->label('clearance.turnaround', 'step', $s), 'done' => 0, 'late' => 0,
                            'days' => [], 'target_h' => null, 'open' => 0, 'open_late' => 0];
            if (($t['target_hours'] ?? false) !== false) $steps[$s]['target_h'] = (float) $t['target_hours'];
            if (!empty($t['is_done'])) {
                if (!self::in($t['completed'] ?? null, $from, $to)) continue;
                $steps[$s]['done']++; if (!empty($t['is_late'])) $steps[$s]['late']++;
                $steps[$s]['days'][] = (float) ($t['days_taken'] ?? 0);
            } else {
                $steps[$s]['open']++; if (!empty($t['is_late'])) $steps[$s]['open_late']++;
            }
        }
        foreach ($steps as &$s) {
            $s['avg'] = self::avg($s['days']); $s['median'] = Rules::median($s['days']);
            $s['p90'] = Rules::percentile($s['days'], 90); $s['late_pct'] = Rules::pct($s['late'], $s['done']);
            $s['target_days'] = $s['target_h'] === null ? null : round($s['target_h'] / 24, 1);
            unset($s['days']);
        }
        unset($s);
        $order = array_keys($this->ds->selection['clearance.turnaround.step'] ?? []);
        uksort($steps, fn ($a, $b) => (array_search($a, $order, true) ?: 99) <=> (array_search($b, $order, true) ?: 99));

        // Queues now.
        $queues = [];
        foreach ($this->ds->tasks as $t) {
            $k = (string) ($t['kind'] ?? ''); if ($k === 'ongoing_file') continue;
            $age = self::days($t['date_landed'] ?? null, $this->asOf);
            $queues[$k] ??= ['kind' => $this->label('clearance.task', 'kind', $k), 'count' => 0, 'amount' => 0.0, 'ages' => [], 'b' => [0, 0, 0, 0]];
            $queues[$k]['count']++; $queues[$k]['amount'] += (float) ($t['amount'] ?? 0); $queues[$k]['ages'][] = $age;
            $queues[$k]['b'][$age === null || $age <= 1 ? 0 : ($age <= 3 ? 1 : ($age <= 7 ? 2 : 3))]++;
        }
        foreach ($queues as &$q) { $q['oldest'] = $q['ages'] ? max(array_filter($q['ages'], fn ($x) => $x !== null) ?: [0]) : null; unset($q['ages']); }
        unset($q);
        usort($queues, fn ($a, $b) => $b['count'] <=> $a['count']);

        // Productivity per staff member (every user holding a clearance role,
        // plus anyone else who acted in the period) and per department.
        $users = []; $deptFiles = [];
        $blank = fn (int $uid, string $name) => [
            'uid' => $uid, 'user' => $name, 'dept' => implode(', ', $this->ds->deptByUser[$uid] ?? []) ?: '—',
            'role' => isset($this->ds->deptByUser[$uid]),
            'files' => [], 'opened' => 0, 'billed' => 0, 'keyed' => 0, 'approved' => 0, 'settle_prepared' => 0,
            'settle_approved' => 0, 'paid' => 0, 'cancel_requested' => 0, 'cancel_executed' => 0, 'keyed_errors' => 0,
            'reassignments' => 0, 'approve_days' => [], 'pay_days' => [], 'prep_days' => [], 'own_open_to_bill' => [],
            'own_steps' => 0, 'own_late' => 0, 'waiting' => 0, 'waiting_oldest' => null,
            'ops_closed' => 0, 'closed' => 0, 'exp_rejected_by' => 0, 'exp_rejected_of' => 0, 'pay_rejected' => 0,
            'inv_rejected' => 0, 'inv_pending' => 0, 'inv_pending_age' => [], 'inv_pending_oldest' => null,
        ];
        foreach ($this->ds->deptByUser as $uid => $_) $users[$uid] = $blank($uid, $this->ds->userNames[$uid] ?? ('User ' . $uid));
        $touch = function ($m2o, ?int $fid, ?string $what) use (&$users, &$deptFiles, $blank) {
            $uid = CD::m2oId($m2o);
            if (!$uid || $uid <= 2) return null;
            $users[$uid] ??= $blank($uid, CD::m2oName($m2o));
            if ($what) $users[$uid][$what]++;
            if ($fid) {
                $users[$uid]['files'][$fid] = true;
                foreach ($this->ds->deptByUser[$uid] ?? [] as $d) $deptFiles[$d][$fid] = true;
            }
            return $uid;
        };
        $ownerM2o = fn (array $f) => $f['owner_id'] ? [$f['owner_id'], $f['owner']] : false;
        // Opened: the file's responsible, else whoever created it (most files carry no responsible).
        foreach ($opened as $f) $touch($ownerM2o($f) ?: ($f['creator_id'] ? [$f['creator_id'], $f['creator']] : false), $f['id'], 'opened');
        foreach ($billed as $f) {
            // Billed: the billing agent who issued the file's first invoice
            // (the file's owner when no issuer is known); the opening-to-invoice
            // delay stays with the owner.
            $touch(($this->billedBy[$f['id']] ?? false) ?: $ownerM2o($f), $f['id'], 'billed');
            if (($uid = CD::m2oId($ownerM2o($f))) && isset($users[$uid]) && $f['open_to_bill'] !== null) $users[$uid]['own_open_to_bill'][] = $f['open_to_bill'];
        }
        foreach ($this->ds->expenses as $e) {
            $fid = CD::m2oId($e['file_id'] ?? false);
            if (self::in($e['date_requested'] ?? null, $from, $to)) {
                $uid = $touch($e['create_uid'] ?? false, $fid, 'keyed');
                if ($uid && ($e['state'] ?? '') === 'cancel' && ($e['cancel_reason'] ?? '') === 'error') $users[$uid]['keyed_errors']++;
            }
            if (self::in($e['date_approved'] ?? null, $from, $to) && ($uid = $touch($e['approved_by_id'] ?? false, $fid, 'approved'))) {
                $users[$uid]['approve_days'][] = self::days($e['date_submitted'] ?? null, $e['date_approved']);
            }
            if (self::in($e['date_settlement_submitted'] ?? null, $from, $to) && ($uid = $touch($e['settlement_submitted_by_id'] ?? false, $fid, 'settle_prepared'))) {
                $users[$uid]['prep_days'][] = self::days($e['date_approved'] ?? null, $e['date_settlement_submitted']);
            }
            if (self::in($e['date_settlement_approved'] ?? null, $from, $to)) $touch($e['settlement_approved_by_id'] ?? false, $fid, 'settle_approved');
            if (self::in($e['date_settled'] ?? null, $from, $to) && ($uid = $touch($e['settled_by_id'] ?? false, $fid, 'paid'))) {
                $users[$uid]['pay_days'][] = self::days($e['date_settlement_approved'] ?? null, $e['date_settled']);
            }
            if (self::in($e['date_cancel_requested'] ?? null, $from, $to)) $touch($e['cancel_requested_by_id'] ?? false, $fid, 'cancel_requested');
            if (self::in($e['date_cancelled'] ?? null, $from, $to)) {
                $touch($e['cancelled_by_id'] ?? false, $fid, 'cancel_executed');
                if (($e['cancel_reason'] ?? '') === 'reassignment') {
                    // The reassignment counts against whoever keyed the cost on the wrong file.
                    if ($k = $touch($e['create_uid'] ?? false, $fid, null)) $users[$k]['reassignments']++;
                }
            }
        }
        // Closings, credited to whoever performed them (read from the chatter).
        foreach ($this->facts as $fid => $f) {
            if ($f['ops_closed'] && $f['ops_closed'] >= $from && $f['ops_closed'] <= $to && ($a = $this->ds->opsClosedBy[$fid] ?? null)) $touch($a, $fid, 'ops_closed');
            if ($f['closed'] && $f['closed'] >= $from && $f['closed'] <= $to && ($a = $this->ds->closedBy[$fid] ?? null)) $touch($a, $fid, 'closed');
        }
        // Refusals: expenses by the person who refused / of the person who keyed
        // them; payments by the person who sent them back to Finance.
        foreach ($this->ds->rejections as $r) {
            if (!self::in($r['date'], $from, $to)) continue;
            $e = $this->ds->expenses[$r['expense']] ?? null;
            $fid = $e ? CD::m2oId($e['file_id'] ?? false) : null;
            if ($r['kind'] === 'payment') { if ($r['by']) $touch($r['by'], $fid, 'pay_rejected'); continue; }
            if ($r['by']) $touch($r['by'], $fid, 'exp_rejected_by');
            if ($e) $touch($e['create_uid'] ?? false, null, 'exp_rejected_of');
        }
        // Invoices, credited to the billing agent who issued them: issued and
        // withdrawn (cancelled before confirmation, or voided by Billing) in the
        // period, and issued but still waiting for confirmation now.
        foreach ($this->ds->moves as $m) {
            if (($m['move_type'] ?? '') !== 'out_invoice' || in_array((string) ($m['name'] ?? '/'), ['', '/'], true)) continue;
            $fid = CD::m2oId($m['logistics_file_id'] ?? false);
            $issued = self::d($m['invoice_date'] ?? null) ?? self::d($m['create_date'] ?? null);
            $state = (string) ($m['state'] ?? '');
            if ($state === 'draft') {
                if ($uid = $touch($m['create_uid'] ?? false, null, 'inv_pending')) {
                    $age = self::days($issued, $this->asOf);
                    $users[$uid]['inv_pending_age'][] = $age;
                    if ($age !== null) $users[$uid]['inv_pending_oldest'] = max($users[$uid]['inv_pending_oldest'] ?? 0, $age);
                }
            } elseif (($state === 'cancel' || !empty($m['clearance_voided'])) && self::in($issued, $from, $to)) {
                $touch($m['create_uid'] ?? false, $fid, 'inv_rejected');
            }
        }
        // Steps on the files a person owns (the turnaround view records no actor).
        foreach ($this->ds->turnaround as $t) {
            if (empty($t['is_done']) || !self::in($t['completed'] ?? null, $from, $to)) continue;
            $fid = CD::m2oId($t['file_id'] ?? false);
            $uid = $fid ? ($this->facts[$fid]['owner_id'] ?? null) : null;
            if (!$uid || !isset($users[$uid])) continue;
            $users[$uid]['own_steps']++;
            if (!empty($t['is_late'])) $users[$uid]['own_late']++;
        }
        foreach ($this->ds->tasks as $t) {
            if (($t['kind'] ?? '') === 'ongoing_file') continue;
            $uid = CD::m2oId($t['holder_user_id'] ?? false);
            if (!$uid || !isset($users[$uid])) continue;
            $users[$uid]['waiting']++;
            $age = self::days($t['date_landed'] ?? null, $this->asOf);
            if ($age !== null) $users[$uid]['waiting_oldest'] = max($users[$uid]['waiting_oldest'] ?? 0, $age);
        }
        foreach ($users as &$u) {
            $u['files'] = count($u['files']);
            foreach (['approve_days', 'pay_days', 'prep_days', 'own_open_to_bill', 'inv_pending_age'] as $k) $u[$k] = self::avg($u[$k]);
            $u['late_pct'] = Rules::pct($u['own_late'], $u['own_steps']);
            $u['error_pct'] = Rules::pct($u['keyed_errors'], $u['keyed']);
        }
        unset($u);
        $users = array_values($users);
        usort($users, fn ($a, $b) => [$b['files'], $b['role']] <=> [$a['files'], $a['role']]);
        $depts = [];
        foreach (array_keys(\App\Services\HrProductivityService::DEPARTMENTS) as $d) {
            $members = count(array_filter($this->ds->deptByUser, fn ($ds) => in_array($d, $ds, true)));
            $n = count($deptFiles[$d] ?? []);
            $depts[] = ['dept' => $d, 'members' => $members, 'files' => $n, 'per_member' => $members ? round($n / $members, 1) : null];
        }

        $billedSorted = array_values($billed);
        usort($billedSorted, fn ($a, $b) => ($a['net'] ?? $a['contribution']) <=> ($b['net'] ?? $b['contribution']));

        return [
            'by_service' => $group($opened, 'service', ['eq_containers', 'weight']),
            'by_regime' => $group($opened, 'regime', ['eq_containers']),
            'by_client' => array_slice($group($opened, 'client', ['eq_containers']), 0, 15),
            'by_port' => $group($opened, 'port'),
            'by_shipment' => $group($opened, 'shipment'),
            'wip_state' => $group($live, 'state_label', ['debours_incurred']),
            'wip_sitting' => $group($live, 'sitting_with', ['debours_incurred']),
            'wip_age' => $this->ageBuckets($live),
            'profit_service' => $prof($group($billed, 'service', $profit)),
            'profit_client' => array_slice($prof($group($billed, 'client', $profit)), 0, 15),
            'profit_regime' => $prof($group($billed, 'regime', $profit)),
            'worst_files' => array_slice($billedSorted, 0, 10),
            'best_files' => array_slice(array_reverse($billedSorted), 0, 10),
            'steps' => array_values($steps),
            'queues' => $queues,
            'users' => $users,
            'departments' => $depts,
        ];
    }

    /** Files opened before this date came from the legacy application (migration of 6 Nov 2026). */
    public const MIGRATION_DATE = '2026-11-06';

    /** Aging brackets of the worklist (days): ≤15, 16–30, 31–40, 41–60, 61–70, >70. */
    public const WL_BUCKETS = [15, 30, 40, 60, 70];

    /** Task kinds that duplicate a waiting disbursement step (read from the disbursement instead). */
    private const EXPENSE_TASK_KINDS = ['expense_approve', 'settlement_approve', 'justification_approve', 'justification_finance'];

    /** Disbursement state → [queue, date it landed there, who must act, what is awaited]. */
    private const EXPENSE_WAITING = [
        'submitted'                  => ['approvals', 'date_submitted', 'Chef de service', 'Débours à approuver'],
        'approved'                   => ['approvals', 'date_approved', 'Chef de service Finance', 'Approbation Finance'],
        'justification_submitted'    => ['approvals', 'date_justification_submitted', 'Chef de service', 'Justification d\'avance à accepter'],
        'justification_ops_approved' => ['approvals', 'date_justification_submitted', 'Chef de service Finance', 'Justification d\'avance à signer'],
        'settlement_approved'        => ['payments', 'date_settlement_approved', 'Caisse / Finance', 'Paiement à effectuer'],
    ];

    /**
     * What is waiting on each employee, as their own My Tasks in the
     * clearance application lists it: one entry per action (approval, payment,
     * cash to sign for, advance to justify, file to close...) with its file
     * and the action to take. An action a whole role may take is listed under
     * every employee holding the role. Null when Odoo cannot hand the list.
     * @return array{actions: array<int,array>, people: array<int,array>}|null
     */
    public function waitingByEmployee(): ?array
    {
        if ($this->ds->waiting === null) return null;
        $actions = []; $people = [];
        foreach ($this->ds->waiting as $a) {
            $since = substr((string) ($a['date_landed'] ?? ''), 0, 10) ?: null;
            $i = count($actions);
            $fid = (int) ($a['file_id'] ?? 0) ?: null;
            $actions[] = [
                'action' => (string) ($a['kind_label'] ?? $a['kind'] ?? '—'),
                'file_id' => $fid, 'file' => ($a['file'] ?? '') !== '' ? $a['file'] : ((string) ($a['name'] ?? '') ?: '—'),
                'client' => ($a['client'] ?? '') !== '' ? $a['client'] : '—',
                'detail' => (string) ($a['detail'] ?? ''), 'amount' => (float) ($a['amount'] ?? 0),
                'date' => $since ? self::fr($since) : '—', 'age' => $since ? self::days($since, $this->asOf) : null,
            ];
            $users = array_values(array_filter((array) ($a['users'] ?? []), fn ($u) => !empty($u['name'])));
            if (!$users) $users = [['name' => 'Aucun titulaire (rôle non attribué)']];
            foreach ($users as $u) {
                $n = (string) $u['name'];
                $people[$n] ??= ['name' => $n, 'n' => 0, 'amount' => 0.0, 'oldest' => null, 'idx' => []];
                $people[$n]['n']++;
                $people[$n]['amount'] += max(0, $actions[$i]['amount']);
                if ($actions[$i]['age'] !== null) $people[$n]['oldest'] = max($people[$n]['oldest'] ?? 0, $actions[$i]['age']);
                $people[$n]['idx'][] = $i;
            }
        }
        foreach ($people as &$p) {
            usort($p['idx'], fn ($x, $y) => ($actions[$y]['age'] ?? -1) <=> ($actions[$x]['age'] ?? -1));
        }
        unset($p);
        $people = array_values($people);
        usort($people, fn ($x, $y) => [$y['n'], $x['name']] <=> [$x['n'], $y['name']]);
        return ['actions' => $actions, 'people' => $people];
    }

    /**
     * Efficacité et délais — what is stuck now, file by file: eleven queues
     * (each row: file, client, age in days, amount, who must act, detail),
     * the aging of each queue and a per-client summary. Live snapshot as
     * of today, independent of the period filter.
     */
    public function worklist(): array
    {
        $now = $this->asOf;
        $F = $this->facts;
        $rows = []; $notes = [];
        $add = function (string $q, ?int $fid, ?string $since, float $amt, string $who, string $detail, array $extra = []) use (&$rows, $F, $now) {
            $f = $fid ? ($F[$fid] ?? null) : null;
            $rows[] = $extra + ['q' => $q, 'key' => $q . ':' . ($extra['ref'] ?? $fid), 'date' => $since ? self::fr($since) : '—', 'file_id' => $fid, 'file' => $f['name'] ?? '—', 'client' => $f['client'] ?? '—',
                'age' => $since ? self::days($since, $now) : null,
                'origin' => $f ? (($f['opened'] ?? $f['created'] ?? null) && ($f['opened'] ?? '9999') < self::MIGRATION_DATE ? 'Legacy' : 'Odoo') : '—', 'amount' => round($amt), 'who' => $who ?: '—', 'detail' => $detail,
                // What the clearance application itself says is holding the file now.
                'now' => $f && ($f['sitting_with'] ?? '—') !== '—' ? trim($f['sitting_with'] . ($f['waiting_for'] !== '' ? ' — ' . $f['waiting_for'] : '')) : ''];
        };
        // Live = not yet billed per the file's own billing status (a file
        // returned by billing is "reopened" even if an earlier invoice exists).
        // A closed file is never live: closing is the latest action, even when
        // the billing status still reads "reopened" (closed after a credit note).
        $live = fn ($f) => !in_array((string) ($this->ds->files[$f['id']]['billing_status'] ?? ''), ['billed'], true)
            && !in_array($f['state'], ['done', 'cancel', 'imported'], true);

        // Open actions by file (approvals, urgent débours) — they block billing.
        $approvals = []; $kinds = $this->ds->selection['clearance.task.kind'] ?? [];
        foreach ($this->ds->tasks as $t) {
            $k = (string) ($t['kind'] ?? '');
            if ($k === 'ongoing_file' || !preg_match('/approv|valid/i', $k . ' ' . ($kinds[$k] ?? ''))) continue;
            // Approvals on a disbursement are read from the disbursement itself, below: the
            // task list only shows the kinds the BMS's own Odoo login may act on, so Finance's
            // approvals were missing from it and their files stayed under "returned".
            if (in_array($k, self::EXPENSE_TASK_KINDS, true)) continue;
            $fid = CD::m2oId($t['file_id'] ?? false);
            if ($fid) $approvals[$fid] = true;
            $add('approvals', $fid, self::d($t['date_landed'] ?? null), (float) ($t['amount'] ?? 0),
                CD::m2oName($t['holder_user_id'] ?? false), $kinds[$k] ?? $k, ['ref' => 't' . ($t['id'] ?? '')]);
        }
        $urgent = []; $advOpen = []; $paying = []; $lastDebours = []; $stLabel = $this->ds->selection['logistics.expense.state'] ?? [];
        foreach ($this->ds->expenses as $e) {
            $fid = CD::m2oId($e['file_id'] ?? false);
            $st = (string) ($e['state'] ?? '');
            if ($st === 'cancel' || !$fid) continue;
            $last = self::d($e['date_settled'] ?? null) ?? self::d($e['date_approved'] ?? null) ?? self::d($e['date_requested'] ?? null);
            if ($last && (!isset($lastDebours[$fid]) || $last > $lastDebours[$fid])) $lastDebours[$fid] = $last;
            // The disbursement step that waits on somebody, in the order the money moves.
            if (empty($e['is_legacy']) && isset(self::EXPENSE_WAITING[$st])) {
                [$queue, $dateField, $who, $what] = self::EXPENSE_WAITING[$st];
                if ($queue === 'approvals') $approvals[$fid] = true; else $paying[$fid] = true;
                $add($queue, $fid, self::d($e[$dateField] ?? null) ?? self::d($e['date_requested'] ?? null), (float) ($e['amount'] ?? 0), $who,
                    $what . ' · ' . CD::m2oName($e['category_id'] ?? false) . ' · ' . (string) ($e['name'] ?? ''), ['ref' => 'x' . $e['id']]);
            }
            // An advance to justify, as the clearance application itself lists it: paid out,
            // of a category that requires justification, and no justification submitted yet.
            // (One already submitted is an approval; one justified is no longer listed; an
            // advance of a category that needs no justification never was to justify.)
            if (Rules::isOpenAdvance($e) && $st === 'settled' && !empty($e['justification_required'])) {
                $advOpen[$fid] = true;
                $desc = $this->ds->expenseDesc[(int) $e['id']] ?? '';
                $add('advances', $fid, self::d($e['date_settled'] ?? null), (float) ($e['amount'] ?? 0),
                    CD::m2oName($e['employee_id'] ?? false),
                    'Avance du ' . self::fr(self::d($e['date_settled'] ?? null)) . ', en attente depuis ' . (self::days($e['date_settled'] ?? null, $now) ?? '—') . ' j · ' . trim(($desc !== '' ? $desc . ' · ' : '') . CD::m2oName($e['category_id'] ?? false) . ' · ' . ($e['name'] ?? '') . ' · ' . ($stLabel[$st] ?? $st), ' ·'),
                    ['ref' => 'e' . $e['id']]);
            }
            // Urgent débours still to convert into a regular one (elite_clearance's own flag).
            if (!empty($e['category_is_urgent']) && !empty($e['can_convert_urgent'])) {
                $urgent[$fid] = true;
                $add('urgent', $fid, self::d($e['date_requested'] ?? null), (float) ($e['amount'] ?? 0),
                    CD::m2oName($e['employee_id'] ?? false) ?: CD::m2oName($e['create_uid'] ?? false),
                    CD::m2oName($e['category_id'] ?? false) . ' · ' . ($stLabel[$st] ?? $st), ['ref' => 'e' . $e['id']]);
            }
        }

        $lastReopen = [];
        foreach ($this->ds->reopenings as $r) {
            $fid = CD::m2oId($r['file_id'] ?? false);
            if ($fid && (!isset($lastReopen[$fid]) || (string) $r['date'] > (string) $lastReopen[$fid]['date'])) $lastReopen[$fid] = $r;
        }
        foreach ($F as $id => $f) {
            if (!$live($f)) {
                $bsx = (string) ($this->ds->files[$id]['billing_status'] ?? '');
                if ($f['state'] === 'ops_closed' && $bsx === 'billed') {
                    $add('to_close', $id, $f['billed'], $f['fees'], $f['owner'], 'Facturé le ' . self::fr($f['billed']) . ' · reste à clôturer'
                        . ($f['balance_due'] > 0.5 ? ' · solde client ' . number_format($f['balance_due'], 0, ',', ' ') : ''));
                }
                if ($f['net'] !== null && $f['net'] < 0 && $f['billed'] && self::days($f['billed'], $now) <= 365) {
                    $add('loss', $id, $f['billed'], $f['net'], $f['owner'], 'Honoraires ' . number_format($f['fees'], 0, ',', ' ')
                        . ' · coûts ' . number_format((float) $f['overhead'], 0, ',', ' ') . ($f['undercharge'] > 0.5 ? ' · débours absorbés' : ''));
                }
                continue;
            }
            $raw = $this->ds->files[$id] ?? [];
            $bs = (string) ($raw['billing_status'] ?? '');
            $miss = $this->ds->missingDocs[$id] ?? [];
            $ret = null;
            if ($bs === 'reopened' && $f['state'] === 'ops_closed') {
                // Returned by billing, then closed for operations again: it is back with billing.
                $add('to_bill', $id, $f['ops_closed'], $f['debours_incurred'], $f['owner'], 'Retourné par la facturation puis clôturé de nouveau pour les opérations le ' . self::fr($f['ops_closed']) . ' · à refacturer');
                $ret = true;
            } elseif ($bs === 'reopened') {
                $ro = $lastReopen[$id] ?? null;
                $note = $this->ds->billingReturns[$id] ?? null;
                $why = $ro ? CD::m2oName($ro['reason_id'] ?? false) : CD::m2oName($raw['last_reopen_reason_id'] ?? false);
                $ret = $ro ? self::d($ro['date'] ?? null) : ($note['date'] ?? null);
                // One queue per file: once an approval, an urgent débours or an advance to
                // justify is listed for it, that queue shows what blocks it now, not this one.
                if (empty($approvals[$id]) && empty($paying[$id]) && empty($urgent[$id]) && empty($advOpen[$id])) $add('returned', $id, $ret, $f['debours_incurred'], $f['owner'],
                    ($why && $why !== '—' ? $why : 'Motif non renseigné') . ($ro ? ' · par ' . CD::m2oName($ro['user_id'] ?? false) : ''),
                    ['note' => mb_substr(($ro ? ($this->ds->reopenNotes[(int) ($ro['id'] ?? 0)] ?? null) : null) ?? ($note['text'] ?? ''), 0, 400)]);
                $ret = $ret ?? true;
            } elseif ($f['state'] === 'ops_closed' && $bs === 'not_billed') {
                $add('to_bill', $id, $f['ops_closed'], $f['debours_incurred'], $f['owner'], 'OK pour facturation depuis le ' . self::fr($f['ops_closed']));
                $ret = true; // listed once: not also under "Prêts à facturer"
            }
            $ws = (string) ($raw['waiver_state'] ?? '');
            if (in_array($ws, ['approved', 'requested'], true)) {
                $wd = self::d($raw['waiver_date'] ?? null) ?? self::d($raw['waiver_requested_date'] ?? null) ?? $f['opened'];
                $head = 'Dossier ouvert le ' . self::fr($f['opened']) . ' · dérogation ' . ($ws === 'approved' ? 'accordée' : 'demandée') . ' le ' . self::fr($wd);
                if ($miss) {
                    foreach ($miss as $k => $doc) {
                        $add('waiver', $id, $wd, 0, $f['owner'], 'En attente : ' . $doc . ' · ' . $head . ' · ' . (self::days($wd, $now) ?? '—') . ' j',
                            ['ref' => 'w' . $id . '_' . $k, 'doc' => $doc]);
                    }
                } else {
                    $add('waiver', $id, $wd, 0, $f['owner'], 'Aucun document en attente · ' . $head, ['ref' => 'w' . $id]);
                }
            }
            $ld = $lastDebours[$id] ?? null;
            if (in_array($f['state'], ['ops_closed', 'in_progress'], true) && !$miss && !$ret && empty($approvals[$id]) && empty($paying[$id]) && empty($advOpen[$id]) && empty($urgent[$id])
                && $ld && self::days($ld, $now) > 10) {
                $add('ready', $id, $ld, $f['debours_incurred'], $f['owner'], 'Dernier débours le ' . self::fr($ld) . ' · aucun blocage');
            }
        }
        foreach ($this->ds->moves as $m) {
            if (($m['state'] ?? '') !== 'draft' || !empty($m['clearance_voided']) || ($m['move_type'] ?? '') !== 'out_invoice') continue;
            $fid = CD::m2oId($m['logistics_file_id'] ?? false);
            $add('drafts', $fid, self::d($m['invoice_date'] ?? null) ?? self::d($m['create_date'] ?? null), (float) ($m['amount_untaxed'] ?? 0),
                CD::m2oName($m['create_uid'] ?? false), 'Facture émise non confirmée' . (!empty($m['invoice_date']) ? ' du ' . self::fr(self::d($m['invoice_date'])) : ''), ['ref' => 'm' . $m['id']]);
        }

        $defs = [
            'ready'     => ['Prêts à facturer — aucun blocage', 'Aucun document manquant, aucun retour, aucune approbation, aucun paiement, aucune avance à justifier ni débours urgent en attente, dernier débours il y a plus de 10 jours, non facturé.', 'Débours à refacturer'],
            'to_bill'   => ['À facturer (clôturés opérations)', 'Dossiers « OK pour facturation » (clôturés pour les opérations) et pas encore facturés. Âge depuis la clôture.', 'Débours à refacturer'],
            'returned'  => ['Retournés par la facturation', 'Dossiers renvoyés aux opérations par la facturation (statut « réouvert ») et que rien d\'autre ne retient : un dossier retourné qui attend une approbation, un paiement, un débours urgent ou une avance à justifier figure dans cette file-là. Motif et commentaire saisis au retour. Âge depuis le retour.', 'Débours à refacturer'],
            'drafts'    => ['Factures émises non confirmées', 'Factures émises dans l\'application de dédouanement et pas encore confirmées en comptabilité. Montant HT.', 'Montant HT'],
            'advances'  => ['Avances à justifier', 'Avances payées au personnel, d\'une catégorie soumise à justification, et dont la justification n\'a pas encore été déposée à ce jour : date de l\'avance, jours en attente depuis, et objet. Une avance justifiée, ou dont la justification est déposée (elle passe en approbation), n\'y figure plus. Âge depuis le paiement.', 'Avance'],
            'approvals' => ['Approbations en attente', 'Débours à approuver par le chef de service ou par la Finance, justifications d\'avance à accepter ou à signer, et autres approbations en attente dans l\'application (dérogations, refacturations, ouvertures). Une ligne par élément. Âge depuis l\'arrivée dans la file.', 'Montant'],
            'payments'  => ['Débours à payer', 'Débours approuvés par la Finance et pas encore payés par la caisse ou la banque. Âge depuis l\'approbation Finance.', 'Montant'],
            'waiver'    => ['Dérogations documentaires', 'Dossiers sous dérogation documentaire (accordée ou demandée) : une ligne par document obligatoire encore en attente, avec la date d\'ouverture du dossier, la date de la dérogation et les jours écoulés depuis la dérogation jusqu\'à aujourd\'hui.', '—'],
            'urgent'    => ['Débours urgents non convertis', 'Débours de catégorie urgente que l\'application signale comme encore à convertir.', 'Montant'],
            'to_close'  => ['Dossiers à clôturer', 'Dossiers « OK pour facturation » déjà facturés mais pas encore clôturés. Âge depuis la facture.', 'Honoraires facturés'],
            'loss'      => ['Dossiers déficitaires', 'Dossiers facturés sur 12 mois dont la marge nette est négative (honoraires − débours absorbés − part des coûts).', 'Marge nette'],
        ];
        $queues = [];
        foreach ($defs as $q => [$label, $def, $amtLabel]) {
            $r = array_values(array_filter($rows, fn ($x) => $x['q'] === $q));
            usort($r, fn ($a, $b) => (($b['age'] ?? -1) * max(1, abs($b['amount']))) <=> (($a['age'] ?? -1) * max(1, abs($a['amount']))));
            $b = array_fill(0, count(self::WL_BUCKETS) + 1, 0); $missing = 0; $oldest = null;
            foreach ($r as $x) {
                if ($x['age'] === null) { $missing++; continue; }
                $i = 0; while ($i < count(self::WL_BUCKETS) && $x['age'] > self::WL_BUCKETS[$i]) $i++;
                $b[$i]++; $oldest = max($oldest ?? 0, $x['age']);
            }
            $queues[$q] = ['key' => $q, 'label' => $label, 'definition' => $def, 'amount_label' => $amtLabel, 'count' => count($r),
                'amount' => array_sum(array_column($r, 'amount')), 'oldest' => $oldest, 'buckets' => $b, 'no_date' => $missing,
                'files' => count(array_unique(array_filter(array_column($r, 'file_id')))), 'rows' => $r];
        }
        $clients = [];
        foreach ($rows as $x) {
            $c = $x['client'];
            $clients[$c] ??= ['client' => $c, 'n' => array_fill_keys(array_keys($defs), 0), 'stuck' => 0.0, 'oldest' => 0];
            $clients[$c]['n'][$x['q']]++;
            if ($x['q'] !== 'loss') $clients[$c]['stuck'] += max(0, $x['amount']);
            $clients[$c]['oldest'] = max($clients[$c]['oldest'], (int) $x['age']);
        }
        usort($clients, fn ($a, $b) => $b['stuck'] <=> $a['stuck']);
        return ['as_of' => $now, 'buckets' => self::WL_BUCKETS, 'queues' => $queues, 'clients' => $clients,
            'people' => $this->waitingByEmployee()];
    }

    /**
     * Time to close (TTC) and the overall delay score, month by month over
     * the 12 months to $asOf.
     *  - TTC: days from the file's opening by Customer Service to its
     *    closing (billed and closed), for files closed in the month.
     *  - Delay score: average days over target per workflow step completed
     *    in the month, every step weighted by how many were completed (so it
     *    equals Σ days late ÷ steps measured). On-time steps count as 0.
     */
    public function timeToClose(int $n = 12): array
    {
        $end = new \DateTimeImmutable(substr($this->asOf, 0, 7) . '-01');
        $months = [];
        for ($i = $n - 1; $i >= 0; $i--) {
            $m = $end->modify("-{$i} months");
            $months[$m->format('Y-m')] = ['ym' => $m->format('Y-m'), 'label' => $m->format('m/Y'), 'ttc' => [], 'files' => [],
                                          'late_sum' => 0.0, 'steps' => 0, 'by_step' => []];
        }
        foreach ($this->facts as $f) {
            if (!$f['closed'] || !$f['opened']) continue;
            $ym = substr($f['closed'], 0, 7);
            if (!isset($months[$ym])) continue;
            $ttc = self::days($f['opened'], $f['closed']);
            if ($ttc === null || $ttc < 0) continue;
            $months[$ym]['ttc'][] = $ttc;
            $months[$ym]['files'][] = ['id' => $f['id'], 'name' => $f['name'], 'client' => $f['client'], 'owner' => $f['owner'],
                'opened' => self::fr($f['opened']), 'billed' => self::fr($f['billed']), 'closed' => self::fr($f['closed']), 'ttc' => $ttc,
                'open_to_bill' => $f['open_to_bill'], 'bill_to_close' => $f['billed'] ? self::days($f['billed'], $f['closed']) : null];
        }
        foreach ($this->ds->turnaround as $t) {
            if (empty($t['is_done']) || ($t['target_hours'] ?? false) === false || (float) $t['target_hours'] <= 0) continue;
            $c = self::d($t['completed'] ?? null);
            if (!$c || !isset($months[$ym = substr($c, 0, 7)])) continue;
            $late = max(0.0, (float) ($t['days_taken'] ?? 0) - (float) $t['target_hours'] / 24);
            $s = (string) ($t['step'] ?? '');
            $months[$ym]['late_sum'] += $late; $months[$ym]['steps']++;
            $months[$ym]['by_step'][$s] ??= ['label' => $this->label('clearance.turnaround', 'step', $s), 'n' => 0, 'late' => 0.0, 'late_n' => 0];
            $months[$ym]['by_step'][$s]['n']++; $months[$ym]['by_step'][$s]['late'] += $late; if ($late > 0) $months[$ym]['by_step'][$s]['late_n']++;
        }
        $allLate = 0.0; $allSteps = 0; $allTtc = [];
        foreach ($months as &$m) {
            usort($m['files'], fn ($a, $b) => $b['ttc'] <=> $a['ttc']);
            $m['count'] = count($m['ttc']);
            $m['avg_ttc'] = self::avg($m['ttc']);
            $m['median_ttc'] = $m['ttc'] ? Rules::median($m['ttc']) : null;
            $m['delay_score'] = $m['steps'] ? round($m['late_sum'] / $m['steps'], 1) : null;
            $rows = [];
            foreach ($m['by_step'] as $st) {
                $rows[] = ['label' => $st['label'], 'n' => $st['n'], 'avg_late' => round($st['late'] / $st['n'], 1),
                           'late_pct' => round(100 * $st['late_n'] / $st['n']), 'weight_pct' => round(100 * $st['n'] / $m['steps']),
                           'contribution' => round($st['late'] / $m['steps'], 2)];
            }
            usort($rows, fn ($a, $b) => $b['contribution'] <=> $a['contribution']);
            $m['by_step'] = $rows;
            $allLate += $m['late_sum']; $allSteps += $m['steps']; array_push($allTtc, ...$m['ttc']);
            unset($m['ttc'], $m['late_sum']);
        }
        unset($m);
        $cur = $months[substr($this->asOf, 0, 7)] ?? null;
        return ['months' => array_values($months),
                'score_12m' => $allSteps ? round($allLate / $allSteps, 1) : null, 'ttc_12m' => self::avg($allTtc),
                'score_month' => $cur['delay_score'] ?? null, 'ttc_month' => $cur['avg_ttc'] ?? null];
    }

    /**
     * The same two measures for the filter window: one point per day
     * (Sundays left out) when the window sits inside one month, and the
     * delay broken down by workflow step over the whole window.
     */
    public function delayWindow(string $from, string $to): array
    {
        $to = min($to, $this->asOf);
        $daily = substr($from, 0, 7) === substr($to, 0, 7);
        $days = [];
        if ($daily) {
            $d = new \DateTimeImmutable(substr($from, 0, 7) . '-01');
            $last = $d->modify('last day of this month')->format('Y-m-d');
            for (; $d->format('Y-m-d') <= $last; $d = $d->modify('+1 day')) {
                if ($d->format('N') === '7') continue;
                $days[$d->format('Y-m-d')] = ['date' => $d->format('Y-m-d'), 'label' => $d->format('d/m'), 'ttc' => [], 'late' => 0.0, 'steps' => 0,
                                              'future' => $d->format('Y-m-d') > $this->asOf];
            }
            foreach ($this->facts as $f) {
                if (!$f['closed'] || !$f['opened'] || !isset($days[$f['closed']])) continue;
                $t = self::days($f['opened'], $f['closed']);
                if ($t !== null && $t >= 0) $days[$f['closed']]['ttc'][] = $t;
            }
        }
        $by = []; $sum = 0.0; $n = 0;
        foreach ($this->ds->turnaround as $t) {
            if (empty($t['is_done']) || ($t['target_hours'] ?? false) === false || (float) $t['target_hours'] <= 0) continue;
            $c = self::d($t['completed'] ?? null);
            if (!$c || $c < $from || $c > $to) continue;
            $late = max(0.0, (float) ($t['days_taken'] ?? 0) - (float) $t['target_hours'] / 24);
            $s = (string) ($t['step'] ?? '');
            $by[$s] ??= ['label' => $this->label('clearance.turnaround', 'step', $s), 'n' => 0, 'late' => 0.0, 'late_n' => 0];
            $by[$s]['n']++; $by[$s]['late'] += $late; if ($late > 0) $by[$s]['late_n']++;
            $sum += $late; $n++;
            if (isset($days[$c])) { $days[$c]['late'] += $late; $days[$c]['steps']++; }
        }
        $steps = [];
        foreach ($by as $b) {
            $steps[] = ['label' => $b['label'], 'n' => $b['n'], 'avg_late' => round($b['late'] / $b['n'], 2),
                        'late_pct' => round(100 * $b['late_n'] / $b['n']), 'contribution' => $n ? round($b['late'] / $n, 2) : 0];
        }
        usort($steps, fn ($a, $b) => $b['contribution'] <=> $a['contribution']);
        $points = [];
        foreach ($days as $d) {
            $points[] = ['date' => $d['date'], 'label' => $d['label'], 'future' => $d['future'], 'count' => count($d['ttc']),
                         'avg_ttc' => self::avg($d['ttc']), 'median_ttc' => $d['ttc'] ? Rules::median($d['ttc']) : null,
                         'delay_score' => $d['steps'] ? round($d['late'] / $d['steps'], 2) : null, 'steps' => $d['steps']];
        }
        return ['daily' => $daily, 'from' => $from, 'to' => $to, 'points' => $points, 'steps' => $steps,
                'score' => $n ? round($sum / $n, 2) : null, 'measured' => $n];
    }

    private static function fr(?string $d): string
    {
        return $d ? substr($d, 8, 2) . '/' . substr($d, 5, 2) . '/' . substr($d, 0, 4) : '—';
    }

    private function ageBuckets(array $rows): array
    {
        $b = ['0–7 days' => 0, '8–15 days' => 0, '16–30 days' => 0, '31–60 days' => 0, 'over 60 days' => 0];
        foreach ($rows as $r) {
            $a = (int) ($r['age'] ?? 0);
            $k = $a <= 7 ? '0–7 days' : ($a <= 15 ? '8–15 days' : ($a <= 30 ? '16–30 days' : ($a <= 60 ? '31–60 days' : 'over 60 days')));
            $b[$k]++;
        }
        return $b;
    }

    // ── trends and forecast ────────────────────────────────────────────
    public function trends(string $to, int $n = 12): array
    {
        $out = [];
        $end = new \DateTimeImmutable(substr($to, 0, 7) . '-01');
        for ($i = $n - 1; $i >= 0; $i--) {
            $m = $end->modify("-{$i} months");
            $f = $m->format('Y-m-01'); $t = min($m->format('Y-m-t'), $this->asOf);
            if ($f > $this->asOf) continue;
            $k = $this->kpis($f, $t);
            $out[$m->format('Y-m')] = ['label' => $m->format('M y')] + $k;
        }
        return $out;
    }

    public function forecast(string $to): array
    {
        $year = (int) substr($to, 0, 4);
        $curYm = substr($this->asOf, 0, 7);
        $rows = [];
        for ($m = 1; $m <= 12; $m++) {
            $ym = sprintf('%04d-%02d', $year, $m);
            $from = $ym . '-01';
            $last = (new \DateTimeImmutable($from))->format('Y-m-t');
            $rows[$ym] = ['label' => (new \DateTimeImmutable($from))->format('M'), 'actual_files' => null, 'actual_fees' => null,
                          'forecast_files' => null, 'forecast_fees' => null, 'partial' => $ym === $curYm];
            if ($from <= $this->asOf) {
                $k = $this->kpis($from, min($last, $this->asOf));
                $rows[$ym]['actual_files'] = $k['files_billed']; $rows[$ym]['actual_fees'] = $k['fees'];
            }
        }
        $full = array_filter($rows, fn ($r, $ym) => $r['actual_files'] !== null && $ym < $curYm, ARRAY_FILTER_USE_BOTH);
        $last3 = array_slice($full, -3, 3, true);
        $avgFiles = $last3 ? array_sum(array_column($last3, 'actual_files')) / count($last3) : 0;
        $avgFees = $last3 ? array_sum(array_column($last3, 'actual_fees')) / count($last3) : 0;
        $projFiles = array_sum(array_column($full, 'actual_files'));
        $projFees = array_sum(array_column($full, 'actual_fees'));
        foreach ($rows as $ym => &$r) {
            if ($ym >= $curYm || $r['actual_files'] === null) {
                $r['forecast_files'] = round($avgFiles, 1); $r['forecast_fees'] = round($avgFees);
                $projFiles += $avgFiles; $projFees += $avgFees;
            }
        }
        unset($r);

        $d90 = (new \DateTimeImmutable($this->asOf))->modify('-90 days')->format('Y-m-d');
        $k90 = $this->kpis($d90, $this->asOf);
        $avgFee = $k90['revenue_per_file'];
        $live = array_filter($this->facts, fn ($f) => in_array($f['state'], self::LIVE, true));
        $byState = [];
        foreach ($live as $f) {
            $byState[$f['state_label']]['files'] = ($byState[$f['state_label']]['files'] ?? 0) + 1;
            $byState[$f['state_label']]['debours'] = ($byState[$f['state_label']]['debours'] ?? 0) + $f['debours_incurred'];
        }
        return [
            'months' => $rows, 'basis_months' => array_keys($last3),
            'avg_files' => $avgFiles, 'avg_fees' => $avgFees,
            'fy_files' => round($projFiles), 'fy_fees' => round($projFees),
            'avg_fee_90' => $avgFee, 'pipeline_files' => count($live),
            'pipeline_fees' => $avgFee !== null ? count($live) * $avgFee : null,
            'pipeline_debours' => array_sum(array_column($live, 'debours_incurred')),
            'pipeline_by_state' => $byState,
        ];
    }
}
