<?php

namespace Tests\Feature;

use App\Odoo\Warehouse\Query;
use App\Odoo\Warehouse\Untranslatable;
use App\Services\DataSource;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Efficiency step 4: Odoo reads answered from the warehouse must have
 * Odoo's semantics and result shape, and anything else must be refused
 * (so the client sends it to live Odoo).
 */
class WarehouseQueryTest extends TestCase
{
    use DatabaseTransactions;

    private const T = 990001;

    protected function setUp(): void
    {
        parent::setUp();
        Query::resetReadiness();
        $acc = fn ($id, $code, $name, $rec) => ['tenant_id' => self::T, 'odoo_id' => $id, 'code' => $code, 'name' => $name,
            'account_class' => substr($code, 0, 1), 'reconcile' => $rec, 'account_type' => null, 'deprecated' => false,
            'company_odoo_id' => 1, 'ext_v' => 1];
        DB::table('wh_dim_account')->insert([
            $acc(10, '411000', 'Clients', true), $acc(11, '401000', 'Fournisseurs', true), $acc(12, '701000', 'Ventes', false),
        ]);
        DB::table('wh_dim_partner')->insert([
            ['tenant_id' => self::T, 'odoo_id' => 7, 'name' => 'Acme', 'is_company' => true],
        ]);
        $line = fn ($id, $acc, $d, $c, $date, $state = 'posted', $partner = 7, $res = null) => [
            'tenant_id' => self::T, 'odoo_id' => $id, 'move_odoo_id' => 100 + $id, 'account_odoo_id' => $acc,
            'gl_date' => $date, 'invoice_date' => $date, 'debit' => $d, 'credit' => $c, 'parent_state' => $state,
            'partner_odoo_id' => $partner, 'company_odoo_id' => 1, 'move_name' => 'INV/' . $id, 'name' => 'line ' . $id,
            'amount_residual' => $res ?? ($d - $c), 'reconciled' => false, 'display_type' => 'product', 'ext_v' => 1,
            'move_type' => '', 'quantity' => 0, 'price_unit' => 0, 'discount' => 0, 'price_subtotal' => 0,
        ];
        DB::table('wh_fact_gl_line')->insert([
            $line(1, 10, 1000, 0, '2026-01-15'),
            $line(2, 12, 0, 1000, '2026-01-15'),
            $line(3, 10, 500, 0, '2026-02-03'),
            $line(4, 12, 0, 500, '2026-02-03'),
            $line(5, 10, 999, 0, '2026-02-04', 'draft'),
            $line(6, 11, 0, 300, '2026-02-10', 'posted', null),
        ]);
        // An invoice of the second data source must never be seen.
        DB::table('wh_fact_gl_line')->insert([$line(DataSource::of(2)->idOffset() + 1, 10, 7777, 0, '2026-01-15')]);
    }

    private function q(string $model = 'account.move.line'): Query
    {
        return new Query(DB::connection(), self::T, $model, DataSource::primary()->idRange());
    }

    public function test_read_group_by_account_with_odoo_shape(): void
    {
        $ids = array_column($this->q('account.account')->searchRead([['code', '=like', '4%']], ['id']), 'id');
        sort($ids);
        $this->assertSame([10, 11], $ids);

        $rows = $this->q()->readGroup([
            'domain' => [['account_id', 'in', $ids], ['parent_state', '=', 'posted'], ['date', '<=', '2026-12-31']],
            'fields' => ['account_id', 'balance:sum'], 'groupby' => ['account_id'], 'lazy' => false,
        ]);
        $this->assertCount(2, $rows);
        // Ordered by account code, as Odoo does.
        $this->assertSame([11, '401000 Fournisseurs'], $rows[0]['account_id']);
        $this->assertEqualsWithDelta(-300.0, $rows[0]['balance'], 0.001);
        $this->assertSame([10, '411000 Clients'], $rows[1]['account_id']);
        $this->assertEqualsWithDelta(1500.0, $rows[1]['balance'], 0.001);   // draft and source 2 excluded
        $this->assertSame(2, $rows[1]['__count']);
    }

    public function test_read_group_by_month_has_range_and_label(): void
    {
        $rows = $this->q()->readGroup([
            'domain' => [['account_id.code', '=like', '70%'], ['parent_state', '=', 'posted']],
            'fields' => ['balance:sum'], 'groupby' => ['date:month'], 'lazy' => false,
        ]);
        $this->assertCount(2, $rows);
        $this->assertSame('January 2026', $rows[0]['date:month']);
        $this->assertSame(['from' => '2026-01-01', 'to' => '2026-02-01'], $rows[0]['__range']['date:month']);
        $this->assertSame('2026-02-01', $rows[1]['__range']['date']['from']);
        $this->assertEqualsWithDelta(-500.0, $rows[1]['balance'], 0.001);
    }

    public function test_search_read_shapes_and_null_semantics(): void
    {
        // != also matches empty values, like Odoo.
        $rows = $this->q()->searchRead([['partner_id', '!=', 7]], ['partner_id', 'move_name', 'date', 'amount_residual'],
            ['order' => 'id asc']);
        $this->assertSame([6], array_column($rows, 'id'));
        $this->assertFalse($rows[0]['partner_id']);
        $this->assertSame('INV/6', $rows[0]['move_name']);
        $this->assertSame('2026-02-10', $rows[0]['date']);

        $rows = $this->q()->searchRead([['partner_id', '=', 7], ['parent_state', '=', 'posted']], ['partner_id', 'account_id'],
            ['order' => 'id asc', 'limit' => 2]);
        $this->assertSame([1, 2], array_column($rows, 'id'));
        $this->assertSame([7, 'Acme'], $rows[0]['partner_id']);

        $this->assertSame(1, $this->q()->searchCount(['|', ['parent_state', '=', 'draft'], ['debit', '>', 5000]]));
    }

    public function test_unanswerable_reads_are_refused(): void
    {
        foreach ([
            fn () => $this->q()->searchRead([['tax_ids', 'in', [1]]], ['id']),            // field not stored
            fn () => $this->q()->searchRead(['!', ['parent_state', '=', 'posted']], ['id']), // negation
            fn () => $this->q()->searchRead([], []),                                     // every field
            fn () => $this->q()->searchRead([['partner_id', '=', 'Acme']], ['id']),        // name search
            fn () => $this->q('stock.move')->searchCount([]),                              // model not stored
            fn () => $this->q('account.move')->searchCount([['state', '=', 'posted']]),    // entries not stored
            fn () => $this->q('account.move')->searchCount(['|', ['move_type', '=', 'out_invoice'], ['state', '=', 'draft']]),
            fn () => $this->q()->readGroup(['domain' => [], 'fields' => ['balance'], 'groupby' => ['account_id', 'date:month']]), // lazy, 2 groupbys
        ] as $n => $call) {
            try {
                $call();
                $this->fail("case {$n} should have been refused");
            } catch (Untranslatable $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_not_ready_until_extended_columns_are_filled(): void
    {
        DB::table('wh_fact_gl_line')->where('tenant_id', self::T)->where('odoo_id', 3)->update(['ext_v' => 0]);
        Query::resetReadiness();
        // Old columns only: still answered.
        $this->assertSame(5, $this->q()->searchCount([['account_id', 'in', [10, 12]]]));
        $this->expectException(Untranslatable::class);
        $this->q()->searchCount([['partner_id', '=', 7]]);
    }
}
