<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use App\Tenancy\TenantSchema;

/**
 * Efficiency step 4: the columns the remaining live-Odoo reports ask for,
 * so they can be answered from the warehouse (App\Odoo\WarehouseOdooClient).
 *
 * GL lines: partner, company, label, document number, due date, residual,
 * reconciled flag and the real display_type (the move_type column is
 * overwritten with the parent document's type by reconcileLineDates()).
 * Accounts: company, reconcilable, account type, deprecated.
 *
 * ext_v = 0 marks a row written before these columns existed; the sync
 * re-reads such rows by id (WarehouseSyncService::backfillGlColumns) and the
 * warehouse client only answers for a tenant once none are left.
 *
 * Additive and nullable: nothing existing reads these columns, so this is
 * safe to run on a live table. Rolling back drops only what it added.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Platform database and every client database (see TenantSchema).
        TenantSchema::each(function ($schema) {
            if ($schema->hasTable('wh_fact_gl_line') && !$schema->hasColumn('wh_fact_gl_line', 'ext_v')) {
                $schema->table('wh_fact_gl_line', function (Blueprint $t) {
                    $t->unsignedBigInteger('partner_odoo_id')->nullable();
                    $t->unsignedBigInteger('company_odoo_id')->nullable();
                    $t->string('display_type', 32)->nullable();
                    $t->string('name', 255)->nullable();
                    $t->string('move_name', 64)->nullable();
                    $t->date('date_maturity')->nullable();
                    $t->decimal('amount_residual', 18, 2)->nullable();
                    $t->boolean('reconciled')->nullable();
                    $t->unsignedTinyInteger('ext_v')->default(0);
                    $t->index(['tenant_id', 'partner_odoo_id', 'gl_date'], 'wh_gl_partner_date');
                    $t->index(['tenant_id', 'account_odoo_id', 'reconciled'], 'wh_gl_acct_reconciled');
                    $t->index(['tenant_id', 'ext_v'], 'wh_gl_ext_v');
                });
            }
            if ($schema->hasTable('wh_dim_account') && !$schema->hasColumn('wh_dim_account', 'ext_v')) {
                $schema->table('wh_dim_account', function (Blueprint $t) {
                    $t->unsignedBigInteger('company_odoo_id')->nullable();
                    $t->boolean('reconcile')->nullable();
                    $t->string('account_type', 64)->nullable();
                    $t->boolean('deprecated')->nullable();
                    $t->unsignedTinyInteger('ext_v')->default(0);
                });
            }
        });
    }

    public function down(): void
    {
        TenantSchema::each(function ($schema) {
            if ($schema->hasColumn('wh_fact_gl_line', 'ext_v')) {
                $schema->table('wh_fact_gl_line', function (Blueprint $t) {
                    $t->dropIndex('wh_gl_partner_date');
                    $t->dropIndex('wh_gl_acct_reconciled');
                    $t->dropIndex('wh_gl_ext_v');
                    $t->dropColumn(['partner_odoo_id', 'company_odoo_id', 'display_type', 'name', 'move_name',
                        'date_maturity', 'amount_residual', 'reconciled', 'ext_v']);
                });
            }
            if ($schema->hasColumn('wh_dim_account', 'ext_v')) {
                $schema->table('wh_dim_account', function (Blueprint $t) {
                    $t->dropColumn(['company_odoo_id', 'reconcile', 'account_type', 'deprecated', 'ext_v']);
                });
            }
        });
    }
};
