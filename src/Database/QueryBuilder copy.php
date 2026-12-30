<?php

declare(strict_types=1);

namespace Jtech\Database;

use PDO;
use BadMethodCallException;
use InvalidArgumentException;

class QueryBuilder
{
    private Connection $connection;
    private string $table;
    private ?string $modelClass = null;

    /** @var string[] */
    private array $columns = ['*'];
    private array $joins = [];
    private array $wheres = [];
    private array $bindings = [];
    private array $orders = [];
    private ?int $limit = null;
    private ?int $offset = null;

    // Soft Delete
    private bool $withTrashed = false;
    private bool $onlyTrashed = false;

    // Eager Loading
    /** @var string[] */
    private array $eagerLoad = [];

    /** @var array<string, callable|null> Menyimpan closure constraint untuk masing-masing relasi */
    private array $eagerConstraints = [];

    public function __construct(Connection $connection, string $table, ?string $modelClass = null)
    {
        $this->connection = $connection;
        $this->table = $table;
        $this->modelClass = $modelClass;
    }

    public static function table(string $table, ?string $connectionName = null): self
    {
        return new self(Connection::get($connectionName), $table);
    }

    public function select(string|array $columns = ['*']): self
    {
        $this->columns = is_array($columns) ? $columns : func_get_args();
        return $this;
    }

    public function query(): self
    {
        return $this;
    }

    public function with(string|array $relations): self
    {
        $list = is_array($relations) ? $relations : [$relations];

        foreach ($list as $key => $value) {
            if (is_string($key) && is_callable($value)) {
                $this->eagerLoad[] = $key;
                $this->eagerConstraints[$key] = $value;
            } elseif (is_string($value)) {
                $this->eagerLoad[] = $value;
            }
        }

        $this->eagerLoad = array_values(array_unique($this->eagerLoad));
        return $this;
    }

    public function where(string $column, mixed $operator, mixed $value = null, string $boolean = 'AND'): self
    {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }

        $this->wheres[] = [
            'type'     => 'basic',
            'column'   => $column,
            'operator' => strtoupper((string) $operator),
            'value'    => $value,
            'boolean'  => $boolean,
        ];
        $this->bindings[] = $value;

        return $this;
    }

    public function orWhere(string $column, mixed $operator = null, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }

        return $this->where($column, $operator, $value, 'OR');
    }

    public function whereNull(string $column, string $boolean = 'AND'): self
    {
        return $this->whereRaw("{$column} IS NULL", [], $boolean);
    }

    public function whereNotNull(string $column, string $boolean = 'AND'): self
    {
        return $this->whereRaw("{$column} IS NOT NULL", [], $boolean);
    }

    public function whereIn(string $column, array $values, string $boolean = 'AND'): self
    {
        if (empty($values)) {
            return $this->whereRaw('1 = 0', [], $boolean);
        }

        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        return $this->whereRaw("{$column} IN ({$placeholders})", array_values($values), $boolean);
    }

    public function whereRaw(string $sql, array $bindings = [], string $boolean = 'AND'): self
    {
        $this->wheres[] = [
            'type'    => 'raw',
            'sql'     => $sql,
            'boolean' => $boolean,
        ];
        $this->bindings = array_merge($this->bindings, $bindings);

        return $this;
    }

    public function withTrashed(): self
    {
        $this->withTrashed = true;
        $this->onlyTrashed = false;
        return $this;
    }

    public function onlyTrashed(): self
    {
        $this->onlyTrashed = true;
        $this->withTrashed = false;
        return $this;
    }

    public function join(string $table, string $first, string $operator, string $second, string $type = 'INNER'): self
    {
        $this->joins[] = strtoupper($type) . " JOIN {$table} ON {$first} {$operator} {$second}";
        return $this;
    }

    public function leftJoin(string $table, string $first, string $operator, string $second): self
    {
        return $this->join($table, $first, $operator, $second, 'LEFT');
    }

    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $dir = strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC';
        $this->orders[] = "{$column} {$dir}";
        return $this;
    }

    public function limit(int $limit): self
    {
        $this->limit = $limit;
        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offset = $offset;
        return $this;
    }

    public function getBindings(): array
    {
        return $this->bindings;
    }

    public function toSql(): string
    {
        $cols = implode(', ', $this->columns);
        $sql = "SELECT {$cols} FROM {$this->table}";

        if (!empty($this->joins)) {
            $sql .= ' ' . implode(' ', $this->joins);
        }

        $sql .= $this->compileWheres();

        if (!empty($this->orders)) {
            $sql .= ' ORDER BY ' . implode(', ', $this->orders);
        }

        if ($this->limit !== null) {
            $sql .= " LIMIT {$this->limit}";
        }

        if ($this->offset !== null) {
            $sql .= " OFFSET {$this->offset}";
        }

        return $sql;
    }

    public function get(): array
    {
        $rows = $this->executeSelect();

        if (!empty($this->modelClass)) {
            $models = array_map(
                fn(array $row) => $this->hydrateModel($row),
                $rows
            );

            if (!empty($this->eagerLoad) && !empty($models)) {
                $this->loadRelations($models);
            }

            return $models;
        }

        return $rows;
    }

    /**
     * Jalankan eager loading secara batch & rekursif (mendukung dot notation & constraint closure).
     *
     * @param Model[]                   $models
     * @param array<string, array>|null $relationTree
     * @param string                    $parentPath
     */
    protected function loadRelations(array $models, ?array $relationTree = null, string $parentPath = ''): void
    {
        if (empty($models)) {
            return;
        }

        $tree = $relationTree ?? $this->parseEagerLoads($this->eagerLoad);

        foreach ($tree as $relationName => $nestedRelations) {
            $first = $models[0];

            if (!method_exists($first, $relationName)) {
                continue;
            }

            $meta = $first->{$relationName}();

            if (!is_array($meta) || !isset($meta['type'], $meta['related'], $meta['localKey'])) {
                continue;
            }

            $type         = $meta['type'];
            $relatedClass = $meta['related'];
            $localKey     = $meta['localKey'];
            $fullPath     = $parentPath !== '' ? "{$parentPath}.{$relationName}" : $relationName;

            /** @var Model[] $loadedModels */
            $loadedModels = [];

            if ($type === 'belongsTo') {
                $foreignKey = $meta['foreignKey'];
                $keys = array_values(array_unique(array_filter(
                    array_map(fn($m) => $m->{$foreignKey} ?? null, $models),
                    fn($v) => $v !== null
                )));

                if (empty($keys)) {
                    continue;
                }

                $relatedQuery = $relatedClass::query()->whereIn($localKey, $keys);

                if (isset($this->eagerConstraints[$fullPath]) && is_callable($this->eagerConstraints[$fullPath])) {
                    ($this->eagerConstraints[$fullPath])($relatedQuery);
                }

                $relatedModels = $relatedQuery->get();
                $dictionary = [];

                foreach ($relatedModels as $rel) {
                    $dictionary[$rel->{$localKey}] = $rel;
                    $loadedModels[] = $rel;
                }

                foreach ($models as $model) {
                    $fkVal = $model->{$foreignKey} ?? null;
                    $model->setRelation($relationName, $dictionary[$fkVal] ?? null);
                }
            } elseif ($type === 'hasMany' || $type === 'hasOne') {
                $foreignKey = $meta['foreignKey'];
                $keys = array_values(array_unique(array_filter(
                    array_map(fn($m) => $m->{$localKey} ?? null, $models),
                    fn($v) => $v !== null
                )));

                if (empty($keys)) {
                    continue;
                }

                $relatedQuery = $relatedClass::query()->whereIn($foreignKey, $keys);

                if (isset($this->eagerConstraints[$fullPath]) && is_callable($this->eagerConstraints[$fullPath])) {
                    ($this->eagerConstraints[$fullPath])($relatedQuery);
                }

                $relatedModels = $relatedQuery->get();
                $grouped = [];

                foreach ($relatedModels as $rel) {
                    $grouped[$rel->{$foreignKey}][] = $rel;
                    $loadedModels[] = $rel;
                }

                foreach ($models as $model) {
                    $pkVal = $model->{$localKey} ?? null;
                    $items = $grouped[$pkVal] ?? [];
                    $model->setRelation(
                        $relationName,
                        $type === 'hasOne' ? ($items[0] ?? null) : $items
                    );
                }
            } elseif ($type === 'belongsToMany') {
                $keys = array_values(array_unique(array_filter(
                    array_map(fn($m) => $m->{$localKey} ?? null, $models),
                    fn($v) => $v !== null
                )));

                if (empty($keys)) {
                    continue;
                }

                $relatedModel    = new $relatedClass();
                $relatedTable    = $relatedModel->getTable();
                $pivotTable      = $meta['pivotTable'];
                $foreignPivotKey = $meta['foreignPivotKey'];
                $relatedPivotKey = $meta['relatedPivotKey'];
                $relatedKey      = $meta['relatedKey'];

                $relatedQuery = $relatedClass::query()
                    ->select(["{$relatedTable}.*", "{$pivotTable}.{$foreignPivotKey} AS pivot_parent_id"])
                    ->join($pivotTable, "{$pivotTable}.{$relatedPivotKey}", '=', "{$relatedTable}.{$relatedKey}")
                    ->whereIn("{$pivotTable}.{$foreignPivotKey}", $keys);

                if (isset($this->eagerConstraints[$fullPath]) && is_callable($this->eagerConstraints[$fullPath])) {
                    ($this->eagerConstraints[$fullPath])($relatedQuery);
                }

                $relatedModels = $relatedQuery->get();
                $grouped = [];

                foreach ($relatedModels as $rel) {
                    $parentId = $rel->pivot_parent_id ?? null;
                    if ($parentId !== null) {
                        $grouped[$parentId][] = $rel;
                        $loadedModels[] = $rel;
                    }
                }

                foreach ($models as $model) {
                    $pkVal = $model->{$localKey} ?? null;
                    $model->setRelation($relationName, $grouped[$pkVal] ?? []);
                }
            } elseif ($type === 'hasOneThrough' || $type === 'hasManyThrough') {
                $keys = array_values(array_unique(array_filter(
                    array_map(fn($m) => $m->{$localKey} ?? null, $models),
                    fn($v) => $v !== null
                )));

                if (empty($keys)) {
                    continue;
                }

                $relatedModel   = new $relatedClass();
                $throughModel   = new $meta['through']();
                $relatedTable   = $relatedModel->getTable();
                $throughTable   = $throughModel->getTable();
                $firstKey       = $meta['firstKey'];
                $secondKey      = $meta['secondKey'];
                $secondLocalKey = $meta['secondLocalKey'];

                $relatedQuery = $relatedClass::query()
                    ->select(["{$relatedTable}.*", "{$throughTable}.{$firstKey} AS through_parent_id"])
                    ->join($throughTable, "{$throughTable}.{$secondLocalKey}", '=', "{$relatedTable}.{$secondKey}")
                    ->whereIn("{$throughTable}.{$firstKey}", $keys);

                if (isset($this->eagerConstraints[$fullPath]) && is_callable($this->eagerConstraints[$fullPath])) {
                    ($this->eagerConstraints[$fullPath])($relatedQuery);
                }

                $relatedModels = $relatedQuery->get();
                $grouped = [];

                foreach ($relatedModels as $rel) {
                    $parentId = $rel->through_parent_id ?? null;
                    if ($parentId !== null) {
                        $grouped[$parentId][] = $rel;
                        $loadedModels[] = $rel;
                    }
                }

                foreach ($models as $model) {
                    $pkVal = $model->{$localKey} ?? null;
                    $items = $grouped[$pkVal] ?? [];
                    $model->setRelation(
                        $relationName,
                        $type === 'hasOneThrough' ? ($items[0] ?? null) : $items
                    );
                }
            }

            // Rekursi ke sub-relasi sambil membawa $fullPath agar constraint nested juga ikut jalan
            if (!empty($nestedRelations) && !empty($loadedModels)) {
                $this->loadRelations($loadedModels, $nestedRelations, $fullPath);
            }
        }
    }

    public function first(): mixed
    {
        $this->limit(1);
        $results = $this->get();
        return $results[0] ?? null;
    }

    public function find(int|string $id, string $primaryKey = 'id'): mixed
    {
        return $this->where($primaryKey, $id)->first();
    }

    public function count(): int
    {
        $clone = clone $this;
        $clone->columns = ['COUNT(*) as total'];
        $clone->orders = [];
        $clone->limit = null;
        $clone->offset = null;
        $clone->modelClass = null;
        $clone->eagerLoad = [];

        $row = $clone->connection->query($clone->toSql(), $clone->bindings)->fetch(PDO::FETCH_ASSOC);
        return (int) ($row['total'] ?? 0);
    }

    public function paginate(int|string $perPage = 15, int|string $page = 1): array
    {
        $perPage = max(1, (int) $perPage);
        $page    = max(1, (int) $page);
        $offset  = ($page - 1) * $perPage;

        $total = $this->count();
        $this->limit($perPage)->offset($offset);

        $data = $this->get();

        return [
            'data'         => $data,
            'current_page' => $page,
            'per_page'     => $perPage,
            'total'        => $total,
            'last_page'    => max(1, (int) ceil($total / $perPage)),
        ];
    }

    public function insert(array $data): string|false
    {
        if (empty($data)) {
            throw new InvalidArgumentException('Data insert tidak boleh kosong.');
        }

        $columns = array_keys($data);
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $colList = implode(', ', $columns);

        $sql = "INSERT INTO {$this->table} ({$colList}) VALUES ({$placeholders})";
        $this->connection->query($sql, array_values($data));

        return $this->connection->getPdo()->lastInsertId();
    }

    public function update(array $data): int
    {
        if (empty($data)) {
            throw new InvalidArgumentException('Data update tidak boleh kosong.');
        }

        $sets = [];
        $updateBindings = [];

        foreach ($data as $col => $val) {
            $sets[] = "{$col} = ?";
            $updateBindings[] = $val;
        }

        $sql = "UPDATE {$this->table} SET " . implode(', ', $sets) . $this->compileWheres();
        $stmt = $this->connection->query($sql, array_merge($updateBindings, $this->bindings));

        return $stmt->rowCount();
    }

    public function delete(): int
    {
        $sql = "DELETE FROM {$this->table}" . $this->compileWheres();
        $stmt = $this->connection->query($sql, $this->bindings);

        return $stmt->rowCount();
    }

    /**
     * Meneruskan panggilan Query Scope ke Model (misal: ->active() -> scopeActive($query))
     */
    public function __call(string $method, array $arguments): mixed
    {
        if ($this->modelClass !== null) {
            $scopeMethod = 'scope' . ucfirst($method);
            $model = new $this->modelClass();
            if (method_exists($model, $scopeMethod)) {
                $result = $model->{$scopeMethod}($this, ...$arguments);
                return $result ?? $this;
            }
        }

        throw new BadMethodCallException("Method '{$method}' tidak ditemukan di QueryBuilder.");
    }

    private function compileWheres(): string
    {
        $clauses = [];

        if ($this->modelClass !== null && !$this->withTrashed) {
            /** @var Model $modelInstance */
            $modelInstance = new $this->modelClass();
            if ($modelInstance->usesSoftDeletes()) {
                $col = $modelInstance->getDeletedAtColumn();
                $clauses[] = $this->onlyTrashed ? "{$col} IS NOT NULL" : "{$col} IS NULL";
            }
        }

        foreach ($this->wheres as $where) {
            $prefix = empty($clauses) ? '' : $where['boolean'] . ' ';
            if ($where['type'] === 'basic') {
                $clauses[] = "{$prefix}{$where['column']} {$where['operator']} ?";
            } else {
                $clauses[] = "{$prefix}{$where['sql']}";
            }
        }

        return empty($clauses) ? '' : ' WHERE ' . implode(' ', $clauses);
    }

    private function hydrateModel(array $row): Model
    {
        /** @var Model $model */
        $model = new $this->modelClass();
        return $model->hydrate($row);
    }

    /**
     * Memecah array relasi dot-notation menjadi struktur tree.
     *
     * @param string[] $relations
     * @return array<string, array>
     */
    protected function parseEagerLoads(array $relations): array
    {
        $tree = [];

        foreach ($relations as $relation) {
            $segments = explode('.', $relation);
            $current = &$tree;

            foreach ($segments as $segment) {
                $segment = trim($segment);
                if ($segment === '') {
                    continue;
                }
                if (!isset($current[$segment])) {
                    $current[$segment] = [];
                }
                $current = &$current[$segment];
            }
        }

        return $tree;
    }

    protected function executeSelect(): array
    {
        $stmt = $this->connection->query($this->toSql(), $this->getBindings());

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Filter parent model berdasarkan kondisi pada tabel relasi menggunakan EXISTS.
     * Contoh: ApiProvider::query()->whereHas('apiKeyProvider', fn($q) => $q->where('is_active', 1))->get();
     */
    public function whereHas(string $relation, ?callable $callback = null, string $boolean = 'AND'): self
    {
        if ($this->modelClass === null) {
            throw new BadMethodCallException('whereHas() hanya bisa digunakan melalui Model.');
        }

        $parentModel = new $this->modelClass();
        if (!method_exists($parentModel, $relation)) {
            throw new InvalidArgumentException("Relasi '{$relation}' tidak ditemukan di {$this->modelClass}.");
        }

        $meta = $parentModel->{$relation}();
        if (!is_array($meta) || !isset($meta['type'], $meta['related'], $meta['foreignKey'], $meta['localKey'])) {
            throw new InvalidArgumentException("Definisi relasi '{$relation}' tidak valid.");
        }

        $relatedClass = $meta['related'];
        $relatedModel = new $relatedClass();
        $relatedTable = $relatedModel->getTable();
        $foreignKey   = $meta['foreignKey'];
        $localKey     = $meta['localKey'];
        $type         = $meta['type'];

        /** @var QueryBuilder $subQuery */
        $subQuery = $relatedClass::query();

        if ($type === 'belongsTo') {
            $subQuery->whereRaw("{$relatedTable}.{$localKey} = {$this->table}.{$foreignKey}");
        } else {
            $subQuery->whereRaw("{$relatedTable}.{$foreignKey} = {$this->table}.{$localKey}");
        }

        if ($callback !== null) {
            $callback($subQuery);
        }

        $subSql = "EXISTS (SELECT 1 FROM {$relatedTable}" . $subQuery->compileWheres() . ")";

        return $this->whereRaw($subSql, $subQuery->getBindings(), $boolean);
    }

    public function orWhereHas(string $relation, ?callable $callback = null): self
    {
        return $this->whereHas($relation, $callback, 'OR');
    }

    /**
     * Kebalikan dari whereHas: hanya ambil parent yang TIDAK punya relasi (sesuai kondisi).
     */
    public function whereDoesntHave(string $relation, ?callable $callback = null, string $boolean = 'AND'): self
    {
        if ($this->modelClass === null) {
            throw new BadMethodCallException('whereDoesntHave() hanya bisa digunakan melalui Model.');
        }

        $parentModel = new $this->modelClass();
        if (!method_exists($parentModel, $relation)) {
            throw new InvalidArgumentException("Relasi '{$relation}' tidak ditemukan di {$this->modelClass}.");
        }

        $meta = $parentModel->{$relation}();
        $relatedClass = $meta['related'];
        $relatedModel = new $relatedClass();
        $relatedTable = $relatedModel->getTable();
        $foreignKey   = $meta['foreignKey'];
        $localKey     = $meta['localKey'];
        $type         = $meta['type'];

        /** @var QueryBuilder $subQuery */
        $subQuery = $relatedClass::query();

        if ($type === 'belongsTo') {
            $subQuery->whereRaw("{$relatedTable}.{$localKey} = {$this->table}.{$foreignKey}");
        } else {
            $subQuery->whereRaw("{$relatedTable}.{$foreignKey} = {$this->table}.{$localKey}");
        }

        if ($callback !== null) {
            $callback($subQuery);
        }

        $subSql = "NOT EXISTS (SELECT 1 FROM {$relatedTable}" . $subQuery->compileWheres() . ")";

        return $this->whereRaw($subSql, $subQuery->getBindings(), $boolean);
    }

    /**
     * Menjalankan eager loading pada array of Model yang sudah ada di memori.
     * Dipakai oleh Model::load().
     *
     * @param Model[] $models
     */
    public function loadEager(array $models): void
    {
        if (!empty($this->eagerLoad) && !empty($models)) {
            $this->loadRelations($models);
        }
    }
}
