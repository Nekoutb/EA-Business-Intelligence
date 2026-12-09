<?php

namespace Tests\Feature;

use App\Models\GlobalSetting;
use App\Models\User;
use App\Support\SyncSchedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Efficiency step 7: warehouse sync every 15 min, hourly (default) or once a day. */
class SyncScheduleTest extends TestCase
{
    use DatabaseTransactions;

    private function at(string $douala): \DateTimeImmutable
    {
        return new \DateTimeImmutable($douala, new \DateTimeZone('Africa/Douala'));
    }

    public function test_hourly_by_default(): void
    {
        $this->assertSame('hourly', SyncSchedule::interval());
        SyncSchedule::markStarted($this->at('2026-12-09 10:07')->getTimestamp());
        $this->assertFalse(SyncSchedule::isDue($this->at('2026-12-09 10:52')));
        $this->assertTrue(SyncSchedule::isDue($this->at('2026-12-09 11:07')));
    }

    public function test_daily_runs_once_after_the_chosen_time(): void
    {
        GlobalSetting::updateOrCreate(['key' => 'WAREHOUSE_SYNC_INTERVAL'], ['value' => 'daily']);
        GlobalSetting::updateOrCreate(['key' => 'WAREHOUSE_SYNC_DAILY_AT'], ['value' => '02:00']);
        SyncSchedule::markStarted($this->at('2026-12-09 02:07')->getTimestamp());
        $this->assertFalse(SyncSchedule::isDue($this->at('2026-12-09 23:52')));
        $this->assertFalse(SyncSchedule::isDue($this->at('2026-12-10 01:52')));
        $this->assertTrue(SyncSchedule::isDue($this->at('2026-12-10 02:07')));
    }

    public function test_every_15_minutes_is_always_due(): void
    {
        GlobalSetting::updateOrCreate(['key' => 'WAREHOUSE_SYNC_INTERVAL'], ['value' => '15min']);
        SyncSchedule::markStarted();
        $this->assertTrue(SyncSchedule::isDue());
    }

    public function test_super_admin_page_saves_the_setting(): void
    {
        $admin = User::create([
            'tenant_id' => null, 'name' => 'SA', 'email' => 'sa-' . Str::random(8) . '@example.test',
            'password' => Hash::make('x'), 'role' => User::ROLE_SUPER_ADMIN, 'status' => User::STATUS_ACTIVE,
        ]);
        $this->withSession(['admin_user_id' => $admin->id])->actingAs($admin);
        $this->get('/admin/settings/sync')->assertOk()->assertSee('Every hour')->assertSee('Once a day');
        $this->post('/admin/settings/sync', ['interval' => 'daily', 'daily_at' => '03:30'])->assertRedirect();
        $this->assertSame('daily', SyncSchedule::interval());
        $this->assertSame('03:30', SyncSchedule::dailyAt());
    }
}
