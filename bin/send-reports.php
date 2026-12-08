<?php

declare(strict_types=1);

use App\Database;
use App\Log;
use App\Mail\SmtpClient;
use App\Mail\WeeklyReport;
use App\Repository\ServerRepository;

require_once dirname(__DIR__) . '/vendor/autoload.php';

// Sends weekly 7-day moderation stats emails to all active servers that opted in via Overview.
// Intended for the cron service (every Monday at 08:00 UTC), or manual testing with:
//   docker compose exec -T php php bin/send-reports.php --dry-run
//   docker compose exec -T php php bin/send-reports.php --force

const SEND_REPORTS_LOCK_KEY = 4_172_027;

$dryRun = in_array('--dry-run', $argv, true);
$force = in_array('--force', $argv, true);

if (trim((string) getenv('SMTP_HOST')) === '') {
    Log::line('Weekly reports skipped: SMTP_HOST is not configured.');
    exit(0);
}

$appUrl = trim((string) getenv('APP_URL'));

if (!WeeklyReport::isValidAppUrl($appUrl)) {
    Log::line('Weekly reports aborted: APP_URL must be a valid http:// or https:// base URL.');
    exit(1);
}

try {
    $smtp = SmtpClient::fromEnvironment();
} catch (Throwable $error) {
    Log::line('Weekly reports aborted due to invalid SMTP configuration: ' . strtok($error->getMessage(), "\n"));
    exit(1);
}

$acquireLock = static fn(PDO $connection): bool => $connection
    ->query('SELECT pg_try_advisory_lock(' . SEND_REPORTS_LOCK_KEY . ')')
    ->fetchColumn() === true;

$pdo = null;
$lockHeld = false;
$sent = 0;
$failed = 0;

try {
    $pdo = (new Database())->connect();

    if (!$dryRun) {
        $lockHeld = $acquireLock($pdo);

        if (!$lockHeld) {
            Log::line('Weekly reports skipped: another send-reports run is already in progress.');
            exit(0);
        }
    }

    $servers = new ServerRepository($pdo);
    $due = $servers->findDueForWeeklyReport(6, $force);

    if ($due === []) {
        Log::line('Weekly reports: no servers due.');
    }

    foreach ($due as $server) {
        try {
            try {
                $stats = WeeklyReport::collect($pdo, $server['platform'], $server['platformServerId'], $server['name']);
            } catch (PDOException) {
                // Reconnect once if the database connection dropped during a long SMTP batch
                $pdo = (new Database())->connect();
                $servers = new ServerRepository($pdo);

                if (!$dryRun) {
                    $lockHeld = $acquireLock($pdo);

                    if (!$lockHeld) {
                        Log::line('Weekly reports aborted after DB reconnect: another send-reports run acquired the lock.');
                        $failed++;
                        break;
                    }
                }

                $stats = WeeklyReport::collect($pdo, $server['platform'], $server['platformServerId'], $server['name']);
            }

            $email = WeeklyReport::render($stats, $server['language'], $appUrl);

            if ($dryRun) {
                Log::line(sprintf(
                    'Dry run: would send %s weekly report for %s:%s (checked=%d, acted=%d, failed=%d)',
                    $server['language'],
                    $server['platform'],
                    $server['platformServerId'],
                    $stats['checked'],
                    $stats['acted'],
                    $stats['failed'],
                ));
                $sent++;
                continue;
            }

            $smtp->send($server['email'], $email['subject'], $email['text'], $email['html']);

            $lostLockAfterSend = false;

            try {
                $servers->markReportSent($server['platform'], $server['platformServerId']);
            } catch (PDOException) {
                // Reconnect once so a DB idle timeout during SMTP I/O does not leave report_sent_at stale
                $pdo = (new Database())->connect();
                $servers = new ServerRepository($pdo);
                $lockHeld = $acquireLock($pdo);
                $lostLockAfterSend = !$lockHeld;
                $servers->markReportSent($server['platform'], $server['platformServerId']);
            }

            Log::line(sprintf(
                'Weekly report sent for %s:%s (checked=%d, acted=%d, failed=%d)',
                $server['platform'],
                $server['platformServerId'],
                $stats['checked'],
                $stats['acted'],
                $stats['failed'],
            ));
            $sent++;

            if ($lostLockAfterSend) {
                Log::line('Weekly reports stopping after DB reconnect: another send-reports run acquired the lock.');
                break;
            }
        } catch (Throwable $error) {
            $failed++;
            Log::line(sprintf(
                'Weekly report failed for %s:%s: %s',
                $server['platform'],
                $server['platformServerId'],
                strtok($error->getMessage(), "\n"),
            ));
        }
    }
} catch (Throwable $error) {
    Log::line('Weekly reports failed to load servers: ' . strtok($error->getMessage(), "\n"));
    exit(1);
} finally {
    if ($lockHeld && $pdo instanceof PDO) {
        try {
            $pdo->query('SELECT pg_advisory_unlock(' . SEND_REPORTS_LOCK_KEY . ')');
        } catch (Throwable) {
        }
    }
}

Log::line(sprintf('Weekly reports finished: %d sent, %d failed%s', $sent, $failed, $dryRun ? ' (dry run)' : ''));
exit($failed > 0 ? 1 : 0);
