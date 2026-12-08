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

$dryRun = in_array('--dry-run', $argv, true);
$force = in_array('--force', $argv, true);

if (!SmtpClient::isConfigured()) {
    Log::line('Weekly reports skipped: SMTP_HOST is not configured.');
    exit(0);
}

try {
    $pdo = (new Database())->connect();
    $servers = new ServerRepository($pdo);
    $due = $servers->findDueForWeeklyReport(6, $force);
} catch (Throwable $error) {
    Log::line('Weekly reports failed to load servers: ' . strtok($error->getMessage(), "\n"));
    exit(1);
}

if ($due === []) {
    Log::line('Weekly reports: no servers due.');
    exit(0);
}

$smtp = SmtpClient::fromEnvironment();
$appUrl = (string) getenv('APP_URL');
$sent = 0;
$failed = 0;

foreach ($due as $server) {
    try {
        $stats = WeeklyReport::collect($pdo, $server['platform'], $server['platformServerId'], $server['name']);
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
        $servers->markReportSent($server['platform'], $server['platformServerId']);
        Log::line(sprintf(
            'Weekly report sent for %s:%s (checked=%d, acted=%d, failed=%d)',
            $server['platform'],
            $server['platformServerId'],
            $stats['checked'],
            $stats['acted'],
            $stats['failed'],
        ));
        $sent++;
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

Log::line(sprintf('Weekly reports finished: %d sent, %d failed%s', $sent, $failed, $dryRun ? ' (dry run)' : ''));
exit($failed > 0 ? 1 : 0);
