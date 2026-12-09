<?php

declare(strict_types=1);

namespace App\Mail;

use App\Config;
use App\Lang;
use App\Service\ModerationStats;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

/**
 * Collects 7-day moderation statistics for one server and renders a localized (EN/PL) plain-text + HTML digest email.
 * Never reads or includes raw chat message text or author identities.
 */
final class WeeklyReport
{
    public const PERIOD_DAYS = 7;

    /** Checks that APP_URL is an absolute http:// or https:// origin with no credentials, subpath, query, or fragment. */
    public static function isValidAppUrl(string $appUrl): bool
    {
        $url = trim($appUrl);

        if ($url === '' || preg_match('/[\r\n\0\s]/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);

        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        $path = (string) ($parts['path'] ?? '');

        return in_array($scheme, ['http', 'https'], true)
            && $host !== ''
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['query'])
            && !isset($parts['fragment'])
            && ($path === '' || $path === '/');
    }

    /**
     * The numbers of one server for the report, counted by ModerationStats as the overview of the panel counts them.
     *
     * @return array{
     *     platform: string,
     *     platformName: string,
     *     serverName: string,
     *     days: int,
     *     periodStart: string,
     *     periodEnd: string,
     *     checked: int,
     *     acted: int,
     *     failed: int,
     *     categories: array<string, int>,
     *     channels: list<array{name: string, status: string, checked: int, acted: int}>,
     * }
     */
    public static function collect(PDO $pdo, string $platform, string $serverId, string $serverName, int $days = self::PERIOD_DAYS): array
    {
        $counts = (new ModerationStats($pdo))->forServer($platform, $serverId, $days);
        $platformNames = array_column(Config::load('platforms'), 'name', 'slug');
        $end = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $start = $end->modify('-' . ($days - 1) . ' days');

        return [
            'platform' => $platform,
            'platformName' => $platformNames[$platform] ?? ucfirst($platform),
            'serverName' => $serverName,
            'days' => $days,
            'periodStart' => $start->format('Y-m-d'),
            'periodEnd' => $end->format('Y-m-d'),
            'checked' => $counts['checked'],
            'acted' => $counts['acted'],
            'failed' => $counts['failed'],
            'categories' => $counts['categories'],
            'channels' => array_map(
                static fn(array $row): array => [
                    'name' => $row['channel']->getName(),
                    'status' => $row['channel']->getStatus(),
                    'checked' => $row['checked'],
                    'acted' => $row['acted'],
                ],
                $counts['channels'],
            ),
        ];
    }

    /**
     * Renders the localized subject, plain-text body, and HTML body (public/views/mail/weekly-report.html.php)
     * for a weekly stats summary.
     *
     * @param array{
     *     platform: string,
     *     platformName: string,
     *     serverName: string,
     *     days: int,
     *     periodStart: string,
     *     periodEnd: string,
     *     checked: int,
     *     acted: int,
     *     failed: int,
     *     categories: array<string, int>,
     *     channels: list<array{name: string, status: string, checked: int, acted: int}>,
     * } $stats
     * @return array{subject: string, text: string, html: string}
     */
    public static function render(array $stats, string $language, string $appUrl, ?string $appName = null): array
    {
        $cleanAppUrl = trim($appUrl);

        if (!self::isValidAppUrl($cleanAppUrl)) {
            throw new RuntimeException('APP_URL must be a valid http:// or https:// base URL');
        }

        $lang = Lang::forCode($language);
        $lang->usePlatform($stats['platform']);
        $appName ??= (string) (Config::load('app')['name'] ?? 'ChatWarden');
        $panelUrl = rtrim($cleanAppUrl, '/') . '/app';
        // sanitize newlines from server names before placing them in the Subject header
        $cleanServerName = trim((string) preg_replace('/[\r\n\0]+/', ' ', $stats['serverName']));

        // the texts both versions show, in the email's language
        $subject = sprintf($lang->text('report.email.subject'), $appName, $cleanServerName);
        $heading = sprintf($lang->text('report.email.heading'), $cleanServerName);
        $period = sprintf($lang->text('report.email.period'), $stats['platformName'], $stats['periodStart'] . ' - ' . $stats['periodEnd']);
        $categories = [];

        foreach ($stats['categories'] as $category => $count) {
            $categories[] = ['name' => $lang->text('category.' . $category), 'count' => $count];
        }

        // a channel on Discord is named with # before it, as Discord shows it
        $prefix = $stats['platform'] === 'discord' ? '#' : '';
        $channels = array_map(static fn(array $channel): array => [
            'name' => $prefix . $channel['name'],
            'status' => $lang->text('channels.status.' . $channel['status']),
            'counts' => sprintf($lang->text('overview.channel_counts'), $channel['checked'], $channel['acted']),
        ], $stats['channels']);

        $textLines = [
            $heading,
            $period,
            '',
            $lang->text('overview.checked') . ': ' . $stats['checked'],
            $lang->text('overview.acted') . ': ' . $stats['acted'],
            $lang->text('overview.failed') . ': ' . $stats['failed'],
            '',
            $lang->text('overview.rules') . ':',
        ];

        foreach ($categories as $category) {
            $textLines[] = '  - ' . $category['name'] . ': ' . $category['count'];
        }

        $textLines[] = '';
        $textLines[] = $lang->text('overview.channels') . ':';

        if ($channels === []) {
            $textLines[] = '  ' . $lang->text('report.email.no_channels');
        }

        foreach ($channels as $channel) {
            $textLines[] = sprintf('  - %s (%s): %s', $channel['name'], $channel['status'], $channel['counts']);
        }

        $textLines[] = '';
        $textLines[] = $lang->text('report.email.open_panel') . ': ' . $panelUrl;
        $textLines[] = $lang->text('report.email.footer');

        return [
            'subject' => $subject,
            'text' => implode("\n", $textLines) . "\n",
            'html' => self::view('weekly-report', $lang, [
                'subject' => $subject,
                'appName' => $appName,
                'heading' => $heading,
                'period' => $period,
                'panelUrl' => $panelUrl,
                'totals' => ['checked' => $stats['checked'], 'acted' => $stats['acted'], 'failed' => $stats['failed']],
                'categories' => $categories,
                'channels' => $channels,
            ]),
        ];
    }

    /**
     * Renders a neutral ownership-confirmation email for a new weekly-report recipient address, with its HTML body
     * from public/views/mail/verify-email.html.php.
     * Deliberately omits user-controlled server names from the Subject header to prevent spam abuse.
     *
     * @return array{subject: string, text: string, html: string}
     */
    public static function renderVerification(string $language, string $appUrl, string $token, ?string $appName = null): array
    {
        $cleanAppUrl = trim($appUrl);

        if (!self::isValidAppUrl($cleanAppUrl)) {
            throw new RuntimeException('APP_URL must be a valid http:// or https:// base URL');
        }

        $lang = Lang::forCode($language);
        $appName ??= (string) (Config::load('app')['name'] ?? 'ChatWarden');
        $verifyUrl = rtrim($cleanAppUrl, '/') . '/report/verify?token=' . urlencode($token);
        $subject = sprintf($lang->text('report.verify_email.subject'), $appName);
        $body = sprintf($lang->text('report.verify_email.body'), $appName);

        $text = implode("\n", [
            $lang->text('report.verify_email.heading'),
            '',
            $body,
            '',
            $lang->text('report.verify_email.cta') . ': ' . $verifyUrl,
            '',
            $lang->text('report.verify_email.ignore'),
        ]) . "\n";

        return [
            'subject' => $subject,
            'text' => $text,
            'html' => self::view('verify-email', $lang, [
                'subject' => $subject,
                'appName' => $appName,
                'body' => $body,
                'verifyUrl' => $verifyUrl,
            ]),
        ];
    }

    /**
     * The HTML of an email from public/views/mail/. Like the views of the panel, it gets $e for any value and $t for
     * a text in the email's language, both safe in HTML, and $language for its lang attribute.
     *
     * @param array<string, mixed> $variables
     */
    private static function view(string $template, Lang $lang, array $variables): string
    {
        $e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $t = $lang->html(...);
        $language = $lang->code();
        extract($variables, EXTR_SKIP);

        ob_start();

        try {
            require dirname(__DIR__, 2) . '/public/views/mail/' . $template . '.html.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}
