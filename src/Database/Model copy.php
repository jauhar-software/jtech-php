<?php

declare(strict_types=1);

namespace Jtech\Database;

use JsonSerializable;
use RuntimeException;
use BadMethodCallException;

abstract class Model implements JsonSerializable
{
    protected ?string $connection = null;
    protected string $table = '';
    protected string $primaryKey = 'id';

    // Auto Timestamps
    protected bool $timestamps = true;
    protected string $createdAtColumn = 'created_at';
    protected string $updatedAtColumn = 'updated_at';

    // Soft Delete
    protected bool $softDeletes = false;
    protected string $deletedAtColumn = 'deleted_at';

    protected array $fillable = [];
    protected array $hidden = [];

    /** @var array<string, string> Contoh: ['is_active' => 'bool', 'meta' => 'array'] */
    protected array $casts = [];

    protected array $attributes = [];
    protected array $original = [];
    protected array $relations = [];
    protected bool $exists = false;

    /** @var bool True jika primary key auto-increment integer */
    protected bool $incrementing = true;

    /** @var string Tipe primary key ('int', 'string', 'ulid') */
    protected string $keyType = 'int';

    /** @var bool Otomatis generate ULID saat insert jika PK belum diisi */
    protected bool $usesUlids = false;

    /** @var string[] Daftar nama virtual/modified attribute yang ikut masuk ke toArray() / JSON */
    protected array $appends = [];

    public function __construct(array $attributes = [])
    {
        if (!empty($attributes)) {
            $this->fill($attributes);
        }
    }

    public static function query(): QueryBuilder
    {
        $instance = new static();
        $conn = Connection::get($instance->connection);
        return new QueryBuilder($conn, $instance->getTable(), static::class);
    }

    public static function with(string|array $relations): QueryBuilder
    {
        return static::query()->with($relations);
    }

    public static function all(): array
    {
        return static::query()->get();
    }

    public static function find(int|string $id): ?static
    {
        $instance = new static();
        return static::query()->find($id, $instance->primaryKey);
    }

    public static function where(string $column, mixed $operator, mixed $value = null): QueryBuilder
    {
        return func_num_args() === 2
            ? static::query()->where($column, $operator)
            : static::query()->where($column, $operator, $value);
    }

    public static function whereIn(string $column, array $values): QueryBuilder
    {
        return static::query()->whereIn($column, $values);
    }

    public static function withTrashed(): QueryBuilder
    {
        return static::query()->withTrashed();
    }

    public static function onlyTrashed(): QueryBuilder
    {
        return static::query()->onlyTrashed();
    }

    public static function create(array $attributes): static
    {
        $model = new static($attributes);
        $model->save();
        return $model;
    }

    public function getTable(): string
    {
        return $this->table;
    }

    public function getKeyName(): string
    {
        return $this->primaryKey;
    }

    public function getForeignKey(): string
    {
        $className = basename(str_replace('\\', '/', static::class));
        $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $className));
        return $snake . '_' . $this->primaryKey;
    }

    private function getSingularTableName(string $table): string
    {
        return rtrim($table, 's');
    }

    public function usesSoftDeletes(): bool
    {
        return $this->softDeletes;
    }

    public function getDeletedAtColumn(): string
    {
        return $this->deletedAtColumn;
    }

    public function getRawAttribute(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    public function setRelation(string $name, mixed $value): void
    {
        $this->relations[$name] = $value;
    }

    public function fill(array $attributes): self
    {
        foreach ($attributes as $key => $value) {
            if (empty($this->fillable) || in_array($key, $this->fillable, true)) {
                $this->__set($key, $value);
            }
        }
        return $this;
    }

    public function hydrate(array $row): static
    {
        $this->attributes = $row;
        $this->original = $row;
        $this->exists = true;
        return $this;
    }

    public function save(): bool
    {
        $query = static::query()->withTrashed();
        $now = date('Y-m-d H:i:s');

        if ($this->exists) {
            $dirty = $this->getDirty();
            if (empty($dirty)) {
                return true;
            }

            if ($this->timestamps) {
                $this->attributes[$this->updatedAtColumn] = $now;
                $dirty[$this->updatedAtColumn] = $now;
            }

            $pkValue = $this->attributes[$this->primaryKey] ?? null;
            if ($pkValue === null) {
                throw new RuntimeException("Primary key '{$this->primaryKey}' tidak ditemukan untuk update.");
            }

            $query->where($this->primaryKey, $pkValue)->update($dirty);
            $this->original = $this->attributes;
            return true;
        }

        if ($this->timestamps) {
            $this->attributes[$this->createdAtColumn] ??= $now;
            $this->attributes[$this->updatedAtColumn] ??= $now;
        }

        // Auto-generate ULID jika model mengaktifkannya dan PK belum diisi
        if ($this->usesUlids && empty($this->attributes[$this->primaryKey])) {
            $this->attributes[$this->primaryKey] = \Jtech\Support\Ulid::generate();
        }

        $insertId = $query->insert($this->attributes);

        // Hanya timpa PK dengan lastInsertId() jika model menggunakan auto-increment
        if ($this->incrementing && $insertId !== false && $insertId !== '0') {
            $this->attributes[$this->primaryKey] = is_numeric($insertId) ? (int) $insertId : $insertId;
        }

        $this->original = $this->attributes;
        $this->exists = true;
        return true;
    }

    public function restore(): bool
    {
        if (!$this->softDeletes) {
            return false;
        }

        $this->attributes[$this->deletedAtColumn] = null;
        return $this->save();
    }

    // ---------------------------------------------------------
    // Definisi Relasi (Gaya Laravel)
    // ---------------------------------------------------------

    /**
     * Relasi 1-to-1: User hasOne Profile
     */
    protected function hasOne(string $related, ?string $foreignKey = null, ?string $localKey = null): array
    {
        $foreignKey ??= $this->getForeignKey();
        $localKey   ??= $this->primaryKey;

        return [
            'type'       => 'hasOne',
            'related'    => $related,
            'foreignKey' => $foreignKey,
            'localKey'   => $localKey,
        ];
    }

    /**
     * Relasi 1-to-Many: ApiProvider hasMany ApiKeyProvider
     */
    protected function hasMany(string $related, ?string $foreignKey = null, ?string $localKey = null): array
    {
        $foreignKey ??= $this->getForeignKey();
        $localKey   ??= $this->primaryKey;

        return [
            'type'       => 'hasMany',
            'related'    => $related,
            'foreignKey' => $foreignKey,
            'localKey'   => $localKey,
        ];
    }

    /**
     * Relasi Inverse 1-to-1 / Many-to-1: ApiKeyProvider belongsTo ApiProvider
     */
    protected function belongsTo(string $related, ?string $foreignKey = null, ?string $ownerKey = null): array
    {
        $relatedInstance = new $related();
        $foreignKey ??= $relatedInstance->getForeignKey();
        $ownerKey   ??= $relatedInstance->getKeyName();

        return [
            'type'       => 'belongsTo',
            'related'    => $related,
            'foreignKey' => $foreignKey,
            'localKey'   => $ownerKey,
        ];
    }

    /**
     * Relasi Many-to-Many dengan tabel pivot: User belongsToMany Role
     */
    protected function belongsToMany(
        string $related,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null
    ): array {
        $relatedInstance = new $related();

        if ($table === null) {
            $tables = [
                $this->getSingularTableName($this->table),
                $this->getSingularTableName($relatedInstance->getTable()),
            ];
            sort($tables);
            $table = implode('_', $tables);
        }

        $foreignPivotKey ??= $this->getForeignKey();
        $relatedPivotKey ??= $relatedInstance->getForeignKey();
        $parentKey       ??= $this->primaryKey;
        $relatedKey      ??= $relatedInstance->getKeyName();

        return [
            'type'            => 'belongsToMany',
            'related'         => $related,
            'pivotTable'      => $table,
            'foreignPivotKey' => $foreignPivotKey,
            'relatedPivotKey' => $relatedPivotKey,
            'localKey'        => $parentKey,
            'relatedKey'      => $relatedKey,
        ];
    }

    /**
     * Relasi Has-One-Through: Mechanic hasOneThrough Owner via Car
     */
    protected function hasOneThrough(
        string $related,
        string $through,
        ?string $firstKey = null,
        ?string $secondKey = null,
        ?string $localKey = null,
        ?string $secondLocalKey = null
    ): array {
        $throughInstance = new $through();

        return [
            'type'           => 'hasOneThrough',
            'related'        => $related,
            'through'        => $through,
            'firstKey'       => $firstKey ?? $this->getForeignKey(),
            'secondKey'      => $secondKey ?? $throughInstance->getForeignKey(),
            'localKey'       => $localKey ?? $this->primaryKey,
            'secondLocalKey' => $secondLocalKey ?? $throughInstance->getKeyName(),
        ];
    }

    /**
     * Relasi Has-Many-Through: User hasManyThrough ApiKeyProvider via ApiProvider
     */
    protected function hasManyThrough(
        string $related,
        string $through,
        ?string $firstKey = null,
        ?string $secondKey = null,
        ?string $localKey = null,
        ?string $secondLocalKey = null
    ): array {
        $throughInstance = new $through();

        return [
            'type'           => 'hasManyThrough',
            'related'        => $related,
            'through'        => $through,
            'firstKey'       => $firstKey ?? $this->getForeignKey(),
            'secondKey'      => $secondKey ?? $throughInstance->getForeignKey(),
            'localKey'       => $localKey ?? $this->primaryKey,
            'secondLocalKey' => $secondLocalKey ?? $throughInstance->getKeyName(),
        ];
    }

    public function getDirty(): array
    {
        $dirty = [];
        foreach ($this->attributes as $key => $value) {
            if (!array_key_exists($key, $this->original) || $this->original[$key] !== $value) {
                $dirty[$key] = $value;
            }
        }
        return $dirty;
    }

    public function __get(string $key): mixed
    {
        // 1. Cek apakah sudah ada di attributes (dengan cast bila dideklarasikan)
        if (array_key_exists($key, $this->attributes)) {
            return $this->castAttribute($key, $this->attributes[$key]);
        }

        // 2. Cek apakah relasi sudah di-load (eager atau lazy)
        if (array_key_exists($key, $this->relations)) {
            return $this->relations[$key];
        }

        // 3. Cek apakah ada accessor get{StudlyKey}Attribute()
        $studly = $this->studly($key);
        $accessor = "get{$studly}Attribute";
        if (method_exists($this, $accessor)) {
            return $this->{$accessor}();
        }

        // 4. Lazy Loading: jika ada method relasi dengan nama $key, jalankan query-nya!
        if (method_exists($this, $key)) {
            $meta = $this->{$key}();

            if (is_array($meta) && isset($meta['type'], $meta['related'], $meta['localKey'])) {
                $result = $this->resolveRelationQuery($meta);
                $this->relations[$key] = $result;
                return $result;
            }
        }

        return null;
    }

    /**
     * Eksekusi query database untuk lazy loading relasi.
     */
    protected function resolveRelationQuery(array $meta): mixed
    {
        $type         = $meta['type'];
        $relatedClass = $meta['related'];
        $localKey     = $meta['localKey'];

        if ($type === 'belongsTo') {
            $fkValue = $this->attributes[$meta['foreignKey']] ?? null;
            if ($fkValue === null) {
                return null;
            }
            return $relatedClass::query()->where($localKey, $fkValue)->first();
        }

        if ($type === 'belongsToMany') {
            $pkValue = $this->attributes[$localKey] ?? null;
            if ($pkValue === null) {
                return [];
            }

            $relatedModel    = new $relatedClass();
            $relatedTable    = $relatedModel->getTable();
            $pivotTable      = $meta['pivotTable'];
            $foreignPivotKey = $meta['foreignPivotKey'];
            $relatedPivotKey = $meta['relatedPivotKey'];
            $relatedKey      = $meta['relatedKey'];

            return $relatedClass::query()
                ->select(["{$relatedTable}.*"])
                ->join($pivotTable, "{$pivotTable}.{$relatedPivotKey}", '=', "{$relatedTable}.{$relatedKey}")
                ->where("{$pivotTable}.{$foreignPivotKey}", $pkValue)
                ->get();
        }

        if ($type === 'hasOneThrough' || $type === 'hasManyThrough') {
            $pkValue = $this->attributes[$localKey] ?? null;
            if ($pkValue === null) {
                return $type === 'hasOneThrough' ? null : [];
            }

            $relatedModel   = new $relatedClass();
            $throughModel   = new $meta['through']();
            $relatedTable   = $relatedModel->getTable();
            $throughTable   = $throughModel->getTable();
            $firstKey       = $meta['firstKey'];
            $secondKey      = $meta['secondKey'];
            $secondLocalKey = $meta['secondLocalKey'];

            $query = $relatedClass::query()
                ->select(["{$relatedTable}.*"])
                ->join($throughTable, "{$throughTable}.{$secondLocalKey}", '=', "{$relatedTable}.{$secondKey}")
                ->where("{$throughTable}.{$firstKey}", $pkValue);

            return $type === 'hasOneThrough' ? $query->first() : $query->get();
        }

        // hasMany / hasOne
        $pkValue = $this->attributes[$localKey] ?? null;
        if ($pkValue === null) {
            return $type === 'hasOne' ? null : [];
        }

        $query = $relatedClass::query()->where($meta['foreignKey'], $pkValue);

        return $type === 'hasOne' ? $query->first() : $query->get();
    }

    /**
     * Mutator & Casting saat menulis atribut.
     */
    public function __set(string $name, mixed $value): void
    {
        $mutator = 'set' . $this->studly($name) . 'Attribute';
        if (method_exists($this, $mutator)) {
            $value = $this->{$mutator}($value);
        }

        if (isset($this->casts[$name]) && in_array($this->casts[$name], ['array', 'json'], true) && is_array($value)) {
            $value = json_encode($value);
        }

        // PDO mengikat PHP false sebagai string kosong (gagal insert ke kolom
        // int/tinyint, mis. SQLSTATE 1366) — simpan bool sebagai int 0/1 di
        // atribut DB; cast 'bool' tetap mengembalikan bool saat dibaca.
        if (is_bool($value)) {
            $value = (int) $value;
        }

        $this->attributes[$name] = $value;
    }

    public function __isset(string $name): bool
    {
        return isset($this->attributes[$name]) || isset($this->relations[$name]);
    }

    /**
     * Mendukung pemanggilan Query Scope statis: Order::paid()->get()
     */
    public static function __callStatic(string $method, array $arguments): mixed
    {
        $query = static::query();
        $scopeMethod = 'scope' . ucfirst($method);
        $instance = new static();

        if (method_exists($instance, $scopeMethod)) {
            return $instance->{$scopeMethod}($query, ...$arguments) ?? $query;
        }

        throw new BadMethodCallException("Static method '{$method}' tidak ditemukan di " . static::class);
    }

    private function castAttribute(string $key, mixed $value): mixed
    {
        if ($value === null || !isset($this->casts[$key])) {
            return $value;
        }

        return match ($this->casts[$key]) {
            'int', 'integer' => (int) $value,
            'float', 'double' => (float) $value,
            'bool', 'boolean' => (bool) $value,
            'string' => (string) $value,
            'array', 'json' => is_string($value) ? json_decode($value, true) : $value,
            default => $value,
        };
    }

    private function studly(string $value): string
    {
        return str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $value)));
    }

    public function toArray(): array
    {
        $data = [];
        foreach ($this->attributes as $key => $value) {
            $data[$key] = $this->castAttribute($key, $value);
        }

        // Hapus alias internal hasil eager loading pivot/through
        unset($data['pivot_parent_id'], $data['through_parent_id']);

        // 1. Terapkan accessor untuk attribute yang ada di $appends
        foreach ($this->appends as $appendKey) {
            $data[$appendKey] = $this->getAccessorValue($appendKey);
        }

        // 2. Sembunyikan kolom yang ada di $hidden
        foreach ($this->hidden as $hiddenKey) {
            unset($data[$hiddenKey]);
        }

        // 3. Ikutkan relasi yang sudah di-eager load (otomatis jalankan toArray() & $appends milik relasi)
        foreach ($this->relations as $name => $relation) {
            if (is_array($relation)) {
                $data[$name] = array_map(
                    fn($item) => $item instanceof self ? $item->toArray() : $item,
                    $relation
                );
            } elseif ($relation instanceof self) {
                $data[$name] = $relation->toArray();
            } else {
                $data[$name] = $relation;
            }
        }

        return $data;
    }

    /**
     * Lazy eager loading: memuat satu atau lebih relasi (termasuk nested dot notation
     * & closure constraint) ke instance model yang sudah ada di memori.
     *
     * @param string|array<int|string, string|callable> $relations
     */
    public function load(string|array $relations): static
    {
        if (!$this->exists) {
            return $this;
        }

        static::query()
            ->with($relations)
            ->loadEager([$this]);

        return $this;
    }

    protected function getAccessorValue(string $key): mixed
    {
        $studly = $this->studly($key);
        $method = "get{$studly}Attribute";

        if (method_exists($this, $method)) {
            return $this->{$method}();
        }

        return $this->attributes[$key] ?? null;
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public static function insert(array $data): bool
    {
        if (empty($data)) {
            return false;
        }

        $instance = new static();
        $now = date('Y-m-d H:i:s');

        $isBulk = isset($data[0]) && is_array($data[0]);
        $rows = $isBulk ? $data : [$data];

        $query = static::query();

        foreach ($rows as $row) {
            if ($instance->usesUlids && empty($row[$instance->primaryKey])) {
                $row[$instance->primaryKey] = \Jtech\Support\Ulid::generate();
            }

            if ($instance->timestamps) {
                $row[$instance->createdAtColumn] ??= $now;
                $row[$instance->updatedAtColumn] ??= $now;
            }

            $query->insert($row);
        }

        return true;
    }

    public static function updateOrCreate(array $attributes, array $values = []): static
    {
        $query = static::query();

        foreach ($attributes as $column => $value) {
            $query->where($column, $value);
        }

        /** @var static|null $model */
        $model = $query->first();

        if ($model !== null) {
            $model->update($values);
            return $model;
        }

        return static::create(array_merge($attributes, $values));
    }

    public function update(array $attributes): bool
    {
        return $this->fill($attributes)->save();
    }

    public function delete(): bool
    {
        if (!$this->exists) {
            return false;
        }

        return $this->softDeletes
            ? $this->soft_delete()
            : $this->force_delete();
    }

    public function soft_delete(): bool
    {
        if (!$this->exists) {
            return false;
        }

        $this->attributes[$this->deletedAtColumn] = date('Y-m-d H:i:s');
        return $this->save();
    }

    public function force_delete(): bool
    {
        if (!$this->exists) {
            return false;
        }

        $pkValue = $this->attributes[$this->primaryKey] ?? null;
        if ($pkValue === null) {
            return false;
        }

        static::query()->withTrashed()->where($this->primaryKey, $pkValue)->delete();
        $this->exists = false;
        return true;
    }

    public function forceDelete(): bool
    {
        return $this->force_delete();
    }

    public function refresh(string|array|null $relations = null): static
    {
        if (!$this->exists) {
            return $this;
        }

        $pkValue = $this->attributes[$this->primaryKey] ?? null;
        if ($pkValue === null) {
            return $this;
        }

        $query = static::query()->withTrashed()->where($this->primaryKey, $pkValue);

        if ($relations !== null) {
            $query->with($relations);
        }

        /** @var static|null $latest */
        $latest = $query->first();

        if ($latest !== null) {
            $this->attributes = $latest->attributes;
            $this->original   = $latest->original;
            $this->relations  = $relations !== null ? $latest->relations : [];
        }

        return $this;
    }

    public function fresh(string|array|null $relations = null): ?static
    {
        if (!$this->exists) {
            return null;
        }

        $pkValue = $this->attributes[$this->primaryKey] ?? null;
        if ($pkValue === null) {
            return null;
        }

        $query = static::query()->withTrashed()->where($this->primaryKey, $pkValue);

        if ($relations !== null) {
            $query->with($relations);
        }

        return $query->first();
    }
}
