<?php

declare(strict_types=1);

use App\Database;
use App\Repository\AdminUserRepository;
use App\Service\AdminAuth;

require_once dirname(__DIR__) . '/vendor/autoload.php';

// Creates or updates a standalone /admin account with a securely hashed password (never printed).
// Preferred (reads password from STDIN, hidden in TTY with confirmation, never exposed in process list or shell history):
//   docker compose exec php php bin/create-admin.php admin
//   printf '%s\n' "$PASSWORD" | docker compose exec -T php php bin/create-admin.php admin

if ($argc < 2 || $argc > 3) {
    fwrite(STDERR, "Usage: php bin/create-admin.php <username>   (reads password from STDIN)\n");
    exit(1);
}

$username = AdminAuth::normalizeUsername($argv[1]);

if ($argc === 3) {
    fwrite(STDERR, "Warning: passing a password on the command line exposes it in process lists and shell history. Prefer STDIN.\n");
    $password = $argv[2];
} else {
    $isTty = function_exists('stream_isatty') && @stream_isatty(STDIN);
    $echoDisabled = false;

    if ($isTty) {
        $sttyOutput = [];
        $sttyCode = 1;
        @exec('stty -echo 2>/dev/null', $sttyOutput, $sttyCode);

        if ($sttyCode !== 0) {
            fwrite(STDERR, "Error: could not hide terminal echo (stty -echo failed). Pipe the password via STDIN instead.\n");
            exit(1);
        }

        $echoDisabled = true;

        $restoreEcho = static function () use (&$echoDisabled): void {
            if ($echoDisabled) {
                @exec('stty echo 2>/dev/null');
                $echoDisabled = false;
            }
        };

        register_shutdown_function($restoreEcho);

        if (function_exists('pcntl_signal')) {
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
            }

            $restoreOnSignal = static function () use ($restoreEcho): void {
                $restoreEcho();
                fwrite(STDERR, "\n");
                exit(130);
            };

            if (defined('SIGINT')) {
                pcntl_signal(SIGINT, $restoreOnSignal);
            }

            if (defined('SIGTERM')) {
                pcntl_signal(SIGTERM, $restoreOnSignal);
            }
        }
    }

    $stdinError = null;
    $password = '';

    try {
        if ($isTty) {
            fwrite(STDERR, "Password for '{$username}': ");
        }

        $line = fgets(STDIN);

        if ($line === false) {
            $stdinError = ($isTty ? "\n" : '') . "Error: no password received on STDIN.\n";
        } else {
            $password = rtrim($line, "\r\n");

            if ($isTty) {
                fwrite(STDERR, "\nConfirm password for '{$username}': ");
                $confirmLine = fgets(STDIN);
                fwrite(STDERR, "\n");

                if ($confirmLine === false || rtrim($confirmLine, "\r\n") !== $password) {
                    $stdinError = "Error: passwords do not match.\n";
                }
            }
        }
    } finally {
        if ($echoDisabled) {
            @exec('stty echo 2>/dev/null');
            $echoDisabled = false;
        }
    }

    if ($stdinError !== null) {
        fwrite(STDERR, $stdinError);
        exit(1);
    }
}

$error = AdminAuth::validateNewCredentials($username, $password);

if ($error !== null) {
    fwrite(STDERR, "Error: $error\n");
    exit(1);
}

try {
    $pdo = (new Database())->connect();
    $admin = (new AdminUserRepository($pdo))->upsert($username, AdminAuth::hashPassword($password));
    echo sprintf("Saved admin account '%s' (id=%d, role=%s).\n", $admin->getUsername(), $admin->getId(), $admin->getRole());
} catch (Throwable $exception) {
    fwrite(STDERR, 'Failed to save admin account: ' . strtok($exception->getMessage(), "\n") . "\n");
    exit(1);
}
