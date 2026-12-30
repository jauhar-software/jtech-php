<?php

declare(strict_types=1);

namespace Jtech\Http;

use Jtech\Database\Connection;
use Jtech\Exceptions\ValidationException;

class Validator
{
    /** @var array<string, mixed> */
    private array $data;

    /** @var array<string, string|array> */
    private array $rules;

    /** @var array<string, string[]> */
    private array $errors = [];

    /** @var array<string, mixed> */
    private array $validated = [];

    public function __construct(array $data, array $rules)
    {
        $this->data = $data;
        $this->rules = $rules;
        $this->run();
    }

    public static function make(array $data, array $rules): self
    {
        return new self($data, $rules);
    }

    public static function validateOrFail(array $data, array $rules): array
    {
        $validator = new self($data, $rules);

        if ($validator->fails()) {
            throw new ValidationException($validator->errors());
        }

        return $validator->validated();
    }

    public function fails(): bool
    {
        return !empty($this->errors);
    }

    public function errors(): array
    {
        return $this->errors;
    }

    public function validated(): array
    {
        return $this->validated;
    }

    private function run(): void
    {
        foreach ($this->rules as $field => $ruleSet) {
            $rules = is_array($ruleSet) ? $ruleSet : explode('|', $ruleSet);
            $hasField = array_key_exists($field, $this->data);
            $isSometimes = in_array('sometimes', $rules, true);

            // Jika ada rule 'sometimes' dan field tidak dikirim di request, lewati (tidak divalidasi & tidak masuk $validated)
            if ($isSometimes && !$hasField) {
                continue;
            }

            $value = $this->data[$field] ?? null;
            $isNullable = in_array('nullable', $rules, true);

            if ($isNullable && ($value === null || $value === '')) {
                $this->validated[$field] = null;
                continue;
            }

            $fieldValid = true;
            foreach ($rules as $rule) {
                if ($rule === 'sometimes' || $rule === 'nullable' || $rule === '') {
                    continue;
                }

                [$name, $param] = array_pad(explode(':', $rule, 2), 2, null);

                $error = $this->checkRule($field, $value, $name, $param);
                if ($error !== null) {
                    $this->errors[$field][] = $error;
                    $fieldValid = false;
                }
            }

            if ($fieldValid && $hasField) {
                $this->validated[$field] = $value;
            }
        }
    }

    private function checkRule(string $field, mixed $value, string $rule, ?string $param): ?string
    {
        return match ($rule) {
            'required' => ($value === null || $value === '' || (is_array($value) && empty($value)))
                ? "Field {$field} wajib diisi."
                : null,

            'string' => !is_string($value)
                ? "Field {$field} harus berupa teks."
                : null,

            'numeric' => !is_numeric($value)
                ? "Field {$field} harus berupa angka."
                : null,

            'integer', 'int' => filter_var($value, FILTER_VALIDATE_INT) === false
                ? "Field {$field} harus berupa bilangan bulat."
                : null,

            'email' => $this->checkEmail($field, $value, $param),

            'boolean', 'bool' => !is_bool($value) && !in_array($value, [0, 1, '0', '1', 'true', 'false'], true)
                ? "Field {$field} harus berupa boolean."
                : null,

            'array' => !is_array($value)
                ? "Field {$field} harus berupa array."
                : null,

            'min' => $this->checkMin($field, $value, (float) $param),
            'max' => $this->checkMax($field, $value, (float) $param),

            'in' => !in_array((string) $value, explode(',', (string) $param), true)
                ? "Field {$field} harus salah satu dari: {$param}."
                : null,

            'confirmed' => ($value !== ($this->data["{$field}_confirmation"] ?? null))
                ? "Konfirmasi {$field} tidak cocok."
                : null,

            'unique' => $this->checkUnique($field, $value, (string) $param),
            'exists' => $this->checkExists($field, $value, (string) $param),

            default => null,
        };
    }

    /**
     * Validasi format email.
     * Opsional: 'email:dns' untuk memverifikasi apakah domain punya MX/A record.
     */
    private function checkEmail(string $field, mixed $value, ?string $param): ?string
    {
        if (!is_string($value) || !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return "Field {$field} harus berupa format email yang valid.";
        }

        if ($param === 'dns') {
            $domain = substr(strrchr($value, '@') ?: '', 1);
            if ($domain === '' || (!checkdnsrr($domain, 'MX') && !checkdnsrr($domain, 'A'))) {
                return "Domain email pada field {$field} tidak aktif / tidak ditemukan.";
            }
        }

        return null;
    }

    /**
     * Rule: unique:table,column,exceptId,idColumn
     * Mendukung multi-database: unique:auth.users,email,5,id
     */
    private function checkUnique(string $field, mixed $value, string $param): ?string
    {
        if ($value === null || $value === '' || $param === '') {
            return null;
        }

        $parts = array_map('trim', explode(',', $param));
        $tableSpec = $parts[0];
        $column = $parts[1] ?? $field;
        $exceptId = $parts[2] ?? null;
        $idColumn = $parts[3] ?? 'id';

        [$connectionName, $table] = $this->parseConnectionAndTable($tableSpec);
        $conn = Connection::get($connectionName);

        $sql = "SELECT COUNT(*) as total FROM {$table} WHERE {$column} = ?";
        $bindings = [$value];

        if ($exceptId !== null && $exceptId !== '' && strtolower($exceptId) !== 'null') {
            $sql .= " AND {$idColumn} != ?";
            $bindings[] = $exceptId;
        }

        $row = $conn->query($sql, $bindings)->fetch();
        $count = (int) ($row['total'] ?? 0);

        if ($count > 0) {
            return "Nilai {$field} sudah digunakan.";
        }

        return null;
    }

    /**
     * Rule: exists:table,column
     * Mendukung multi-database: exists:auth.users,id
     */
    private function checkExists(string $field, mixed $value, string $param): ?string
    {
        if ($value === null || $value === '' || $param === '') {
            return null;
        }

        $parts = array_map('trim', explode(',', $param));
        $tableSpec = $parts[0];
        $column = $parts[1] ?? $field;

        [$connectionName, $table] = $this->parseConnectionAndTable($tableSpec);
        $conn = Connection::get($connectionName);

        $sql = "SELECT COUNT(*) as total FROM {$table} WHERE {$column} = ?";
        $row = $conn->query($sql, [$value])->fetch();
        $count = (int) ($row['total'] ?? 0);

        if ($count === 0) {
            return "Nilai {$field} tidak ditemukan di sistem.";
        }

        return null;
    }

    /**
     * Memecah 'auth.users' -> ['auth', 'users'] atau 'users' -> [null, 'users'].
     *
     * @return array{0: string|null, 1: string}
     */
    private function parseConnectionAndTable(string $tableSpec): array
    {
        if (str_contains($tableSpec, '.')) {
            [$connName, $table] = explode('.', $tableSpec, 2);
            return [$connName, $table];
        }
        return [null, $tableSpec];
    }

    private function checkMin(string $field, mixed $value, float $min): ?string
    {
        if (is_numeric($value) && !is_string($value)) {
            return $value < $min ? "Field {$field} minimal bernilai {$min}." : null;
        }
        if (is_string($value)) {
            return mb_strlen($value) < $min ? "Field {$field} minimal {$min} karakter." : null;
        }
        if (is_array($value)) {
            return count($value) < $min ? "Field {$field} minimal memiliki {$min} item." : null;
        }
        return null;
    }

    private function checkMax(string $field, mixed $value, float $max): ?string
    {
        if (is_numeric($value) && !is_string($value)) {
            return $value > $max ? "Field {$field} maksimal bernilai {$max}." : null;
        }
        if (is_string($value)) {
            return mb_strlen($value) > $max ? "Field {$field} maksimal {$max} karakter." : null;
        }
        if (is_array($value)) {
            return count($value) > $max ? "Field {$field} maksimal memiliki {$max} item." : null;
        }
        return null;
    }
}
