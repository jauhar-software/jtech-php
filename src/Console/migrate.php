#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Script ini hanya dapat dijalankan melalui CLI.\n");
}

// ---------------------------------------------------------
// 0. Cari root project:
//    - layout referensi: script ini di {root}/src/Console/
//    - layout vendor:    {root}/vendor/jauhar/jtech/src/Console/
//    - override:         --root=<path> atau env JTECH_ROOT
// ---------------------------------------------------------
$cliArgsEarly = array_slice($argv, 1);
$rootOverride = getenv('JTECH_ROOT') ?: null;
foreach ($cliArgsEarly as $arg) {
    if (str_starts_with($arg, '--root=')) {
        $rootOverride = substr($arg, strlen('--root='));
    }
}

$findProjectRoot = static function (string $start) use ($rootOverride): ?string {
    if ($rootOverride) {
        return rtrim($rootOverride, '/\\');
    }
    $dir = $start;
    for ($i = 0; $i < 10; $i++) {
        if (is_file($dir . '/vendor/autoload.php')
            && (is_file($dir . '/config/database.php') || is_file($dir . '/config/db_connection.php'))) {
            return $dir;
        }
        $parent = dirname($dir);
        if ($parent === $dir) {
            break;
        }
        $dir = $parent;
    }
    return null;
};

$projectRoot = $findProjectRoot(__DIR__) ?? dirname(__DIR__, 2);

$autoloadFile = $projectRoot . '/vendor/autoload.php';
if (!is_file($autoloadFile)) {
    $autoloadFile = dirname(__DIR__, 2) . '/vendor/autoload.php';
}
require $autoloadFile;

use Jtech\Database\Connection;
use Jtech\Database\Migrator;
use Jtech\Support\Env;

if (!defined('ROOTPATH')) {
    define('ROOTPATH', $projectRoot);
}

$envFile = $projectRoot . '/.env';
if (is_file($envFile)) {
    Env::load($envFile);
}

// ---------------------------------------------------------
// 1. Konfigurasi Database (config/database.php diutamakan)
// ---------------------------------------------------------
$dbConfigFile = $projectRoot . '/config/database.php';
if (is_file($dbConfigFile)) {
    Connection::configure(require $dbConfigFile, default: 'default');
} elseif (is_file($projectRoot . '/config/db_connection.php')) {
    $config = require $projectRoot . '/config/db_connection.php';
    $default = isset($config['default']) ? 'default' : (string) array_key_first($config);
    Connection::configure($config, default: $default);
} else {
    fwrite(STDERR, "Konfigurasi database tidak ditemukan di {$projectRoot}/config/\n");
    exit(1);
}

$migrationsPath = $projectRoot . '/database/migrations';

// ---------------------------------------------------------
// 2. Helper Output Warna ANSI
// ---------------------------------------------------------
$green  = fn(string $s) => "\033[32m{$s}\033[0m";
$yellow = fn(string $s) => "\033[33m{$s}\033[0m";
$red    = fn(string $s) => "\033[31m{$s}\033[0m";
$cyan   = fn(string $s) => "\033[36m{$s}\033[0m";
$bold   = fn(string $s) => "\033[1m{$s}\033[0m";

// ---------------------------------------------------------
// 3. Parsing Argumen CLI
// ---------------------------------------------------------
$args = array_slice($argv, 1);
$command = $args[0] ?? 'help';
$connectionName = null;
$force = false;

foreach ($args as $arg) {
    if (str_starts_with($arg, '--connection=')) {
        $connectionName = substr($arg, strlen('--connection='));
    }
    if ($arg === '--force' || $arg === '-f') {
        $force = true;
    }
}

// ---------------------------------------------------------
// 4. Eksekusi Perintah
// ---------------------------------------------------------
try {
    $migrator = new Migrator($migrationsPath, $connectionName);
    $connLabel = $connectionName ?? 'default';

    switch ($command) {
        case 'migrate':
            echo $bold("Menjalankan migrasi pada koneksi [{$connLabel}]...\n");
            $ran = $migrator->migrate();

            if (empty($ran)) {
                echo $yellow("Tidak ada migrasi baru untuk dijalankan.\n");
            } else {
                foreach ($ran as $name) {
                    echo "  " . $green("✔ Migrated:") . " {$name}\n";
                }
                echo "\n" . $green(count($ran) . " migrasi berhasil dijalankan.\n");
            }
            break;

        case 'rollback':
            echo $bold("Membatalkan batch migrasi terakhir pada koneksi [{$connLabel}]...\n");
            $rolledBack = $migrator->rollback();

            if (empty($rolledBack)) {
                echo $yellow("Tidak ada migrasi untuk di-rollback.\n");
            } else {
                foreach ($rolledBack as $name) {
                    echo "  " . $cyan("↩ Rolled back:") . " {$name}\n";
                }
                echo "\n" . $green(count($rolledBack) . " migrasi berhasil di-rollback.\n");
            }
            break;

        case 'fresh':
            if (!$force) {
                echo $red("PERINGATAN: Perintah 'fresh' akan MENGHAPUS SEMUA TABEL di koneksi [{$connLabel}]!\n");
                echo "Ketik 'yes' untuk melanjutkan: ";
                $confirm = trim((string) fgets(STDIN));
                if (strtolower($confirm) !== 'yes') {
                    echo $yellow("Dibatalkan.\n");
                    exit(0);
                }
            }

            echo $bold("Menghapus semua tabel & menjalankan ulang migrasi [{$connLabel}]...\n");
            $ran = $migrator->fresh();

            foreach ($ran as $name) {
                echo "  " . $green("✔ Migrated:") . " {$name}\n";
            }
            echo "\n" . $green("Fresh migrate selesai (" . count($ran) . " migrasi).\n");
            break;

        case 'status':
            echo $bold("Status Migrasi [{$connLabel}]:\n\n");
            $statuses = $migrator->status();

            if (empty($statuses)) {
                echo $yellow("Tidak ada file migrasi ditemukan di {$migrationsPath}\n");
                break;
            }

            $maxLen = max(array_map(fn($r) => strlen($r['migration']), $statuses));
            $maxLen = max($maxLen, 10);

            printf("  %s | %-{$maxLen}s | %s\n", 'Status ', 'Migration', 'Batch');
            echo '  ' . str_repeat('-', $maxLen + 20) . "\n";

            foreach ($statuses as $row) {
                $statusText = $row['status'] === 'Ran'
                    ? $green('Ran    ')
                    : $yellow('Pending');
                $batchText = $row['batch'] !== null ? (string) $row['batch'] : '-';

                printf("  %s | %-{$maxLen}s | %s\n", $statusText, $row['migration'], $batchText);
            }
            echo "\n";
            break;
        case 'make:migration':
            $name = $args[1] ?? null;

            if (!$name || str_starts_with($name, '--')) {
                echo $red("[ERROR] Nama migrasi wajib diisi.\n");
                echo "Contoh: php jtech make:migration create_users_table\n";
                exit(1);
            }

            $cleanName = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9_]+/', '_', $name), '_'));
            $timestamp = date('Y_m_d_His');
            $fileName  = "{$timestamp}_{$cleanName}.php";

            if (!is_dir($migrationsPath)) {
                mkdir($migrationsPath, 0775, true);
            }

            $filePath = $migrationsPath . DIRECTORY_SEPARATOR . $fileName;

            $tableName = 'nama_tabel';
            $isCreate  = false;
            if (preg_match('/^create_(.+)_table$/', $cleanName, $matches)) {
                $tableName = $matches[1];
                $isCreate  = true;
            }

            $connProperty = $connectionName !== null
                ? "'{$connectionName}'"
                : 'null';

            $connChain = $connectionName !== null
                ? "Schema::connection('{$connectionName}')->"
                : 'Schema::';

            if ($isCreate) {
                $stub = <<<PHP
                <?php

                use Jtech\Database\Migration;
                use Jtech\Database\Connection;
                use Jtech\Database\Schema;
                use Jtech\Database\Blueprint;

                return new class extends Migration {
                    protected ?string \$connection = {$connProperty};

                    public function up(Connection \$conn): void
                    {
                        {$connChain}create('{$tableName}', function (Blueprint \$table) {
                            \$table->ulid('id')->primary();
                            // Tambahkan kolom di sini...
                            \$table->timestamps();
                        });
                    }

                    public function down(Connection \$conn): void
                    {
                        {$connChain}dropIfExists('{$tableName}');
                    }
                };

                PHP;
            } else {
                $stub = <<<PHP
                <?php

                use Jtech\Database\Migration;
                use Jtech\Database\Connection;
                use Jtech\Database\Schema;
                use Jtech\Database\Blueprint;

                return new class extends Migration {
                    protected ?string \$connection = {$connProperty};

                    public function up(Connection \$conn): void
                    {
                        // Tulis perubahan skema di sini...
                    }

                    public function down(Connection \$conn): void
                    {
                        // Tulis rollback perubahan skema di sini...
                    }
                };

                PHP;
            }

            file_put_contents($filePath, $stub);
            echo $green("✔ Migrasi berhasil dibuat:") . " {$fileName}\n";
            echo "  Lokasi: {$filePath}\n";
            break;
        case 'make:model':
            $rawName = $args[1] ?? null;

            if (!$rawName || str_starts_with($rawName, '--') || str_starts_with($rawName, '-')) {
                echo $red("[ERROR] Nama model wajib diisi.\n");
                echo "Contoh: php jtech make:model Product -m\n";
                exit(1);
            }

            $withMigration = false;
            $customTable   = null;
            foreach ($args as $arg) {
                if ($arg === '-m' || $arg === '--migration') {
                    $withMigration = true;
                }
                if (str_starts_with($arg, '--table=')) {
                    $customTable = substr($arg, strlen('--table='));
                }
            }

            $className = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $rawName)));

            $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $className));
            if ($customTable !== null) {
                $tableName = $customTable;
            } elseif (str_ends_with($snake, 'y') && !preg_match('/[aeiou]y$/', $snake)) {
                $tableName = substr($snake, 0, -1) . 'ies';
            } elseif (str_ends_with($snake, 's')) {
                $tableName = $snake . 'es';
            } else {
                $tableName = $snake . 's';
            }

            $modelsPath = $projectRoot . '/app/Models';
            if (!is_dir($modelsPath)) {
                mkdir($modelsPath, 0775, true);
            }

            $filePath = $modelsPath . DIRECTORY_SEPARATOR . "{$className}.php";

            if (file_exists($filePath) && !$force) {
                echo $red("[ERROR] Model '{$className}' sudah ada di {$filePath}\n");
                echo "Gunakan flag --force (-f) untuk menimpa file.\n";
                exit(1);
            }

            $connProperty = $connectionName !== null
                ? "'{$connectionName}'"
                : 'null';

            $modelStub = <<<PHP
            <?php

            declare(strict_types=1);

            namespace App\Models;

            use Jtech\Database\Model;

            class {$className} extends Model
            {
                protected ?string \$connection = {$connProperty};
                protected string \$table = '{$tableName}';
                protected string \$primaryKey = 'id';

                protected bool \$timestamps = true;
                protected bool \$softDeletes = false;
                protected bool \$incrementing = false;
                protected bool \$usesUlids = true;
                protected string \$keyType = 'string';

                protected array \$fillable = [
                    // Tambahkan kolom yang boleh diisi...
                ];

                protected array \$hidden = [
                    // Contoh: 'password',
                ];

                protected array \$casts = [
                    // Contoh: 'is_active' => 'bool', 'meta' => 'array',
                ];
            }

            PHP;

            file_put_contents($filePath, $modelStub);
            echo $green("✔ Model berhasil dibuat:") . " App\\Models\\{$className}\n";
            echo "  Lokasi: {$filePath}\n";

            if ($withMigration) {
                $timestamp = date('Y_m_d_His');
                $migFileName = "{$timestamp}_create_{$tableName}_table.php";
                if (!is_dir($migrationsPath)) {
                    mkdir($migrationsPath, 0775, true);
                }
                $migFilePath = $migrationsPath . DIRECTORY_SEPARATOR . $migFileName;

                $connChain = $connectionName !== null
                    ? "Schema::connection('{$connectionName}')->"
                    : 'Schema::';

                $migStub = <<<PHP
                <?php

                use Jtech\Database\Migration;
                use Jtech\Database\Connection;
                use Jtech\Database\Schema;
                use Jtech\Database\Blueprint;

                return new class extends Migration {
                    protected ?string \$connection = {$connProperty};

                    public function up(Connection \$conn): void
                    {
                        {$connChain}create('{$tableName}', function (Blueprint \$table) {
                            \$table->ulid('id')->primary();
                            // Tambahkan kolom di sini...
                            \$table->timestamps();
                        });
                    }

                    public function down(Connection \$conn): void
                    {
                        {$connChain}dropIfExists('{$tableName}');
                    }
                };

                PHP;

                file_put_contents($migFilePath, $migStub);
                echo $green("✔ Migrasi otomatis dibuat:") . " {$migFileName}\n";
                echo "  Lokasi: {$migFilePath}\n";
            }
            break;
        case 'help':
        default:
            echo $bold("Jtech\\Database Migrator CLI\n\n");
            echo "Penggunaan:\n";
            echo "  php jtech <perintah> [opsi]\n\n";
            echo "Perintah:\n";
            echo "  " . $green('migrate') . "    Menjalankan semua migrasi yang pending\n";
            echo "  " . $cyan('rollback') . "   Membatalkan batch migrasi terakhir\n";
            echo "  " . $yellow('status') . "     Menampilkan status setiap file migrasi\n";
            echo "  " . $cyan('fresh') . "      Drop semua tabel & jalankan ulang semua migrasi\n\n";
            echo "Opsi:\n";
            echo "  --connection=<nama>   Pilih koneksi database tertentu (contoh: --connection=auth)\n";
            echo "  --force, -f           Lewati konfirmasi pada perintah 'fresh'\n";
            echo "  --root=<path>         Override root project (default: deteksi otomatis dari vendor/config)\n";
            break;
    }
} catch (Throwable $e) {
    fwrite(STDERR, $red("\n[ERROR] " . $e->getMessage() . "\n"));
    exit(1);
}
