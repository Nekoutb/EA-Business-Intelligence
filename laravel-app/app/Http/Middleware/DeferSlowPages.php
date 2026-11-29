<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\DataFreshness;
use Closure;
use Illuminate\Http\Request;

/**
 * A slow report opened for a filter combination nobody computed yet (tsa's
 * Revenue for YTD September: ~4–5 min) used to be computed inside the web
 * request and die at Cloudflare's ~100 s limit with a 524.
 *
 * ea_cached() now refuses such a miss in a web request (see
 * DataFreshness::shouldDefer), lists the page for bms:refresh-stale, and this
 * middleware answers with a short "preparing" page that reloads itself until
 * the figures are ready. Whatever the controller produced meanwhile (error
 * banner, partial data) is discarded.
 */
final class DeferSlowPages
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        $d = DataFreshness::deferred();
        if ($d === null || !$request->isMethod('GET')) return $response;

        $mins = max(1, (int) ceil(($d['cost_ms'] ?? 60000) / 60000)) + 1;
        $period = $d['query']['period'] ?? 'ytd';
        $when = match ($period) {
            'month' => 'month ' . ($d['query']['month'] ?? '') . '/' . ($d['query']['year'] ?? ''),
            'mtd'   => 'month to date',
            default => 'year to date' . (isset($d['query']['month']) ? ' to end of month ' . $d['query']['month'] . '/' . ($d['query']['year'] ?? '') : ''),
        };
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta http-equiv="refresh" content="30">'
            . '<title>Preparing figures</title>'
            . '<style>body{font-family:system-ui,-apple-system,Segoe UI,sans-serif;background:#f7f5f1;color:#1e3d44;margin:0;display:flex;min-height:100vh;align-items:center;justify-content:center}'
            . '.c{background:#fff;border:1px solid #e8e4de;border-radius:12px;padding:28px 32px;max-width:460px;box-shadow:0 1px 3px rgba(0,0,0,.05)}'
            . 'h1{font-size:18px;margin:0 0 8px}p{font-size:14px;line-height:1.5;color:#4b5563;margin:6px 0}a{color:#1e3d44}</style></head><body><div class="c">'
            . '<h1>Preparing these figures</h1>'
            . '<p>The <b>' . $e(str_replace('-', ' ', $d['label'])) . '</b> report for <b>' . $e($when) . '</b> is being calculated in the background.</p>'
            . '<p>This usually takes about ' . $mins . ' minute' . ($mins > 1 ? 's' : '') . '. The page reloads by itself every 30 seconds.</p>'
            . '<p><a href="javascript:history.back()">Go back</a></p>'
            . '</div></body></html>';

        return response($html, 200)->header('Cache-Control', 'no-store');
    }
}
