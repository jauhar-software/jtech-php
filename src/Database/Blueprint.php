<?php

declare(strict_types=1);

namespace Jtech\Database;

class Blueprint
{
    private string $table;
    private string $driver;

    /** @var array<int, array<string, mixed>> Daftar definisi kolom */
    private array $columns = [];

    /** @var string[] Daftar constraint tambahan (PRIMARY KEY, UNIQUE, INDEX, FOREIGN KEY) */
    private array $constraints = [];

    /** @var string[] Daftar kolom yang akan di-drop saat ALTER TABLE */
    private array $dropColumns = [];

    public function __construct(string $table, string $driver = 'mysql')
    {
        $this->table = $table;
        $this->driver = strtolower($driver);
    }

    public function id(string $column = 'id'): self
    {
        $def = match ($this->driver) {
            'pgsql'  => "{$column} BIGSERIAL PRIMARY KEY",
            'sqlite' => "{$column} INTEGER PRIMARY KEY AUTOINCREMENT",
            default  => "`{$column}` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY",
        };

        $this->columns[] = ['name' => $column, 'sql' => $def, 'raw' => true];
        return $this;
    }

    public function string(string $column, int $length = 255): self
    {
        return $this->addColumn($column, "VARCHAR({$length})");
    }

    public function text(string $column): self
    {
        return $this->addColumn($column, 'TEXT');
    }

    public function integer(string $column, bool $unsigned = false): self
    {
        $type = $unsigned && $this->driver !== 'pgsql' && $this->driver !== 'sqlite'
            ? 'INT UNSIGNED'
            : 'INT';

        return $this->addColumn($column, $type);
    }

    public function bigInteger(string $column, bool $unsigned = false): self
    {
        $type = $unsigned && $this->driver !== 'pgsql' && $this->driver !== 'sqlite'
            ? 'BIGINT UNSIGNED'
            : 'BIGINT';

        return $this->addColumn($column, $type);
    }

    public function decimal(string $column, int $precision = 10, int $scale = 2): self
    {
        return $this->addColumn($column, "DECIMAL({$precision}, {$scale})");
    }

    public function boolean(string $column): self
    {
        $type = $this->driver === 'pgsql' ? 'BOOLEAN' : 'TINYINT(1)';
        return $this->addColumn($column, $type);
    }

    public function json(string $column): self
    {
        $type = $this->driver === 'sqlite' ? 'TEXT' : 'JSON';
        return $this->addColumn($column, $type);
    }

    public function enum(string $column, array $values): self
    {
        if ($this->driver === 'mysql' || $this->driver === 'mariadb') {
            $list = implode(', ', array_map(fn($v) => "'" . addslashes((string) $v) . "'", $values));
            return $this->addColumn($column, "ENUM({$list})");
        }

        // Fallback untuk driver lain
        return $this->string($column, 50);
    }

    public function timestamp(string $column): self
    {
        return $this->addColumn($column, 'TIMESTAMP');
    }

    public function date(string $column): self
    {
        return $this->addColumn($column, 'DATE');
    }

    public function timestamps(): self
    {
        $this->timestamp('created_at')->nullable();
        $this->timestamp('updated_at')->nullable();
        return $this;
    }

    public function softDeletes(string $column = 'deleted_at'): self
    {
        return $this->timestamp($column)->nullable();
    }

    /**
     * Modifier untuk kolom terakhir yang ditambahkan.
     */
    public function nullable(bool $value = true): self
    {
        return $this->modifyLastColumn(['nullable' => $value]);
    }

    public function default(mixed $value): self
    {
        return $this->modifyLastColumn(['has_default' => true, 'default' => $value]);
    }

    public function unique(?string $column = null): self
    {
        if ($column === null) {
            return $this->modifyLastColumn(['unique' => true]);
        }

        $q = $this->quote($column);
        $this->constraints[] = "UNIQUE ({$q})";
        return $this;
    }

    public function index(string|array $columns): self
    {
        $cols = is_array($columns) ? $columns : [$columns];
        $quoted = implode(', ', array_map(fn($c) => $this->quote($c), $cols));
        $idxName = 'idx_' . $this->table . '_' . implode('_', $cols);

        if ($this->driver === 'mysql' || $this->driver === 'mariadb') {
            $this->constraints[] = "INDEX `{$idxName}` ({$quoted})";
        }

        return $this;
    }

    public function foreign(string $column, string $references, string $on, string $onDelete = 'CASCADE'): self
    {
        $col = $this->quote($column);
        $ref = $this->quote($references);
        $onTable = $this->quote($on);

        $this->constraints[] = "FOREIGN KEY ({$col}) REFERENCES {$onTable} ({$ref}) ON DELETE {$onDelete}";
        return $this;
    }

    public function toCreateSql(): string
    {
        $definitions = [];

        foreach ($this->columns as $col) {
            if (!empty($col['raw'])) {
                $definitions[] = $col['sql'];
                continue;
            }

            $line = $this->quote($col['name']) . ' ' . $col['type'];
            $line .= ($col['nullable'] ?? false) ? ' NULL' : ' NOT NULL';

            if (!empty($col['has_default'])) {
                $line .= ' DEFAULT ' . $this->formatDefault($col['default']);
            }

            if (!empty($col['unique'])) {
                $line .= ' UNIQUE';
            }
            if (!empty($col['primary'])) {
                $line .= ' PRIMARY KEY';
            }

            $definitions[] = $line;
        }

        foreach ($this->constraints as $constraint) {
            $definitions[] = $constraint;
        }

        $table = $this->quote($this->table);
        $body = implode(",\n    ", $definitions);

        $suffix = ($this->driver === 'mysql' || $this->driver === 'mariadb')
            ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            : '';

        return "CREATE TABLE IF NOT EXISTS {$table} (\n    {$body}\n){$suffix}";
    }

    private function addColumn(string $name, string $type): self
    {
        $this->columns[] = [
            'name'        => $name,
            'type'        => $type,
            'nullable'    => false,
            'has_default' => false,
            'default'     => null,
            'unique'      => false,
        ];

        return $this;
    }

    private function modifyLastColumn(array $changes): self
    {
        $lastIndex = count($this->columns) - 1;
        if ($lastIndex >= 0) {
            $this->columns[$lastIndex] = array_merge($this->columns[$lastIndex], $changes);
        }
        return $this;
    }

    private function formatDefault(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (strtoupper((string) $value) === 'CURRENT_TIMESTAMP') {
            return 'CURRENT_TIMESTAMP';
        }
        return "'" . addslashes((string) $value) . "'";
    }

    private function quote(string $identifier): string
    {
        return match ($this->driver) {
            'mysql', 'mariadb' => "`{$identifier}`",
            'pgsql'            => "\"{$identifier}\"",
            default            => $identifier,
        };
    }



    /**
     * Menghapus kolom dari tabel (digunakan di dalam Schema::table()).
     */
    public function dropColumn(string|array $columns): self
    {
        $cols = is_array($columns) ? $columns : func_get_args();
        $this->dropColumns = array_merge($this->dropColumns, $cols);
        return $this;
    }

    /**
     * Menandai kolom terakhir agar diubah (MODIFY COLUMN) bukan ditambah.
     */
    public function change(): self
    {
        return $this->modifyLastColumn(['change' => true]);
    }

    /**
     * Menempatkan kolom baru setelah kolom tertentu (khusus MySQL/MariaDB).
     */
    public function after(string $column): self
    {
        return $this->modifyLastColumn(['after' => $column]);
    }

    /**
     * Menghasilkan array SQL ALTER TABLE untuk Schema::table().
     *
     * @return string[]
     */
    public function toAlterSql(): array
    {
        $table = $this->quote($this->table);
        $statements = [];

        foreach ($this->columns as $col) {
            if (!empty($col['raw'])) {
                continue;
            }

            $colName = $this->quote($col['name']);
            $def = "{$colName} {$col['type']}";
            $def .= ($col['nullable'] ?? false) ? ' NULL' : ' NOT NULL';

            if (!empty($col['has_default'])) {
                $def .= ' DEFAULT ' . $this->formatDefault($col['default']);
            }

            if (!empty($col['change'])) {
                $statements[] = match ($this->driver) {
                    'pgsql' => "ALTER TABLE {$table} ALTER COLUMN {$colName} TYPE {$col['type']}",
                    default => "ALTER TABLE {$table} MODIFY COLUMN {$def}",
                };
            } else {
                $after = ($this->driver === 'mysql' || $this->driver === 'mariadb') && !empty($col['after'])
                    ? ' AFTER ' . $this->quote($col['after'])
                    : '';
                $statements[] = "ALTER TABLE {$table} ADD COLUMN {$def}{$after}";
            }
        }

        foreach ($this->dropColumns as $dropCol) {
            $colName = $this->quote($dropCol);
            $statements[] = "ALTER TABLE {$table} DROP COLUMN {$colName}";
        }

        foreach ($this->constraints as $constraint) {
            $statements[] = "ALTER TABLE {$table} ADD {$constraint}";
        }

        return $statements;
    }

    /**
     * Kolom ULID (26 karakter).
     */
    public function ulid(string $column = 'id'): self
    {
        return $this->addColumn($column, 'CHAR(26)');
    }

    /**
     * Kolom UUID (36 karakter).
     */
    public function uuid(string $column = 'id'): self
    {
        $type = $this->driver === 'pgsql' ? 'UUID' : 'CHAR(36)';
        return $this->addColumn($column, $type);
    }

    /**
     * Menjadikan kolom terakhir sebagai PRIMARY KEY (untuk string/ulid/uuid).
     * Contoh: $table->ulid('id')->primary();
     * Atau:   $table->string('code', 32)->primary();
     */
    public function primary(?string $column = null): self
    {
        if ($column === null) {
            return $this->modifyLastColumn(['primary' => true]);
        }

        $q = $this->quote($column);
        $this->constraints[] = "PRIMARY KEY ({$q})";
        return $this;
    }
}
