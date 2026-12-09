<?php

namespace Tests\Unit;

use App\Http\Controllers\SettingsController;
use Tests\TestCase;

/**
 * Step 3 of the efficiency work: actions clear only the saved reports they
 * affect (config bi.targeted_cache_clear), not every report of the client.
 */
class TargetedCacheClearTest extends TestCase
{
    private function computeCount(string $key, int &$calls): void
    {
        ea_cached($key, function () use (&$calls) { return ++$calls; });
    }

    public function test_group_clear_recomputes_only_that_group(): void
    {
        $tax = 0; $pl = 0;
        $this->computeCount('income_tax_donations', $tax);
        $this->computeCount('pl_abc', $pl);
        $this->assertSame([1, 1], [$tax, $pl]);

        // Served from cache.
        $this->computeCount('income_tax_donations', $tax);
        $this->computeCount('pl_abc', $pl);
        $this->assertSame([1, 1], [$tax, $pl]);

        ea_cache_clear(['donations']);
        $this->computeCount('income_tax_donations', $tax);
        $this->computeCount('pl_abc', $pl);
        $this->assertSame([2, 1], [$tax, $pl], 'only the donations report is recomputed');

        ea_cache_clear([]);
        $this->computeCount('income_tax_donations', $tax);
        $this->computeCount('pl_abc', $pl);
        $this->assertSame([2, 1], [$tax, $pl], 'an empty list clears nothing');

        ea_cache_clear();
        $this->computeCount('income_tax_donations', $tax);
        $this->computeCount('pl_abc', $pl);
        $this->assertSame([3, 2], [$tax, $pl], 'no list clears everything');
    }

    public function test_switch_off_restores_clear_everything(): void
    {
        config(['bi.targeted_cache_clear' => false]);
        $pl = 0;
        $this->computeCount('pl_xyz', $pl);
        ea_cache_clear([]);
        $this->computeCount('pl_xyz', $pl);
        $this->assertSame(2, $pl);
    }

    public function test_settings_groups(): void
    {
        $this->assertSame([], SettingsController::cacheGroupsFor([]));
        $this->assertSame(['tax_return'], SettingsController::cacheGroupsFor(['TAX_NIU', 'TAX_BP']));
        $this->assertNull(SettingsController::cacheGroupsFor(['TAX_NIU', 'ODOO_URL']));
        $this->assertNull(SettingsController::cacheGroupsFor(['BUDGET_MONTHLY_REVENUE']));
    }

    public function test_group_lookup_by_prefix(): void
    {
        $this->assertSame('tax_return', ea_cache_group('monthly_tax_return_v6_2026-10'));
        $this->assertSame('donations', ea_cache_group('income_tax_donations'));
        $this->assertNull(ea_cache_group('pl_123'));
    }
}
