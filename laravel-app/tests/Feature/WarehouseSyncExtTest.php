<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Odoo\OdooClient;
use App\Services\WarehouseSyncService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Efficiency step 4: the sync fills the extended GL columns and keeps open items current. */
class WarehouseSyncExtTest extends TestCase
{
    use DatabaseTransactions;

    public function test_gl_lines_get_extended_columns_and_open_items_are_corrected(): void
    {
        $tenant = Tenant::create(['slug' => 'wx-' . strtolower(Str::random(6)), 'name' => 'WX', 'status' => Tenant::STATUS_ACTIVE]);
        app(TenantContext::class)->set($tenant);

        $odoo = new class implements OdooClient {
            public array $lines = [];
            public function authenticate(): int { return 1; }
            public function read(string $model, array $ids, array $fields): array { return []; }
            public function searchCount(string $model, array $domain): int { return 0; }
            public function callModel(string $model, string $method, array $kwargs = [])
            {
                if ($method === 'fields_get') {
                    return array_fill_keys(['partner_id', 'company_id', 'name', 'move_name', 'date_maturity',
                        'amount_residual', 'reconciled', 'reconcile', 'account_type', 'deprecated'], ['type' => 'x']);
                }
                return [];
            }
            public function searchRead(string $model, array $domain, array $fields, array $options = []): array
            {
                if ($model !== 'account.move.line') return [];
                $lastId = 0; $open = false; $ids = null;
                foreach ($domain as $t) {
                    if ($t[0] === 'id' && $t[1] === '>') $lastId = $t[2];
                    if ($t[0] === 'reconciled') $open = true;
                    if ($t[0] === 'id' && $t[1] === 'in') $ids = $t[2];
                }
                $out = [];
                foreach ($this->lines as $l) {
                    if ($l['id'] <= $lastId) continue;
                    if ($open && $l['reconciled']) continue;
                    if ($ids !== null && !in_array($l['id'], $ids, true)) continue;
                    $out[] = $l;
                }
                return $out;
            }
        };
        $line = fn ($id, $res, $rec) => ['id' => $id, 'move_id' => [50, 'INV/50'], 'account_id' => [10, '411 Clients'],
            'product_id' => false, 'journal_id' => [3, 'Sales'], 'quantity' => 1, 'price_unit' => 100, 'discount' => 0,
            'price_subtotal' => 100, 'debit' => 100, 'credit' => 0, 'parent_state' => 'posted', 'date' => '2026-03-01',
            'write_date' => '2026-03-01 10:00:00', 'display_type' => 'payment_term', 'partner_id' => [7, 'Acme'],
            'company_id' => [1, 'Co'], 'name' => 'Due', 'move_name' => 'INV/50', 'date_maturity' => '2026-03-31',
            'amount_residual' => $res, 'reconciled' => $rec];
        $odoo->lines = [$line(1, 100.0, false), $line(2, 40.0, false)];

        $svc = new WarehouseSyncService($odoo, $tenant);
        $svc->syncAll(false, null, 'account.move.line');
        $row = DB::table('wh_fact_gl_line')->where('tenant_id', $tenant->id)->where('odoo_id', 2)->first();
        $this->assertSame(1, (int) $row->ext_v);
        $this->assertSame(7, (int) $row->partner_odoo_id);
        $this->assertSame('2026-03-31', $row->date_maturity);
        $this->assertSame('payment_term', $row->display_type);
        $this->assertEqualsWithDelta(40.0, (float) $row->amount_residual, 0.001);

        // The account must be known as reconcilable for the "no longer open" pass.
        DB::table('wh_dim_account')->insert(['tenant_id' => $tenant->id, 'odoo_id' => 10, 'code' => '411', 'name' => 'Clients',
            'account_class' => '4', 'reconcile' => true, 'ext_v' => 1]);

        // A payment is matched in Odoo without touching the lines' write_date.
        $odoo->lines = [$line(1, 0.0, true), $line(2, 15.0, false)];
        $r = $svc->refreshOpenItems();
        $this->assertTrue($r['complete']);
        $this->assertSame(1, $r['open']);
        $this->assertSame(2, $r['updated']);
        $rows = DB::table('wh_fact_gl_line')->where('tenant_id', $tenant->id)->orderBy('odoo_id')->get();
        $this->assertEqualsWithDelta(0.0, (float) $rows[0]->amount_residual, 0.001);
        $this->assertSame(1, (int) $rows[0]->reconciled);
        $this->assertEqualsWithDelta(15.0, (float) $rows[1]->amount_residual, 0.001);
        $this->assertTrue($svc->dataChanged());

        // Nothing changed: nothing written.
        $this->assertSame(0, $svc->refreshOpenItems()['updated']);
    }
}
