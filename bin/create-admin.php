<?php

declare(strict_types=1);

use App\Database;
use App\Repository\AdminUserRepository;
use App\Service\AdminAuth;

require_once dirname(__DIR__) . '/vendor/autoload.php';

// Creates or updates a standalone /admin account with a securely hashed password (never printed).
// Preferred (reads password from STDIN, hidden in TTY, never exposed in process list or shell history):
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

    if ($isTty) {
        fwrite(STDERR, "Password for '{$username}': ");
        @system('stty -echo');
    }

    try {
        $line = fgets(STDIN);
    } finally {
        if ($isTty) {
            @system('stty echo');
            fwrite(STDERR, "\n");
        }
    }

    if ($line === false) {
        fwrite(STDERR, "Error: no password received on STDIN.\n");
        exit(1);
    }

    $password = rtrim($line, "\r\n");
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
