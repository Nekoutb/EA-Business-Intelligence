<?php
declare(strict_types=1);

namespace App\Services;

use App\Odoo\OdooClient;

/**
 * Fetches monthly scanned volumes per product for the Product Revenue TSD
 * sub-page.
 *
 * Delegates the heavy lifting to {@see OperationsService::scanRevenueBreakdown},
 * which already implements the canonical Odoo queries (scanned containers
 * + scanned vehicles + scanned bois truckloads, all anchored on
 * scanned_date with the right tariff grid) and is the source of truth
 * driving the production /operations page. Calling that proven code path
 * twelve times (once per month) is bulletproof and matches the volumes
 * the operations team already sees, so the two pages stay in lockstep.
 *
 * History note: an earlier implementation issued a single
 * Odoo `read_group(date:month)` call per product. That was fast but
 * fragile — when the response shape didn't match the parser, every row
 * was silently dropped and the chart rendered with zero actuals. The
 * delegated approach below trades ~10× more network round-trips for
 * complete robustness, and the cache layer absorbs the cost after the
 * first hit per tenant per year.
 *
 * Products flagged `actuals_source = 'pending'` in config/budget_products.php
 * are still emitted but with an all-null vector — the view renders the
 * budget line alone in that case.
 */
class ProductVolumeService
{
    private OperationsService $ops;
    private OdooClient $odoo;
    /** 'scanned' (aw_cargo scan dates) or 'invoiced' (warehouse invoice lines). */
    private string $source = 'scanned';

    public function __construct(OdooClient $odoo)
    {
        $this->odoo = $odoo;
        $this->ops  = new OperationsService($odoo);
    }

    /** Where the last monthlyVolumes() call read its volumes from. */
    public function source(): string
    {
        return $this->source;
    }

    /**
     * True when this Odoo records scans with a scan date (aw_cargo.equipment
     * .scanned_date, as on transatlanticd). tsa's ERP_TSA_SIP_PRODUCTION has
     * the model without that field, so every scan query is refused there.
     */
    private function hasScanDates(): bool
    {
        try {
            $f = (array) $this->odoo->callModel('aw_cargo.equipment', 'fields_get', ['attributes' => ['type']]);
            return array_key_exists('scanned_date', $f);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Monthly volumes from invoiced quantities on container products, for
     * instances without scan dates (same source as Operations_TSA). The
     * product category carries size and direction, e.g. "20''/import",
     * "40''/Export". Products that cannot be read from the invoices stay
     * null (shown as no actuals) rather than a false zero.
     */
    private function invoicedVolumes(int $year, array $registry): array
    {
        $tenantId = (int) (optional(tenant())->id ?? 0);
        if ($tenantId <= 0) throw new \RuntimeException('No workspace in scope for invoiced volumes.');

        $result = [];
        foreach ($registry as $product) $result[(string) $product['key']] = array_fill(1, 12, null);
        $tracked = ['container_import_40', 'container_import_20', 'container_export_40', 'container_export_20'];
        foreach ($tracked as $k) if (isset($result[$k])) $result[$k] = array_fill(1, 12, 0);

        $rows = ea_tdb()->table('wh_fact_gl_line as l')
            ->join('wh_dim_product as p', function ($j) {
                $j->on('p.tenant_id', '=', 'l.tenant_id')->on('p.odoo_id', '=', 'l.product_odoo_id');
            })
            ->where('l.tenant_id', $tenantId)
            ->whereNotNull('l.product_odoo_id')
            ->whereBetween('l.invoice_date', [$year . '-01-01', $year . '-12-31'])
            ->selectRaw("MONTH(l.invoice_date) m, LOWER(COALESCE(p.category_name, '')) cat, LOWER(COALESCE(p.name, '')) pname, SUM(l.quantity) qty")
            ->groupBy('m', 'cat', 'pname')->get();

        foreach ($rows as $r) {
            $txt = $r->cat . ' ' . $r->pname;
            $dir = str_contains($txt, 'import') ? 'import' : (str_contains($txt, 'export') ? 'export' : null);
            $size = preg_match('/\b(40|45)\b|40\'|45\'/', $txt) ? '40' : (preg_match('/\b20\b|20\'/', $txt) ? '20' : null);
            if ($dir === null || $size === null) continue;   // transbo, services, other products
            $key = "container_{$dir}_{$size}";
            if (!isset($result[$key])) continue;
            $m = (int) $r->m;
            $result[$key][$m] = (int) ($result[$key][$m] ?? 0) + (int) round((float) $r->qty);
        }
        return $result;
    }

    /**
     * Monthly scan volumes for every product in the registry.
     *
     * @return array<string, array<int, ?int>>  ['product_key' => [1 => 142, 2 => 138, ...]]
     *                                          null entries for pending products
     */
    public function monthlyVolumes(int $year): array
    {
        $registry = (array) config('budget_products.products', []);

        if (!$this->hasScanDates()) {
            $this->source = 'invoiced';
            return $this->invoicedVolumes($year, $registry);
        }
        $this->source = 'scanned';

        // Initial state: pending products get nulls (no Odoo source),
        // tracked products get zeros that we'll add into as we walk
        // through the months.
        $result = [];
        foreach ($registry as $product) {
            $key = (string) $product['key'];
            $pending = (($product['actuals_source'] ?? 'pending') !== 'odoo');
            $result[$key] = array_fill(1, 12, $pending ? null : 0);
        }

        // Index: product_key → ops_key (only for products that read from
        // OperationsService::scanRevenueBreakdown). Anything without an
        // ops_key stays at the initial state (nulls or zeros).
        $opsMap = [];
        foreach ($registry as $product) {
            $opsKey = $product['ops_key'] ?? null;
            if ($opsKey) {
                $opsMap[(string) $opsKey] = (string) $product['key'];
            }
            // Extra ops categories folding into the same product. Exists for
            // vehicles_unclassified -> cars: scanned vehicles with no
            // cylinders value are real cars (analyzer PR #37/39 sampled
            // TOYOTA Corolla / RAV / Yaris) and the Billing "Expected" figure
            // already prices them at the Voiture rate - leaving them out of
            // the page's Cars volume made scanned revenue run below Billing
            // by exactly their value (33.15M in Aug 2026, gate scancheck).
            foreach ((array) ($product['ops_keys_extra'] ?? []) as $extra) {
                $opsMap[(string) $extra] = (string) $product['key'];
            }
        }

        // 12 monthly scanRevenueBreakdown calls. Each call returns the
        // full category breakdown for that month; we copy each category's
        // count into the matching product's monthly slot.
        $failed = 0; $lastErr = '';
        for ($m = 1; $m <= 12; $m++) {
            $from = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $m));
            $to   = $from->modify('last day of this month')->setTime(23, 59, 59);

            try {
                $breakdown = $this->ops->scanRevenueBreakdown($from, $to);
            } catch (\Throwable $e) {
                // Per-month failure: leave that month's actuals at 0; keep going.
                $failed++; $lastErr = $e->getMessage();
                continue;
            }
            if (!empty($breakdown['error'])) {
                $failed++; $lastErr = (string) $breakdown['error'];
                continue;
            }

            foreach ((array) ($breakdown['categories'] ?? []) as $opsKey => $row) {
                if (!isset($opsMap[(string) $opsKey])) continue;
                $productKey = $opsMap[(string) $opsKey];
                // += because several ops categories can feed one product
                // (voiture + vehicles_unclassified both land in cars).
                $result[$productKey][$m] = (int) ($result[$productKey][$m] ?? 0) + (int) ($row['count'] ?? 0);
            }
        }

        // Every month failed: that is an outage, not a year of zero scans.
        // Throw so the caller shows an error and nothing is cached - a cached
        // all-zero result was served for days on tsa (16/12/2026).
        if ($failed === 12) {
            throw new \RuntimeException('Scan volumes unavailable: ' . $lastErr);
        }

        return $result;
    }
}
