<?php

declare(strict_types=1);

use App\Config;
use App\Database;
use App\Discord\DiscordBotClient;
use App\Mail\SmtpClient;
use App\Migrator;
use App\Moderation\MessageClassifier;
use App\Repository\BotAccountRepository;
use App\Repository\ServiceStatusRepository;
use App\Secrets;
use App\SettingsCheck;
use App\Twitch\TwitchClient;

require_once dirname(__DIR__) . '/vendor/autoload.php';

// Checks environment settings, Postgres + pending migrations, basal-serve models, and platform bot status.
// Pass --offline to run only static .env checks without touching the database or network.
//
// Examples:
//   docker compose exec -T php php bin/doctor.php
//   docker compose exec -T php php bin/doctor.php --offline

$offline = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--offline') {
        $offline = true;
    } else {
        fwrite(STDERR, "Usage: php bin/doctor.php [--offline]\n");
        exit(1);
    }
}

$failures = 0;
$warnings = 0;

$print = static function (string $status, string $name, string $message) use (&$failures, &$warnings): void {
    $badge = match ($status) {
        SettingsCheck::STATUS_OK => '[OK]  ',
        SettingsCheck::STATUS_WARN => '[WARN]',
        default => '[FAIL]',
    };

    if ($status === SettingsCheck::STATUS_FAIL) {
        $failures++;
    } elseif ($status === SettingsCheck::STATUS_WARN) {
        $warnings++;
    }

    printf("%s %-18s %s\n", $badge, $name, $message);
};

echo "== Environment ==\n";
$env = SettingsCheck::readEnvironment();

foreach (SettingsCheck::check($env) as $item) {
    $print($item['status'], $item['name'], $item['message']);
}

if (!$offline) {
    echo "\n== Database ==\n";
    $pdo = null;

    try {
        $pdo = (new Database())->connect();
        $print(SettingsCheck::STATUS_OK, 'PostgreSQL', 'Connected');

        $migrator = new Migrator($pdo, dirname(__DIR__) . '/database/migrations');
        $pending = $migrator->pendingMigrations();

        if ($pending === []) {
            $print(SettingsCheck::STATUS_OK, 'Migrations', 'Up to date');
        } else {
            $print(SettingsCheck::STATUS_FAIL, 'Migrations', 'Pending: ' . implode(', ', $pending) . ' (run php bin/migrate.php)');
        }
    } catch (Throwable $error) {
        $print(SettingsCheck::STATUS_FAIL, 'PostgreSQL', strtok($error->getMessage(), "\n") ?: 'Connection failed');
    }

    echo "\n== Email / SMTP ==\n";

    if (trim((string) ($env['SMTP_HOST'] ?? '')) === '') {
        $print(SettingsCheck::STATUS_OK, 'SMTP', 'Disabled (SMTP_HOST is empty)');
    } else {
        try {
            $smtp = SmtpClient::fromEnvironment();
            $reachable = $smtp->isReachable(3);
            $print(
                $reachable ? SettingsCheck::STATUS_OK : SettingsCheck::STATUS_WARN,
                'SMTP',
                $reachable
                    ? 'Reachable at ' . $smtp->endpoint() . ' (handshake ok)'
                    : 'Not reachable at ' . $smtp->endpoint() . ' (SMTP server down or TLS handshake failed; weekly summaries paused)',
            );
        } catch (Throwable $error) {
            $print(SettingsCheck::STATUS_FAIL, 'SMTP', strtok($error->getMessage(), "\n") ?: 'Invalid SMTP configuration');
        }
    }

    echo "\n== Models ==\n";

    foreach (array_keys(Config::load('moderation')) as $slug) {
        try {
            $ready = (new MessageClassifier($slug))->isReady();
            $print(
                $ready ? SettingsCheck::STATUS_OK : SettingsCheck::STATUS_FAIL,
                $slug,
                $ready ? 'Ready (/health ok)' : 'Not answering (container starting or down)',
            );
        } catch (Throwable $error) {
            $print(SettingsCheck::STATUS_FAIL, $slug, strtok($error->getMessage(), "\n") ?: 'Check failed');
        }
    }

    echo "\n== Platforms ==\n";
    $statusRepo = $pdo === null ? null : new ServiceStatusRepository($pdo);

    if (trim((string) ($env['DISCORD_BOT_TOKEN'] ?? '')) !== '') {
        try {
            $bot = DiscordBotClient::fromEnvironment()->fetchBotUser();
            $print(SettingsCheck::STATUS_OK, 'Discord API', 'Authenticated as ' . $bot['username'] . ' (ID ' . $bot['id'] . ')');
        } catch (Throwable $error) {
            $print(SettingsCheck::STATUS_FAIL, 'Discord API', strtok($error->getMessage(), "\n") ?: 'Request failed');
        }

        if ($statusRepo !== null) {
            $alive = $statusRepo->isAlive(ServiceStatusRepository::bot('discord'));
            $print(
                $alive ? SettingsCheck::STATUS_OK : SettingsCheck::STATUS_WARN,
                'Discord bot',
                $alive ? 'Heartbeat recent (connected)' : 'No recent heartbeat (discord-bot container may be stopped)',
            );
        } else {
            $print(SettingsCheck::STATUS_WARN, 'Discord bot', 'Skipped (database unavailable)');
        }
    } else {
        $print(SettingsCheck::STATUS_WARN, 'Discord API', 'Skipped (DISCORD_BOT_TOKEN is empty)');
    }

    if (!TwitchClient::isConfigured()) {
        $print(SettingsCheck::STATUS_OK, 'Twitch bot', 'Skipped (Twitch is disabled)');
    } elseif ($pdo === null) {
        $print(SettingsCheck::STATUS_WARN, 'Twitch bot', 'Skipped (database unavailable)');
    } else {
        $account = (new BotAccountRepository($pdo))->find('twitch');

        if ($account === null) {
            $print(SettingsCheck::STATUS_WARN, 'Twitch bot', 'Not authorized yet (open ' . trim((string) ($env['APP_URL'] ?? '')) . '/auth/twitch/bot)');
        } else {
            try {
                Secrets::fromEnvironment()->open($account['refreshToken']);
                $print(SettingsCheck::STATUS_OK, 'Twitch bot token', 'Stored for ' . $account['name'] . ' and readable with APP_KEY');
            } catch (Throwable $error) {
                $print(SettingsCheck::STATUS_FAIL, 'Twitch bot token', strtok($error->getMessage(), "\n") ?: 'Could not decrypt token');
            }

            $alive = $statusRepo->isAlive(ServiceStatusRepository::bot('twitch'));
            $print(
                $alive ? SettingsCheck::STATUS_OK : SettingsCheck::STATUS_WARN,
                'Twitch bot',
                $alive ? 'Heartbeat recent (connected)' : 'No recent heartbeat (twitch-bot container may be stopped)',
            );
        }
    }
}

echo "\n";
printf("Summary: %d failure(s), %d warning(s)\n", $failures, $warnings);
exit($failures > 0 ? 1 : 0);
