<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Elimelec: revenue from the invoices issued in the clearance application
 * (REVENUE_SOURCE=clearance) instead of the class-70 ledger. Counts every
 * clearance invoice and credit note issued, confirmed in accounting or not;
 * cancelled, voided and legacy documents excluded. See RevenueService.
 */
return new class extends Migration
{
    public function up(): void
    {
        $tenantId = DB::table('tenants')->where('slug', 'elimelec')->value('id');
        if (!$tenantId) return;
        DB::table('tenant_settings')->updateOrInsert(
            ['tenant_id' => $tenantId, 'key' => 'REVENUE_SOURCE'],
            ['value' => 'clearance', 'updated_at' => now(), 'created_at' => now()]
        );
    }

    public function down(): void
    {
        $tenantId = DB::table('tenants')->where('slug', 'elimelec')->value('id');
        if (!$tenantId) return;
        DB::table('tenant_settings')->where('tenant_id', $tenantId)->where('key', 'REVENUE_SOURCE')
            ->update(['value' => 'gl', 'updated_at' => now()]);
    }
};
