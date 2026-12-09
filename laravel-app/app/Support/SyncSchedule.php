<?php
declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Efficiency step 7: how often the warehouse sync runs.
 *
 *   15min   every 15 minutes (the old behaviour)
 *   hourly  once an hour (default)
 *   daily   once a day, at daily_at (Africa/Douala)
 *
 * The scheduler still starts `bms:warehouse-sync --scheduled` every 15
 * minutes; the command runs only when the chosen interval says it is due.
 * A super admin sets it on /admin/settings/sync (global_settings), which
 * wins over the config default (bi.warehouse_sync, env
 * BMS_WAREHOUSE_SYNC_INTERVAL / BMS_WAREHOUSE_SYNC_DAILY_AT).
 */
final class SyncSchedule
{
    public const INTERVALS = [
        '15min'  => 'Every 15 minutes',
        'hourly' => 'Every hour',
        'daily'  => 'Once a day',
    ];
    public const TZ = 'Africa/Douala';
    private const LAST = 'bms:warehouse-sync:last-start';

    public static function interval(): string
    {
        $v = self::global('WAREHOUSE_SYNC_INTERVAL') ?? (string) config('bi.warehouse_sync.interval', 'hourly');
        return array_key_exists($v, self::INTERVALS) ? $v : 'hourly';
    }

    public static function dailyAt(): string
    {
        $v = self::global('WAREHOUSE_SYNC_DAILY_AT') ?? (string) config('bi.warehouse_sync.daily_at', '02:00');
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : '02:00';
    }

    /** Whether a scheduled run should start now. */
    public static function isDue(?\DateTimeImmutable $now = null): bool
    {
        $now  = ($now ?? new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone(self::TZ));
        $last = self::lastStart();
        return match (self::interval()) {
            '15min'  => true,
            // 55 minutes: the 15-minute ticks drift by seconds.
            'hourly' => $last === null || $now->getTimestamp() - $last >= 55 * 60,
            'daily'  => (function () use ($now, $last) {
                [$h, $m] = array_map('intval', explode(':', self::dailyAt()));
                $slot = $now->setTime($h, $m);
                if ($now < $slot) $slot = $slot->modify('-1 day');
                return $last === null || $last < $slot->getTimestamp();
            })(),
        };
    }

    public static function markStarted(?int $at = null): void
    {
        Cache::forever(self::LAST, $at ?? time());
    }

    public static function lastStart(): ?int
    {
        $v = Cache::get(self::LAST);
        return $v ? (int) $v : null;
    }

    private static function global(string $key): ?string
    {
        try {
            $v = \App\Models\GlobalSetting::lookup($key);
            return ($v === null || $v === '') ? null : (string) $v;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
