<?php
declare(strict_types=1);

namespace App\Odoo;

use App\Odoo\Warehouse\Query;
use App\Odoo\Warehouse\Untranslatable;
use App\Services\DataSource;
use App\Support\WarehouseReads;

/**
 * Efficiency step 4: an Odoo client that answers reads from the local
 * warehouse (wh_* tables) and sends everything else to live Odoo.
 *
 * Report services keep calling searchRead / read_group exactly as before;
 * whether a call can be answered locally is decided per call by
 * Warehouse\Query, which refuses (Untranslatable) anything it cannot answer
 * with Odoo's exact semantics. Writes and unknown methods always go live.
 *
 * Modes (config bi.warehouse_reads.mode, see WarehouseReads):
 *   on      answer from the warehouse when possible, else live Odoo;
 *   shadow  always answer from live Odoo, but also run the warehouse query
 *           and log every difference (storage/logs/warehouse-shadow.log):
 *           the side-by-side check before a page is switched on.
 *
 * The live client is created only when a call needs it, so a site without
 * Odoo credentials (dev) still renders whatever the warehouse can answer.
 */
final class WarehouseOdooClient implements OdooClient
{
    private ?OdooClient $live = null;

    public function __construct(
        private \Closure $liveFactory,
        private int $tenantId,
        private string $mode,
        private string $page,
    ) {}

    public function live(): OdooClient
    {
        return $this->live ??= ($this->liveFactory)();
    }

    public function authenticate(): int
    {
        return $this->live()->authenticate();
    }

    public function read(string $model, array $ids, array $fields): array
    {
        return $this->serve($model, 'read', ['ids' => $ids, 'fields' => $fields],
            fn (Query $q) => $q->read($ids, $fields),
            fn () => $this->live()->read($model, $ids, $fields));
    }

    public function searchRead(string $model, array $domain, array $fields, array $options = []): array
    {
        return $this->serve($model, 'search_read', ['domain' => $domain, 'fields' => $fields, 'options' => $options],
            fn (Query $q) => $q->searchRead($domain, $fields, $options),
            fn () => $this->live()->searchRead($model, $domain, $fields, $options));
    }

    public function searchCount(string $model, array $domain): int
    {
        return $this->serve($model, 'search_count', ['domain' => $domain],
            fn (Query $q) => $q->searchCount($domain),
            fn () => $this->live()->searchCount($model, $domain));
    }

    public function callModel(string $model, string $method, array $kwargs = [])
    {
        $live = fn () => $this->live()->callModel($model, $method, $kwargs);
        return match ($method) {
            'read_group' => $this->serve($model, 'read_group', $kwargs, fn (Query $q) => $q->readGroup($kwargs), $live),
            'search_read' => $this->serve($model, 'search_read', $kwargs,
                fn (Query $q) => $q->searchRead((array) ($kwargs['domain'] ?? []), (array) ($kwargs['fields'] ?? []),
                    array_intersect_key($kwargs, array_flip(['limit', 'offset', 'order', 'context']))), $live),
            'search_count' => $this->serve($model, 'search_count', $kwargs,
                fn (Query $q) => $q->searchCount((array) ($kwargs['domain'] ?? [])), $live),
            default => $live(),
        };
    }

    /**
     * @param callable(Query):mixed $wh
     * @param callable():mixed      $live
     */
    private function serve(string $model, string $method, array $args, callable $wh, callable $live): mixed
    {
        $t0 = microtime(true);
        try {
            $q = new Query(ea_tdb(), $this->tenantId, $model, DataSource::primary()->idRange());
            $local = $wh($q);
        } catch (Untranslatable $e) {
            WarehouseReads::note($this->page, $model, $method, 'live', $e->getMessage());
            return $live();
        } catch (\Throwable $e) {
            WarehouseReads::note($this->page, $model, $method, 'error', mb_substr($e->getMessage(), 0, 200));
            return $live();
        }
        $ms = (microtime(true) - $t0) * 1000;

        if ($this->mode === 'shadow') {
            $t1 = microtime(true);
            $remote = $live();
            WarehouseReads::compare($this->page, $this->tenantId, $model, $method, $args, $local, $remote,
                $ms, (microtime(true) - $t1) * 1000);
            return $remote;
        }

        WarehouseReads::note($this->page, $model, $method, 'warehouse', null, $ms);
        return $local;
    }
}
