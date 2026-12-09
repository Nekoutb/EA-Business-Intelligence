<?php

namespace App\Http\Controllers;

use App\Models\TenantSetting;
use App\Services\OdooConnectionTester;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tenant-scoped Settings page.
 *
 * Persists changes into the active tenant's `tenant_settings` row so values
 * survive restarts AND stay isolated between workspaces. Secrets are
 * encrypted at rest by the TenantSetting model.
 *
 * AI provider configuration is intentionally absent here — it lives in
 * `global_settings` and is managed by super admins only via /admin/settings/ai.
 */
class SettingsController extends Controller
{
    /**
     * Keys exposed in the tenant Settings UI.
     *
     * Notably excludes AI_PROVIDER / AI_MODEL / AI_API_KEY: those are
     * platform-global and managed in the super-admin backend.
     */
    private const FIELDS = [
        // ERP selection (Odoo uses the web API; anything else connects
        // to a database the ERP/BI provider exposes)
        'ERP_TYPE', 'ERP_NAME',
        // Odoo connection
        'ODOO_URL', 'ODOO_DB', 'ODOO_USERNAME', 'ODOO_API_KEY', 'ODOO_PROTOCOL',
        // Direct ERP database connection (non-Odoo ERPs)
        'ERP_DB_DRIVER', 'ERP_DB_HOST', 'ERP_DB_PORT', 'ERP_DB_DATABASE',
        'ERP_DB_USERNAME', 'ERP_DB_PASSWORD', 'ERP_DB_SSLMODE', 'ERP_DB_SCHEMA',
        // REST API gateway (ERP_TYPE=rest — e.g. Sage behind an API)
        'ERP_API_URL', 'ERP_API_KEY_HEADER', 'ERP_API_KEY', 'ERP_API_DATABASE',
        // Optional second data source (see App\Services\DataSource)
        'ERP2_TYPE', 'ERP2_NAME',
        'ERP2_ODOO_URL', 'ERP2_ODOO_DB', 'ERP2_ODOO_USERNAME', 'ERP2_ODOO_API_KEY', 'ERP2_ODOO_PROTOCOL',
        'ERP2_DB_DRIVER', 'ERP2_DB_HOST', 'ERP2_DB_PORT', 'ERP2_DB_DATABASE',
        'ERP2_DB_USERNAME', 'ERP2_DB_PASSWORD', 'ERP2_DB_SSLMODE', 'ERP2_DB_SCHEMA',
        'ERP2_API_URL', 'ERP2_API_KEY_HEADER', 'ERP2_API_KEY', 'ERP2_API_DATABASE',
        'REVENUE_SOURCE', 'APP_BRAND', 'UNIT_NAME', 'FILE_COUNT_SOURCE',
        // Existing budget benchmarks (kept)
        'BUDGET_MONTHLY_REVENUE', 'BUDGET_MONTHLY_OUTFITS', 'BUDGET_MONTHLY_COGS',
        'BUDGET_MONTHLY_DISCOUNTS', 'BUDGET_MONTHLY_CUSTOMERS',
        // New P&L-line-item budget benchmarks (added 2026-04-28)
        'BUDGET_MONTHLY_DIRECT_COSTS', 'BUDGET_MONTHLY_INDIRECT_COSTS',
        'BUDGET_MONTHLY_DA', 'BUDGET_MONTHLY_INCOME_TAX',
        'BUDGET_MONTHLY_COST_OF_SALES',
        // Scanning operations budget — feeds dashboard F1 (Scanned Revenue vs Budget)
        'BUDGET_MONTHLY_SCANNED_REVENUE',
        // Tax declarant info (DGI I/TVA-IR header) — added 2026-05-02
        'TAX_DGE_CRI', 'TAX_CDI_CSI_CIME',
        'TAX_REGIME', 'TAX_NIU',
        'TAX_RAISON_SOCIALE', 'TAX_SIGLE',
        'TAX_VILLE', 'TAX_COMMUNE', 'TAX_QUARTIER', 'TAX_LIEU_DIT',
        'TAX_BP', 'TAX_TEL_FIXE', 'TAX_TEL_MOBILE', 'TAX_EMAIL', 'TAX_FAX',
    ];

    /**
     * Saved-report groups to clear after these settings changed: null means
     * every saved report of the client.
     *
     * @param  list<string>  $changed
     * @return list<string>|null
     */
    public static function cacheGroupsFor(array $changed): ?array
    {
        $groups = [];
        foreach ($changed as $k) {
            if (str_starts_with($k, 'TAX_')) {
                $groups[] = 'tax_return';
                continue;
            }
            return null;
        }
        return array_values(array_unique($groups));
    }

    public function show()
    {
        $tenant = $this->requireTenant();

        $values = [];
        $rows   = $tenant->settings()->whereIn('key', self::FIELDS)->get();
        foreach (self::FIELDS as $k) {
            $row = $rows->firstWhere('key', $k);
            // Never echo secrets back into the form.
            $values[$k] = $row && !TenantSetting::shouldEncrypt($k) ? (string) $row->value : '';
            $values["__has_{$k}"] = $row !== null && $row->value !== null && $row->value !== '';
        }

        return view('settings', ['values' => $values, 'active' => null]);
    }

    public function save(Request $request)
    {
        $tenant = $this->requireTenant();

        $changed = [];
        foreach (self::FIELDS as $k) {
            if (!$request->has($k)) continue;
            $val = trim((string) $request->input($k));

            // Leave secrets untouched when the field was submitted blank.
            if (TenantSetting::shouldEncrypt($k) && $val === '') {
                continue;
            }

            $row = TenantSetting::firstOrNew(['tenant_id' => $tenant->id, 'key' => $k]);
            if ($row->exists && (string) $row->value === $val) {
                continue;   // unchanged: nothing to save, nothing to recompute
            }
            $row->value = $val;
            $row->save();
            $changed[] = $k;
        }

        // ── Top-level tenant fields (brand name, ETP) live on the
        // tenants row itself, not in tenant_settings. They drive the
        // company badge in the topbar so they need to be queryable
        // without a settings join.
        if ($request->filled('TENANT_BRAND')) {
            $tenant->brand = trim((string) $request->input('TENANT_BRAND'));
        }
        if ($request->filled('TENANT_NAME')) {
            $tenant->name = trim((string) $request->input('TENANT_NAME'));
        }

        // ── Logo upload — stored under public/uploads/tenant-logos/
        // per the migration's `// public/uploads/<file>` convention.
        // Validation: PNG/JPG/SVG/WebP, ≤ 2 MB. SVG accepted because
        // it scales cleanly into the topbar at any DPR.
        if ($request->hasFile('logo')) {
            $request->validate([
                'logo' => 'file|mimetypes:image/png,image/jpeg,image/svg+xml,image/webp|max:2048',
            ]);

            $file    = $request->file('logo');
            $ext     = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'png');
            $dir     = public_path('uploads/tenant-logos');
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $name    = $tenant->id . '-' . substr(md5(microtime(true)), 0, 8) . '.' . $ext;
            $file->move($dir, $name);

            // Best-effort delete of the previous file so we don't
            // accumulate orphans; ignore failures (path may have
            // moved between deploys).
            if ($tenant->logo_path) {
                $old = public_path(ltrim((string) $tenant->logo_path, '/'));
                if (is_file($old)) @unlink($old);
            }

            $tenant->logo_path = 'uploads/tenant-logos/' . $name;
        }

        // Allow explicit logo removal via a hidden flag.
        if ($request->boolean('remove_logo') && $tenant->logo_path) {
            $old = public_path(ltrim((string) $tenant->logo_path, '/'));
            if (is_file($old)) @unlink($old);
            $tenant->logo_path = null;
        }

        $tenant->save();

        // Clear only what the changed settings feed. Connection, data-source
        // and budget settings feed every report: clear them all. The tax
        // declarant header feeds the monthly tax return only. Brand, name
        // and logo feed no saved report. (bi.targeted_cache_clear off:
        // every save clears everything, as before.)
        ea_cache_clear(self::cacheGroupsFor($changed));

        return redirect(tenant_url('/settings'))->with('flash', [
            'type' => 'success',
            'msg'  => 'Settings saved.',
        ]);
    }

    /**
     * Test the saved Odoo credentials — round-trip authentication.
     * Returns JSON for the AJAX caller in the Settings page.
     */
    public function testOdoo(string $tenantSlug, $source = 1): JsonResponse
    {
        $this->requireTenant();
        return response()->json(OdooConnectionTester::testCurrent(\App\Services\DataSource::of(is_numeric($source) ? (int) $source : 1)));
    }

    /**
     * Test the saved direct-database ERP credentials (non-Odoo ERPs).
     */
    public function testErpDb(string $tenantSlug, $source = 1): JsonResponse
    {
        $this->requireTenant();
        return response()->json(\App\Services\ErpDbConnectionTester::testCurrent(\App\Services\DataSource::of(is_numeric($source) ? (int) $source : 1)));
    }

    /**
     * Test a REST-gateway ERP source (ERP_TYPE=rest).
     */
    public function testRestApi(string $tenantSlug, $source = 1): JsonResponse
    {
        $this->requireTenant();
        return response()->json(\App\Services\SageRestClient::testCurrent(\App\Services\DataSource::of(is_numeric($source) ? (int) $source : 1)));
    }

    /**
     * The Settings page only makes sense inside a tenant scope; if the
     * resolver didn't bind one, fail loudly rather than silently writing
     * the changes nowhere.
     */
    private function requireTenant(): \App\Models\Tenant
    {
        $ctx = app(TenantContext::class);
        if (!$ctx->has()) {
            abort(404, 'No tenant in scope for settings.');
        }
        return $ctx->tenant();
    }
}
