<?php
declare(strict_types=1);

namespace App\Odoo\Warehouse;

use Illuminate\Database\Connection;

/**
 * Answers one Odoo read (search_read, search_count, read, read_group) from
 * the wh_* tables, with Odoo's semantics, or throws Untranslatable.
 *
 * Odoo semantics kept on purpose:
 *  - "!=" and "not in" also match empty values (Odoo adds OR col IS NULL);
 *  - "= False" means empty; an empty char reads back as false;
 *  - read_group returns the same keys Odoo does (__count, <field>_count,
 *    __range, __domain, many2one values as [id, display name]).
 *
 * Every column comes from Schema; values are always bound, never inlined.
 */
final class Query
{
    /** Aliases this query needs joined. @var array<string,bool> */
    private array $joins = [];
    private bool $needsExt = false;
    private bool $needsAccountExt = false;
    private bool $hasInvoiceType = false;
    private int $orDepth = 0;

    public function __construct(
        private Connection $db,
        private int $tenantId,
        private string $model,
        private array $idRange,
    ) {
        $this->m = Schema::model($model);
    }

    private array $m;

    // ── Public entry points ─────────────────────────────────────────────

    /** @return list<array<string,mixed>> */
    public function searchRead(array $domain, array $fields, array $options = []): array
    {
        $this->guardOptions($options);
        $fields = $fields === [] ? throw new Untranslatable('all fields requested') : array_values(array_unique($fields));
        [$where, $bind] = $this->domain($domain);
        $select = $this->selectFields($fields);
        $order  = $this->order($options['order'] ?? null, isset($options['limit']) || isset($options['offset']));

        $sql = 'SELECT ' . implode(', ', $select) . ' FROM ' . $this->from() . ' WHERE ' . $where;
        if ($order !== '') $sql .= ' ORDER BY ' . $order;
        if (!empty($options['limit'])) {
            $sql .= ' LIMIT ' . max(0, (int) $options['limit']);
            if (!empty($options['offset'])) $sql .= ' OFFSET ' . max(0, (int) $options['offset']);
        } elseif (!empty($options['offset'])) {
            $sql .= ' LIMIT 18446744073709551615 OFFSET ' . max(0, (int) $options['offset']);
        }
        $this->ready();
        return array_map(fn ($r) => $this->shape((array) $r, $fields), $this->db->select($sql, $bind));
    }

    public function searchCount(array $domain): int
    {
        [$where, $bind] = $this->domain($domain);
        $this->ready();
        return (int) ($this->db->selectOne('SELECT COUNT(*) AS c FROM ' . $this->from() . ' WHERE ' . $where, $bind)->c ?? 0);
    }

    /** read(ids): every id must be found, else Odoo would answer differently. */
    public function read(array $ids, array $fields): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) return [];
        // An account.move read by id is fine without a move_type filter as
        // long as every id is a stored invoice (checked below).
        $rows = $this->searchReadUnchecked([['id', 'in', $ids]], $fields);
        if (count($rows) !== count($ids)) throw new Untranslatable('read: some ids not in the warehouse');
        $byId = [];
        foreach ($rows as $r) $byId[$r['id']] = $r;
        return array_map(fn ($id) => $byId[$id], $ids);
    }

    private function searchReadUnchecked(array $domain, array $fields): array
    {
        $this->allowWithoutMoveType = true;
        return $this->searchRead($domain, $fields);
    }
    private bool $allowWithoutMoveType = false;

    /**
     * read_group with Odoo's result shape.
     *
     * @return list<array<string,mixed>>
     */
    public function readGroup(array $kw): array
    {
        $domain  = (array) ($kw['domain'] ?? []);
        $fields  = (array) ($kw['fields'] ?? []);
        $groupby = $kw['groupby'] ?? [];
        $groupby = is_string($groupby) ? [$groupby] : array_values((array) $groupby);
        $lazy    = array_key_exists('lazy', $kw) ? (bool) $kw['lazy'] : true;
        if ($lazy && count($groupby) > 1) throw new Untranslatable('lazy read_group on several fields');
        $this->guardOptions($kw);

        [$where, $bind] = $this->domain($domain);

        // Group-by columns.
        $gsel = []; $gcols = []; $gorder = []; $gspec = [];
        foreach ($groupby as $n => $spec) {
            [$fname, $interval] = array_pad(explode(':', (string) $spec, 2), 2, null);
            $f = $this->useField($fname);
            $k = "g{$n}";
            switch ($f['type']) {
                case 'm2o':
                    if ($f['name'] === null) throw new Untranslatable("group by {$fname}: no display name");
                    $this->nameJoin($f);
                    $gsel[]  = "{$f['col']} AS {$k}";
                    $gsel[]  = 'MAX(' . Schema::NAMES[$f['name']] . ") AS {$k}_n";
                    $gcols[] = $f['col'];
                    $gorder[] = "MAX(" . ($f['name'] === 'account' ? 'a.code' : Schema::NAMES[$f['name']]) . ")";
                    break;
                case 'date':
                    $interval = $interval ?? 'month';
                    $expr = match ($interval) {
                        'day'     => "DATE({$f['col']})",
                        'month'   => "DATE_FORMAT({$f['col']}, '%Y-%m-01')",
                        'quarter' => "MAKEDATE(YEAR({$f['col']}), 1) + INTERVAL (QUARTER({$f['col']}) - 1) QUARTER",
                        'year'    => "DATE_FORMAT({$f['col']}, '%Y-01-01')",
                        default   => throw new Untranslatable("date interval {$interval}"),
                    };
                    $gsel[] = "{$expr} AS {$k}";
                    $gcols[] = $expr;
                    $gorder[] = $expr;
                    break;
                case 'char': case 'bool': case 'invoice_type':
                    $gsel[] = "{$f['col']} AS {$k}";
                    $gcols[] = $f['col'];
                    $gorder[] = $f['col'];
                    break;
                default:
                    throw new Untranslatable("group by {$fname} ({$f['type']})");
            }
            $gspec[] = ['spec' => (string) $spec, 'field' => $fname, 'interval' => $interval, 'type' => $f['type'], 'k' => $k];
        }

        // Aggregates.
        $asel = []; $aggs = [];
        $grouped = array_column($gspec, 'field');
        foreach ($fields as $n => $fs) {
            $fs = (string) $fs;
            if (preg_match('/^(\w+):(\w+)\((\w+)\)$/', $fs, $mm)) {
                [$alias, $agg, $fname] = [$mm[1], strtolower($mm[2]), $mm[3]];
            } elseif (preg_match('/^(\w+):(\w+)$/', $fs, $mm)) {
                [$alias, $agg, $fname] = [$mm[1], strtolower($mm[2]), $mm[1]];
            } elseif (preg_match('/^(\w+)$/', $fs)) {
                if (in_array($fs, $grouped, true) || $fs === '__count') continue;
                if (!isset($this->m['fields'][$fs])) throw new Untranslatable("aggregate on {$fs}");
                $t = $this->m['fields'][$fs]['type'];
                if ($t !== 'float') continue;      // Odoo skips fields without an aggregator
                [$alias, $agg, $fname] = [$fs, 'sum', $fs];
            } else {
                throw new Untranslatable("aggregate spec {$fs}");
            }
            $f = $this->useField($fname);
            $expr = match ($agg) {
                'sum'   => "COALESCE(SUM({$f['col']}), 0)",
                'avg'   => "AVG({$f['col']})",
                'min'   => "MIN({$f['col']})",
                'max'   => "MAX({$f['col']})",
                'count' => "COUNT({$f['col']})",
                'count_distinct' => "COUNT(DISTINCT {$f['col']})",
                default => throw new Untranslatable("aggregate {$agg}"),
            };
            if (in_array($f['type'], ['date'], true) && !in_array($agg, ['min', 'max', 'count', 'count_distinct'], true)) {
                throw new Untranslatable("aggregate {$agg} on a date");
            }
            $asel[] = "{$expr} AS a{$n}";
            $aggs[] = ['alias' => $alias, 'k' => "a{$n}", 'type' => in_array($agg, ['count', 'count_distinct'], true) ? 'int' : $f['type']];
        }

        $order = $this->groupOrder($kw['orderby'] ?? null, $gspec, $aggs, $gorder);

        $sql = 'SELECT ' . implode(', ', array_merge($gsel, $asel, ['COUNT(*) AS __c']))
             . ' FROM ' . $this->from() . ' WHERE ' . $where;
        if ($gcols !== []) $sql .= ' GROUP BY ' . implode(', ', $gcols);
        if ($order !== '') $sql .= ' ORDER BY ' . $order;
        if (!empty($kw['limit'])) {
            $sql .= ' LIMIT ' . max(0, (int) $kw['limit']);
            if (!empty($kw['offset'])) $sql .= ' OFFSET ' . max(0, (int) $kw['offset']);
        }
        $this->ready();

        $out = [];
        foreach ($this->db->select($sql, $bind) as $r) {
            $r = (array) $r;
            $row = [];
            $gdomain = $domain;
            foreach ($gspec as $g) {
                $v = $r[$g['k']];
                switch ($g['type']) {
                    case 'm2o':
                        $row[$g['spec']] = $v === null ? false : [(int) $v, (string) ($r[$g['k'] . '_n'] ?? '')];
                        $gdomain[] = [$g['field'], '=', $v === null ? false : (int) $v];
                        break;
                    case 'date':
                        if ($v === null) {
                            $row[$g['spec']] = false;
                            $gdomain[] = [$g['field'], '=', false];
                            break;
                        }
                        $from = new \DateTimeImmutable(substr((string) $v, 0, 10));
                        $to = match ($g['interval']) {
                            'day' => $from->modify('+1 day'), 'month' => $from->modify('+1 month'),
                            'quarter' => $from->modify('+3 months'), default => $from->modify('+1 year'),
                        };
                        $row[$g['spec']] = match ($g['interval']) {
                            'day'     => $from->format('d M Y'),
                            'month'   => $from->format('F Y'),
                            'quarter' => 'Q' . (intdiv((int) $from->format('n') - 1, 3) + 1) . ' ' . $from->format('Y'),
                            default   => $from->format('Y'),
                        };
                        $range = ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];
                        $row['__range'][$g['spec']] = $range;
                        $row['__range'][$g['field']] = $range;
                        $gdomain[] = [$g['field'], '>=', $range['from']];
                        $gdomain[] = [$g['field'], '<', $range['to']];
                        break;
                    case 'bool':
                        $row[$g['spec']] = (bool) $v;
                        $gdomain[] = [$g['field'], '=', (bool) $v];
                        break;
                    default:
                        $row[$g['spec']] = ($v === null || $v === '') ? false : (string) $v;
                        $gdomain[] = [$g['field'], '=', $row[$g['spec']]];
                }
            }
            foreach ($aggs as $a) {
                $v = $r[$a['k']];
                $row[$a['alias']] = match ($a['type']) {
                    'int'   => (int) $v,
                    'float' => $v === null ? 0.0 : (float) $v,
                    'date'  => $v === null ? false : substr((string) $v, 0, 10),
                    default => $v,
                };
            }
            $row['__count'] = (int) $r['__c'];
            if ($lazy && count($gspec) === 1) $row[$gspec[0]['field'] . '_count'] = (int) $r['__c'];
            $row['__domain'] = $gdomain;
            $out[] = $row;
        }
        return $out;
    }

    // ── Domain ──────────────────────────────────────────────────────────

    /** @return array{0:string,1:array} SQL condition and bindings, tenant and source scoped. */
    private function domain(array $domain): array
    {
        $a = $this->m['alias'];
        $parts = ["{$a}.tenant_id = ?", "{$a}.odoo_id BETWEEN ? AND ?"];
        $bind  = [$this->tenantId, $this->idRange[0], $this->idRange[1]];

        $items = array_values($domain);
        $i = 0;
        while ($i < count($items)) {
            [$s, $b] = $this->term($items, $i);
            $parts[] = $s;
            array_push($bind, ...$b);
        }
        if (!empty($this->m['requires_move_type']) && !$this->hasInvoiceType && !$this->allowWithoutMoveType) {
            throw new Untranslatable('account.move without an invoice move_type filter');
        }
        // MySQL caps a prepared statement at 65,535 placeholders.
        if (count($bind) > 60000) throw new Untranslatable('too many values');
        return ['(' . implode(') AND (', $parts) . ')', $bind];
    }

    /** One (possibly prefixed) domain term starting at $i; advances $i. */
    private function term(array $items, int &$i): array
    {
        $t = $items[$i++] ?? throw new Untranslatable('truncated domain');
        if ($t === '&' || $t === '|') {
            if ($t === '|') $this->orDepth++;
            [$l, $lb] = $this->term($items, $i);
            [$r, $rb] = $this->term($items, $i);
            if ($t === '|') $this->orDepth--;
            return ["({$l}) " . ($t === '&' ? 'AND' : 'OR') . " ({$r})", array_merge($lb, $rb)];
        }
        if ($t === '!') throw new Untranslatable('negation');
        if (!is_array($t) || count($t) !== 3) throw new Untranslatable('malformed domain term');
        return $this->leaf(...array_values($t));
    }

    private function leaf(mixed $field, mixed $op, mixed $value): array
    {
        // Constant leaves Odoo uses for TRUE/FALSE.
        if (is_int($field) && $op === '=' && is_int($value)) return [$field === $value ? '1=1' : '1=0', []];
        if (!is_string($field) || !is_string($op)) throw new Untranslatable('malformed leaf');
        $op = strtolower($op);
        $f = $this->useField($field);
        $c = $f['col'];
        $t = $f['type'];

        if ($t === 'invoice_type') {
            $vals = $op === '=' ? [$value] : ($op === 'in' ? (array) $value : null);
            if ($vals === null || $vals === [] || array_diff($vals, Schema::INVOICE_TYPES) !== []) {
                throw new Untranslatable("{$field} {$op}");
            }
            return ["{$c} IN (" . $this->marks($vals) . ')', array_values($vals)];
        }
        if ($field === 'move_type' && !empty($this->m['requires_move_type'])) {
            $vals = $op === '=' ? [$value] : ($op === 'in' ? (array) $value : null);
            if ($vals !== null && $vals !== [] && array_diff($vals, Schema::INVOICE_TYPES) === []) {
                // Only a top-level filter restricts the whole result.
                if ($this->orDepth === 0) $this->hasInvoiceType = true;
            } elseif (!$this->allowWithoutMoveType) {
                throw new Untranslatable("move_type {$op}");
            }
        }

        $empty = $t === 'char' ? "({$c} IS NULL OR {$c} = '')" : "{$c} IS NULL";
        $value = $this->value($t, $value);

        switch ($op) {
            case '=':
                if ($value === false || $value === null) {
                    return [$t === 'bool' ? "({$c} = 0 OR {$c} IS NULL)" : $empty, []];
                }
                if ($t === 'bool') return [$value ? "{$c} = 1" : "({$c} = 0 OR {$c} IS NULL)", []];
                return ["{$c} = ?", [$value]];
            case '!=': case '<>':
                if ($value === false || $value === null) {
                    return [$t === 'bool' ? "{$c} = 1" : "NOT {$empty}", []];
                }
                if ($t === 'bool') return [$value ? "({$c} = 0 OR {$c} IS NULL)" : "{$c} = 1", []];
                return ["({$c} <> ? OR {$c} IS NULL)", [$value]];
            case '<': case '<=': case '>': case '>=':
                if ($value === false || $value === null || $t === 'bool' || $t === 'm2o') throw new Untranslatable("{$field} {$op}");
                return ["{$c} {$op} ?", [$value]];
            case 'in': case 'not in':
                $vals = is_array($value) ? $value : [$value];
                $hasFalse = in_array(false, $vals, true) || in_array(null, $vals, true);
                $vals = array_values(array_filter($vals, fn ($v) => $v !== false && $v !== null));
                if ($t === 'bool') throw new Untranslatable("{$field} {$op}");
                foreach ($vals as $v) if (is_array($v)) throw new Untranslatable("{$field} {$op} nested");
                if ($op === 'in') {
                    $s = $vals === [] ? '1=0' : "{$c} IN (" . $this->marks($vals) . ')';
                    if ($hasFalse) $s = "({$s} OR {$empty})";
                    return [$s, $vals];
                }
                $s = $vals === [] ? '1=1' : "({$c} NOT IN (" . $this->marks($vals) . ") OR {$c} IS NULL)";
                if ($hasFalse) $s = "({$s} AND NOT {$empty})";
                return [$s, $vals];
            case 'like': case 'ilike': case 'not like': case 'not ilike': case '=like': case '=ilike':
                if ($t !== 'char' || !is_string($value)) throw new Untranslatable("{$field} {$op}");
                $pat = str_starts_with($op, '=') ? $value : '%' . $value . '%';
                $lhs = str_contains($op, 'ilike') ? "LOWER({$c})" : $c;
                $rhs = str_contains($op, 'ilike') ? 'LOWER(?)' : '?';
                if (str_starts_with($op, 'not')) return ["({$lhs} NOT LIKE {$rhs} OR {$c} IS NULL)", [$pat]];
                return ["{$lhs} LIKE {$rhs}", [$pat]];
            default:
                throw new Untranslatable("operator {$op}");
        }
    }

    private function value(string $type, mixed $v): mixed
    {
        if ($v === false || $v === null) return $v;
        if (is_array($v)) return $v;
        return match ($type) {
            'id', 'm2o' => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v : throw new Untranslatable('name search on a many2one'),
            'date'      => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}/', $v) ? substr($v, 0, 10) : throw new Untranslatable('date value'),
            'float'     => is_numeric($v) ? (float) $v : throw new Untranslatable('numeric value'),
            'bool'      => (bool) $v,
            default     => is_scalar($v) ? (string) $v : throw new Untranslatable('value'),
        };
    }

    // ── Fields, joins, order ────────────────────────────────────────────

    private function useField(string $name): array
    {
        $f = Schema::field($this->m, $name);
        if (isset($f['join'])) $this->joins[$f['join']] = true;
        if (!empty($f['ext'])) $this->needsExt = true;
        if (!empty($f['ext_account'])) $this->needsAccountExt = true;
        return $f;
    }

    private function nameJoin(array $f): void
    {
        if ($f['name'] === 'line_move') { $this->needsExt = true; return; }
        $alias = ['account' => 'a', 'partner' => 'p', 'journal' => 'j', 'product' => 'pr', 'invoice' => 'i'][$f['name']] ?? null;
        if ($alias !== null && $alias !== $this->m['alias']) $this->joins[$alias] = true;
    }

    private function selectFields(array $fields): array
    {
        $sel = [];
        $a = $this->m['alias'];
        $sel[] = "{$a}.odoo_id AS id";
        foreach ($fields as $n => $name) {
            if ($name === 'id') continue;
            if ($name === 'display_name') throw new Untranslatable('display_name');
            $f = $this->useField((string) $name);
            if (str_contains((string) $name, '.')) throw new Untranslatable("read of {$name}");
            $sel[] = "{$f['col']} AS f{$n}";
            if ($f['type'] === 'm2o') {
                if ($f['name'] === null) throw new Untranslatable("read of {$name}: no display name");
                $this->nameJoin($f);
                $sel[] = Schema::NAMES[$f['name']] . " AS f{$n}_n";
            }
        }
        return $sel;
    }

    private function shape(array $r, array $fields): array
    {
        $out = ['id' => (int) $r['id']];
        foreach ($fields as $n => $name) {
            if ($name === 'id') continue;
            $t = $this->m['fields'][$name]['type'];
            $v = $r["f{$n}"] ?? null;
            $out[$name] = match ($t) {
                'm2o'   => $v === null ? false : [(int) $v, (string) ($r["f{$n}_n"] ?? '')],
                'id'    => (int) $v,
                'float' => (float) ($v ?? 0),
                'bool'  => (bool) $v,
                'date'  => $v === null ? false : substr((string) $v, 0, 10),
                default => ($v === null || $v === '') ? false : (string) $v,
            };
        }
        return $out;
    }

    private const DEFAULT_ORDER = [
        'account.move.line' => 'date desc, move_name desc, id',
        'account.account'   => 'code',
        'account.journal'   => 'id',
        'res.partner'       => null,   // complete_name: not stored
        'account.move'      => null,   // date: not stored (only invoice_date)
    ];

    private function order(?string $order, bool $paged): string
    {
        if ($order === null || trim($order) === '') {
            $order = self::DEFAULT_ORDER[$this->model] ?? null;
            if ($order === null) {
                // Without paging the order does not change the result set.
                if ($paged) throw new Untranslatable('default order of ' . $this->model);
                return '';
            }
        }
        $parts = [];
        foreach (explode(',', $order) as $p) {
            $p = trim($p);
            if ($p === '') continue;
            if (!preg_match('/^([\w.]+)(?:\s+(asc|desc))?(?:\s+nulls\s+(first|last))?$/i', $p, $mm)) throw new Untranslatable("order {$p}");
            $f = $this->useField($mm[1]);
            $dir = strtoupper($mm[2] ?? 'ASC');
            // Postgres puts NULLs last ascending, first descending; MySQL the
            // reverse. Match Postgres.
            $parts[] = "({$f['col']} IS NULL) " . ($dir === 'ASC' ? 'ASC' : 'DESC');
            $parts[] = "{$f['col']} {$dir}";
        }
        return implode(', ', $parts);
    }

    private function groupOrder(?string $orderby, array $gspec, array $aggs, array $gorder): string
    {
        if ($orderby === null || trim($orderby) === '') return implode(', ', $gorder);
        $parts = [];
        foreach (explode(',', $orderby) as $p) {
            $p = trim($p);
            if (!preg_match('/^([\w:]+)(?:\s+(asc|desc))?$/i', $p, $mm)) throw new Untranslatable("orderby {$p}");
            $dir = strtoupper($mm[2] ?? 'ASC');
            $hit = null;
            foreach ($aggs as $a) if ($a['alias'] === $mm[1]) $hit = $a['k'];
            foreach ($gspec as $n => $g) if ($g['spec'] === $mm[1] || $g['field'] === $mm[1]) $hit = $gorder[$n];
            if ($mm[1] === '__count') $hit = '__c';
            if ($hit === null) throw new Untranslatable("orderby {$mm[1]}");
            $parts[] = "{$hit} {$dir}";
        }
        return implode(', ', $parts);
    }

    private function from(): string
    {
        $a = $this->m['alias'];
        $sql = "{$this->m['table']} AS {$a}";
        foreach (array_keys($this->joins) as $j) {
            if ($j === $a) continue;
            $on = $this->m['joins'][$j] ?? throw new Untranslatable("join {$j} from {$this->model}");
            [$table, $col] = Schema::JOINS[$j];
            $sql .= " LEFT JOIN {$table} AS {$j} ON {$j}.tenant_id = {$a}.tenant_id AND {$j}.{$col} = {$on}";
        }
        return $sql;
    }

    private function guardOptions(array $o): void
    {
        $ctx = (array) ($o['context'] ?? []);
        foreach (array_keys($ctx) as $k) {
            if (!in_array($k, ['lang', 'tz', 'active_test'], true)) throw new Untranslatable("context {$k}");
        }
    }

    private function marks(array $vals): string
    {
        return implode(',', array_fill(0, count($vals), '?'));
    }

    // ── Readiness ───────────────────────────────────────────────────────

    /** Per process: tenant|table|what => ready. @var array<string,bool> */
    private static array $ready = [];

    public static function resetReadiness(): void
    {
        self::$ready = [];
    }

    /**
     * The tables this query reads hold this tenant's data, and the extended
     * columns it uses are filled for every row.
     */
    private function ready(): void
    {
        $checks = [[$this->m['table'], 'rows']];
        if ($this->needsExt) $checks[] = ['wh_fact_gl_line', 'ext'];
        if ($this->needsAccountExt) $checks[] = ['wh_dim_account', 'ext'];
        foreach ($checks as [$table, $what]) {
            $key = "{$this->tenantId}|{$table}|{$what}";
            $ok = self::$ready[$key] ??= (function () use ($table, $what) {
                try {
                    $q = $this->db->table($table)->where('tenant_id', $this->tenantId)
                        ->whereBetween('odoo_id', $this->idRange);
                    return $what === 'rows' ? $q->exists() : !$q->where('ext_v', 0)->exists()
                        && $this->db->table($table)->where('tenant_id', $this->tenantId)->exists();
                } catch (\Throwable $e) {
                    return false;   // column missing: migration not run yet
                }
            })();
            if (!$ok) throw new Untranslatable("{$table} not ready ({$what})");
        }
    }
}
