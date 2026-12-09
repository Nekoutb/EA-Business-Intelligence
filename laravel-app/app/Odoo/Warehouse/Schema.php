<?php
declare(strict_types=1);

namespace App\Odoo\Warehouse;

/**
 * Which Odoo models and fields the warehouse holds, and where.
 *
 * Only what is listed here is ever answered locally; any other model,
 * field, operator or option sends the call to live Odoo (Untranslatable).
 *
 * Field types: id, m2o, char, date, float, bool, invoice_type (a parent
 * document's move_type, only usable positively: the warehouse stores the
 * four invoice types and nothing else).
 * 'ext' => true: one of the columns added on 9 Dec 2026 (ext_v); usable
 * only once the tenant has no row left without it.
 */
final class Schema
{
    /** move_type values wh_fact_invoice holds (WarehouseSyncService::syncInvoices). */
    public const INVOICE_TYPES = ['out_invoice', 'out_refund', 'in_invoice', 'in_refund'];

    /** Display names of the dimensions, as Odoo's display_name would read. */
    public const NAMES = [
        'account' => "CONCAT(a.code, ' ', a.name)",
        'partner' => 'p.name',
        'journal' => 'j.name',
        'product' => "CASE WHEN pr.code IS NULL OR pr.code = '' THEN pr.name ELSE CONCAT('[', pr.code, '] ', pr.name) END",
        'line_move' => 'l.move_name',
        'invoice' => 'i.name',
    ];

    /** Joins by alias: [table, ON column of the joined table, column it matches]. */
    public const JOINS = [
        'a'  => ['wh_dim_account', 'odoo_id'],
        'p'  => ['wh_dim_partner', 'odoo_id'],
        'j'  => ['wh_dim_journal', 'odoo_id'],
        'pr' => ['wh_dim_product', 'odoo_id'],
        'i'  => ['wh_fact_invoice', 'odoo_id'],
    ];

    public const MODELS = [
        'account.move.line' => [
            'table' => 'wh_fact_gl_line', 'alias' => 'l',
            // alias => base column it joins on
            'joins' => ['a' => 'l.account_odoo_id', 'p' => 'l.partner_odoo_id', 'j' => 'l.journal_odoo_id',
                        'pr' => 'l.product_odoo_id', 'i' => 'l.move_odoo_id'],
            'fields' => [
                'id'              => ['col' => 'l.odoo_id', 'type' => 'id'],
                'move_id'         => ['col' => 'l.move_odoo_id', 'type' => 'm2o', 'name' => 'line_move', 'ext' => true],
                'account_id'      => ['col' => 'l.account_odoo_id', 'type' => 'm2o', 'name' => 'account', 'join' => 'a'],
                'partner_id'      => ['col' => 'l.partner_odoo_id', 'type' => 'm2o', 'name' => 'partner', 'join' => 'p', 'ext' => true],
                'journal_id'      => ['col' => 'l.journal_odoo_id', 'type' => 'm2o', 'name' => 'journal', 'join' => 'j'],
                'product_id'      => ['col' => 'l.product_odoo_id', 'type' => 'm2o', 'name' => 'product', 'join' => 'pr'],
                'company_id'      => ['col' => 'l.company_odoo_id', 'type' => 'm2o', 'name' => null, 'ext' => true],
                'date'            => ['col' => 'l.gl_date', 'type' => 'date'],
                'parent_state'    => ['col' => 'l.parent_state', 'type' => 'char'],
                'debit'           => ['col' => 'l.debit', 'type' => 'float'],
                'credit'          => ['col' => 'l.credit', 'type' => 'float'],
                'balance'         => ['col' => '(l.debit - l.credit)', 'type' => 'float'],
                'quantity'        => ['col' => 'l.quantity', 'type' => 'float'],
                'price_unit'      => ['col' => 'l.price_unit', 'type' => 'float'],
                'discount'        => ['col' => 'l.discount', 'type' => 'float'],
                'price_subtotal'  => ['col' => 'l.price_subtotal', 'type' => 'float'],
                'amount_residual' => ['col' => 'l.amount_residual', 'type' => 'float', 'ext' => true],
                'date_maturity'   => ['col' => 'l.date_maturity', 'type' => 'date', 'ext' => true],
                'reconciled'      => ['col' => 'l.reconciled', 'type' => 'bool', 'ext' => true],
                'name'            => ['col' => 'l.name', 'type' => 'char', 'ext' => true],
                'move_name'       => ['col' => 'l.move_name', 'type' => 'char', 'ext' => true],
                'display_type'    => ['col' => 'l.display_type', 'type' => 'char', 'ext' => true],
                'account_id.code'       => ['col' => 'a.code', 'type' => 'char', 'join' => 'a'],
                'account_id.reconcile'  => ['col' => 'a.reconcile', 'type' => 'bool', 'join' => 'a', 'ext_account' => true],
                'account_id.account_type' => ['col' => 'a.account_type', 'type' => 'char', 'join' => 'a', 'ext_account' => true],
                'move_id.move_type'     => ['col' => 'i.move_type', 'type' => 'invoice_type', 'join' => 'i'],
            ],
        ],
        'account.account' => [
            'table' => 'wh_dim_account', 'alias' => 'a', 'joins' => [],
            'fields' => [
                'id'           => ['col' => 'a.odoo_id', 'type' => 'id'],
                'code'         => ['col' => 'a.code', 'type' => 'char'],
                'name'         => ['col' => 'a.name', 'type' => 'char'],
                'reconcile'    => ['col' => 'a.reconcile', 'type' => 'bool', 'ext_account' => true],
                'account_type' => ['col' => 'a.account_type', 'type' => 'char', 'ext_account' => true],
                'deprecated'   => ['col' => 'a.deprecated', 'type' => 'bool', 'ext_account' => true],
                'company_id'   => ['col' => 'a.company_odoo_id', 'type' => 'm2o', 'name' => null, 'ext_account' => true],
            ],
        ],
        'account.move' => [
            'table' => 'wh_fact_invoice', 'alias' => 'i',
            'joins' => ['p' => 'i.partner_odoo_id', 'j' => 'i.journal_odoo_id'],
            // Holds invoices only: a query must ask for invoice types.
            'requires_move_type' => true,
            'fields' => [
                'id'                     => ['col' => 'i.odoo_id', 'type' => 'id'],
                'name'                   => ['col' => 'i.name', 'type' => 'char'],
                'move_type'              => ['col' => 'i.move_type', 'type' => 'char'],
                'state'                  => ['col' => 'i.state', 'type' => 'char'],
                'payment_state'          => ['col' => 'i.payment_state', 'type' => 'char'],
                'invoice_date'           => ['col' => 'i.invoice_date', 'type' => 'date'],
                'invoice_date_due'       => ['col' => 'i.invoice_date_due', 'type' => 'date'],
                'partner_id'             => ['col' => 'i.partner_odoo_id', 'type' => 'm2o', 'name' => 'partner', 'join' => 'p'],
                'journal_id'             => ['col' => 'i.journal_odoo_id', 'type' => 'm2o', 'name' => 'journal', 'join' => 'j'],
                'amount_untaxed_signed'  => ['col' => 'i.amount_untaxed', 'type' => 'float'],
                'amount_total_signed'    => ['col' => 'i.amount_total', 'type' => 'float'],
                'amount_residual_signed' => ['col' => 'i.amount_residual', 'type' => 'float'],
            ],
        ],
        'res.partner' => [
            'table' => 'wh_dim_partner', 'alias' => 'p', 'joins' => [],
            'fields' => [
                'id'         => ['col' => 'p.odoo_id', 'type' => 'id'],
                'name'       => ['col' => 'p.name', 'type' => 'char'],
                'ref'        => ['col' => 'p.ref', 'type' => 'char'],
                'is_company' => ['col' => 'p.is_company', 'type' => 'bool'],
            ],
        ],
        'account.journal' => [
            'table' => 'wh_dim_journal', 'alias' => 'j', 'joins' => [],
            'fields' => [
                'id'   => ['col' => 'j.odoo_id', 'type' => 'id'],
                'name' => ['col' => 'j.name', 'type' => 'char'],
                'code' => ['col' => 'j.code', 'type' => 'char'],
                'type' => ['col' => 'j.journal_type', 'type' => 'char'],
            ],
        ],
    ];

    /** @return array{table:string,alias:string,joins:array,fields:array} */
    public static function model(string $model): array
    {
        if (!isset(self::MODELS[$model])) throw new Untranslatable("model {$model} not in the warehouse");
        return self::MODELS[$model];
    }

    /** @return array{col:string,type:string} */
    public static function field(array $m, string $field): array
    {
        if (!isset($m['fields'][$field])) throw new Untranslatable("field {$field} not in the warehouse");
        return $m['fields'][$field];
    }
}
