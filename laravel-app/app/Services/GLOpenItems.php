<?php
declare(strict_types=1);

namespace App\Services;

use App\Odoo\OdooClient;

/**
 * Open receivable / payable items rebuilt from the general ledger, shaped
 * like account.move records so ReceivablesService / PayablesService can age
 * them unchanged.
 *
 * Used when a tenant has no open customer invoices / vendor bills but its
 * ledger carries the balances anyway (sales and purchases migrated or
 * posted as journal entries — Elimelec). Per partner, the net balance of the
 * unreconciled lines is the amount owed; it is allocated to the most recent
 * lines first (oldest items assumed settled first, FIFO), so the total ties
 * to the ledger and ageing reflects the newest unpaid documents.
 */
final class GLOpenItems
{
    public function __construct(private OdooClient $odoo) {}

    /**
     * @param 'receivable'|'payable' $side
     * @return array<int, array<string, mixed>> invoice-shaped records
     */
    /**
     * Open items AS AT a past date (period filter: YTD September → 30/09).
     *
     * Reconciliation state is only known for today, so the position at a
     * past date is rebuilt from the ledger: each partner's net balance on the
     * receivable / payable accounts from lines dated on or before $asOf, then
     * allocated to that partner's most recent lines (FIFO, as fetch() does)
     * so the ageing reflects the newest unpaid documents at that date.
     *
     * @param 'receivable'|'payable' $side
     * @return array<int, array<string, mixed>> invoice-shaped records
     */
    public function fetchAsOf(string $side, \DateTimeImmutable $asOf): array
    {
        $receivable = $side === 'receivable';
        $ids = array_keys($this->accounts($receivable));
        if (!$ids) return [];
        $d = $asOf->format('Y-m-d');
        $sign = $receivable ? 1.0 : -1.0;

        // 1. Net balance per partner at the date.
        $net = [];
        foreach ((array) $this->odoo->callModel('account.move.line', 'read_group', [
            'domain'  => [['parent_state', '=', 'posted'], ['account_id', 'in', $ids], ['date', '<=', $d]],
            'fields'  => ['balance:sum'], 'groupby' => ['partner_id'], 'lazy' => false,
        ]) as $g) {
            $amt = $sign * (float) ($g['balance'] ?? 0);
            if (abs($amt) < 0.5) continue;
            $pid = is_array($g['partner_id'] ?? null) ? (int) $g['partner_id'][0] : 0;
            $net[$pid] = ['amt' => $amt, 'left' => abs($amt), 'partner' => $g['partner_id'] ?? false];
        }
        if (!$net) return [];

        // 2. Walk lines newest first and allocate each partner's net to the
        //    lines carrying its sign, until every partner is covered.
        $records = [];
        $pending = count($net);
        $offset = 0;
        $partnerIds = array_values(array_filter(array_keys($net)));
        $domain = [['parent_state', '=', 'posted'], ['account_id', 'in', $ids], ['date', '<=', $d]];
        if (!isset($net[0])) $domain[] = ['partner_id', 'in', $partnerIds];
        do {
            $batch = $this->odoo->searchRead('account.move.line', $domain,
                ['id', 'move_name', 'partner_id', 'date', 'date_maturity', 'balance'],
                ['offset' => $offset, 'limit' => 2000, 'order' => 'date desc, id desc']);
            foreach ($batch as $l) {
                $pid = is_array($l['partner_id'] ?? null) ? (int) $l['partner_id'][0] : 0;
                if (!isset($net[$pid]) || $net[$pid]['left'] < 0.5) continue;
                $amt = $sign * (float) ($l['balance'] ?? 0);
                if (abs($amt) < 0.005 || (($amt > 0) !== ($net[$pid]['amt'] > 0))) continue;
                $take = min(abs($amt), $net[$pid]['left']);
                $net[$pid]['left'] -= $take;
                if ($net[$pid]['left'] < 0.5) $pending--;
                $signed = $net[$pid]['amt'] > 0 ? $take : -$take;
                $records[] = [
                    'id'                     => (int) $l['id'],
                    'name'                   => (string) ($l['move_name'] ?? ''),
                    'partner_id'             => $net[$pid]['partner'],
                    'invoice_date'           => $l['date'] ?: false,
                    'invoice_date_due'       => ($l['date_maturity'] ?? false) ?: ($l['date'] ?: false),
                    'amount_total_signed'    => $signed,
                    'amount_residual_signed' => $signed,
                    'amount_residual'        => $take,
                    'move_type'              => $receivable ? ($signed > 0 ? 'out_invoice' : 'out_refund')
                                                            : ($signed > 0 ? 'in_invoice' : 'in_refund'),
                ];
            }
            $offset += 2000;
        } while ($pending > 0 && count($batch) === 2000);

        usort($records, fn ($a, $b) => strcmp((string) $a['invoice_date_due'], (string) $b['invoice_date_due']));
        return $records;
    }

    /** @return array<int,bool> receivable / payable account ids => reconcilable */
    private function accounts(bool $receivable): array
    {
        $acctFields = array_keys((array) $this->odoo->callModel('account.account', 'fields_get', ['attributes' => ['type']]));
        $typeClause = in_array('account_type', $acctFields, true)
            ? ['account_type', '=', $receivable ? 'asset_receivable' : 'liability_payable']
            : ['internal_type', '=', $receivable ? 'receivable' : 'payable'];
        $out = [];
        foreach ($this->odoo->searchRead('account.account', [
            '|', $typeClause, ['code', '=like', $receivable ? '411%' : '401%'],
        ], ['id', 'reconcile'], []) as $a) {
            $out[(int) $a['id']] = !empty($a['reconcile']);
        }
        return $out;
    }

    public function fetch(string $side): array
    {
        $receivable = $side === 'receivable';
        // Odoo 16+ types accounts with account_type; Odoo 15 and earlier
        // with internal_type (an unknown field makes Odoo reject the search).
        $acctFields = array_keys((array) $this->odoo->callModel('account.account', 'fields_get', ['attributes' => ['type']]));
        $typeClause = in_array('account_type', $acctFields, true)
            ? ['account_type', '=', $receivable ? 'asset_receivable' : 'liability_payable']
            : ['internal_type', '=', $receivable ? 'receivable' : 'payable'];
        $accounts = $this->odoo->searchRead('account.account', [
            '|', $typeClause, ['code', '=like', $receivable ? '411%' : '401%'],
        ], ['id', 'reconcile'], []);
        if (!$accounts) return [];
        $reconcilable = [];
        foreach ($accounts as $a) $reconcilable[(int) $a['id']] = !empty($a['reconcile']);

        $lines = [];
        $offset = 0;
        do {
            $batch = $this->odoo->searchRead('account.move.line', [
                ['parent_state', '=', 'posted'],
                ['account_id', 'in', array_keys($reconcilable)],
                ['reconciled', '=', false],
            ], ['id', 'move_name', 'partner_id', 'account_id', 'date', 'date_maturity', 'balance', 'amount_residual'],
               ['offset' => $offset, 'limit' => 2000, 'order' => 'date asc, id asc']);
            foreach ($batch as $l) $lines[] = $l;
            $offset += 2000;
        } while (count($batch) === 2000);

        // Signed so that "owed" is positive: debit for AR, credit for AP.
        $sign = $receivable ? 1.0 : -1.0;
        $byPartner = [];
        foreach ($lines as $l) {
            $aid = is_array($l['account_id'] ?? null) ? (int) $l['account_id'][0] : 0;
            $amt = !empty($reconcilable[$aid]) ? (float) ($l['amount_residual'] ?? 0) : (float) ($l['balance'] ?? 0);
            $amt *= $sign;
            if (abs($amt) < 0.005) continue;
            $pid = is_array($l['partner_id'] ?? null) ? (int) $l['partner_id'][0] : 0;
            $byPartner[$pid]['partner'] = $pid ? $l['partner_id'] : false;
            $byPartner[$pid]['lines'][] = $l + ['_amt' => $amt];
        }

        $records = [];
        foreach ($byPartner as $pid => $g) {
            $net = array_sum(array_column($g['lines'], '_amt'));
            if (abs($net) < 0.5) continue;
            // Allocate the net to the newest lines carrying the same sign.
            $remaining = abs($net);
            foreach (array_reverse($g['lines']) as $l) {
                if ($remaining < 0.5) break;
                if (($l['_amt'] > 0) !== ($net > 0)) continue;
                $take = min(abs($l['_amt']), $remaining);
                $remaining -= $take;
                $signed = $net > 0 ? $take : -$take;
                $records[] = [
                    'id'                     => (int) $l['id'],
                    'name'                   => (string) ($l['move_name'] ?? ''),
                    'partner_id'             => $g['partner'],
                    'invoice_date'           => $l['date'] ?: false,
                    'invoice_date_due'       => ($l['date_maturity'] ?? false) ?: ($l['date'] ?: false),
                    'amount_total_signed'    => $signed,
                    'amount_residual_signed' => $signed,
                    'amount_residual'        => $take,
                    'move_type'              => $receivable ? ($net > 0 ? 'out_invoice' : 'out_refund')
                                                            : ($net > 0 ? 'in_invoice' : 'in_refund'),
                ];
            }
        }
        usort($records, fn ($a, $b) => strcmp((string) $a['invoice_date_due'], (string) $b['invoice_date_due']));
        return $records;
    }
}
