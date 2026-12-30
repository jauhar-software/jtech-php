#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Script ini hanya dapat dijalankan melalui CLI.\n");
}

// ---------------------------------------------------------
// 0. Cari root project (sama seperti migrate.php):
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
            && (is_file($dir . '/app/Schedule/schedule.php') || is_file($dir . '/config/db_connection.php'))) {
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
use Jtech\Schedule\Scheduler;
use Jtech\Support\Env;

if (!defined('ROOTPATH')) {
    define('ROOTPATH', $projectRoot);
}

$envFile = $projectRoot . '/.env';
if (is_file($envFile)) {
    Env::load($envFile);
}

// Event terjadwal boleh memakai database yang sama dengan aplikasi web.
$dbConnectionFile = $projectRoot . '/config/db_connection.php';
$dbConfigFile = $projectRoot . '/config/database.php';
if (is_file($dbConnectionFile)) {
    $config = require $dbConnectionFile;
    if (is_array($config) && $config !== []) {
        $default = isset($config['default']) ? 'default' : (string) array_key_first($config);
        Connection::configure($config, default: $default);
    }
} elseif (is_file($dbConfigFile)) {
    Connection::configure(require $dbConfigFile, default: 'default');
}

// ---------------------------------------------------------
// Helper output
// ---------------------------------------------------------
$green  = fn(string $s) => "\033[32m{$s}\033[0m";
$yellow = fn(string $s) => "\033[33m{$s}\033[0m";
$red    = fn(string $s) => "\033[31m{$s}\033[0m";
$bold   = fn(string $s) => "\033[1m{$s}\033[0m";

// ---------------------------------------------------------
// Parsing argumen
// ---------------------------------------------------------
$args = array_slice($argv, 1);
$rawCommand = $args[0] ?? 'help';
$command = match ($rawCommand) {
    'schedule:run', 'run' => 'run',
    'schedule:list', 'list' => 'list',
    default => $rawCommand,
};
$force = in_array('--force', $args, true) || in_array('-f', $args, true);
$scheduleFile = $projectRoot . '/app/Schedule/schedule.php';
foreach ($args as $arg) {
    if (str_starts_with($arg, '--file=')) {
        $scheduleFile = substr($arg, strlen('--file='));
    }
}

if (!in_array($command, ['run', 'list'], true)) {
    echo $bold("Jtech Scheduler\n\n");
    echo "Penggunaan:\n";
    echo "  " . $green('php jtech schedule:run') . " [--force]   Jalankan event yang due sekarang\n";
    echo "  " . $green('php jtech schedule:list') . "          Daftar event + status due\n";
    echo "\nOpsi:\n";
    echo "  --force, -f        Jalankan semua event (abaikan cron & dedupe)\n";
    echo "  --file=<path>      File definisi schedule (default: app/Schedule/schedule.php)\n";
    echo "  --root=<path>      Override root project\n";
    exit($command === 'help' ? 0 : 1);
}

// Runner untuk event command: `php {root}/jtech <command> <args...>`.
$jtechScript = $projectRoot . '/jtech';
$commandRunner = static function (string $cmd, array $cmdArgs) use ($jtechScript): string {
    if (!is_file($jtechScript)) {
        throw new RuntimeException("CLI project tidak ditemukan: {$jtechScript}");
    }

    $process = proc_open(
        array_merge([PHP_BINARY, $jtechScript, $cmd], $cmdArgs),
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
    );

    if (!is_resource($process)) {
        throw new RuntimeException("Gagal menjalankan command: {$cmd}");
    }

    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    $output = trim($stdout . $stderr);
    if ($exitCode !== 0) {
        throw new RuntimeException("Command '{$cmd}' gagal (exit {$exitCode}): " . $output);
    }

    return $output;
};

try {
    $scheduler = new Scheduler(commandRunner: $commandRunner);
    $scheduler->loadFromFile($scheduleFile);

    $now = new DateTimeImmutable('now');

    if ($command === 'list') {
        $events = $scheduler->events();
        if ($events === []) {
            echo $yellow("Tidak ada event terjadwal di {$scheduleFile}\n");
            exit(0);
        }

        echo $bold("Jadwal Berikutnya — dievaluasi pada " . $now->format('Y-m-d H:i:s') . "\n\n");
        printf("  %-36s %-18s %-10s %s\n", 'EVENT', 'CRON', 'DUE', 'KETERANGAN');
        echo '  ' . str_repeat('-', 90) . "\n";

        foreach ($events as $event) {
            $due = $event->isDue($now) ? $green('ya') : $yellow('tidak');
            printf(
                "  %-36s %-18s %-19s %s\n",
                $event->getName(),
                $event->cronExpression(),
                $due,
                (string) ($event->getDescription() ?? ''),
            );
        }
        echo "\n";
        exit(0);
    }

    // run
    $results = $scheduler->runDue($now, force: $force);

    if ($results === []) {
        echo $yellow("Tidak ada event yang due pada " . $now->format('Y-m-d H:i') . ".\n");
        exit(0);
    }

    $failed = 0;
    foreach ($results as $result) {
        $event = $result['event'];
        $label = match ($result['status']) {
            'ran' => $green('✔ ran'),
            'skipped' => $yellow('↷ skipped'),
            default => $red('✘ failed'),
        };
        $detail = $result['status'] === 'failed'
            ? (string) $result['error']
            : (is_scalar($result['output']) || $result['output'] === null ? (string) ($result['output'] ?? '') : '');

        echo "  {$label}  {$event->getName()}";
        if ($detail !== '') {
            echo " — {$detail}";
        }
        echo "\n";

        if ($result['status'] === 'failed') {
            $failed++;
        }
    }

    exit($failed > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, $red("\n[ERROR] " . $e->getMessage() . "\n"));
    exit(1);
}
