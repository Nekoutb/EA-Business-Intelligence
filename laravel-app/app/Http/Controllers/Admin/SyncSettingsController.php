<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\GlobalSetting;
use App\Support\SyncSchedule;
use Illuminate\Http\Request;

/**
 * Efficiency step 7: how often client data is copied from Odoo into the
 * warehouse (every 15 minutes, every hour, or once a day). Super-admin only;
 * stored in global_settings, so it applies at once, without a deploy.
 */
class SyncSettingsController extends Controller
{
    public function show()
    {
        $last = SyncSchedule::lastStart();
        return view('admin.settings.sync', [
            'interval'  => SyncSchedule::interval(),
            'dailyAt'   => SyncSchedule::dailyAt(),
            'intervals' => SyncSchedule::INTERVALS,
            'lastStart' => $last ? (new \DateTimeImmutable('@' . $last))->setTimezone(new \DateTimeZone(SyncSchedule::TZ))->format('d M Y H:i') : null,
            'active'    => 'sync_settings',
        ]);
    }

    public function save(Request $request)
    {
        $v = $request->validate([
            'interval' => ['required', 'in:' . implode(',', array_keys(SyncSchedule::INTERVALS))],
            'daily_at' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ]);
        GlobalSetting::updateOrCreate(['key' => 'WAREHOUSE_SYNC_INTERVAL'], ['value' => $v['interval']]);
        if (!empty($v['daily_at'])) {
            GlobalSetting::updateOrCreate(['key' => 'WAREHOUSE_SYNC_DAILY_AT'], ['value' => $v['daily_at']]);
        }
        AuditLog::record('global.sync_settings.update', [
            'target'  => 'sync_settings',
            'payload' => ['interval' => $v['interval'], 'daily_at' => $v['daily_at'] ?? null],
        ]);
        return back()->with('flash', ['type' => 'success', 'msg' => 'Sync frequency saved: ' . SyncSchedule::INTERVALS[$v['interval']] . '.']);
    }
}
