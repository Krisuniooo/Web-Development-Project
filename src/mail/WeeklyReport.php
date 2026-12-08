<?php

declare(strict_types=1);

namespace App\Mail;

use App\Config;
use App\Lang;
use App\Model\Channel;
use App\Repository\ChannelRepository;
use App\Repository\ModerationEventRepository;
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
     * Reads aggregate 7-day statistics for a server from PostgreSQL, reusing the same queries as Overview.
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
        $channelRepo = new ChannelRepository($pdo);
        $channels = $channelRepo->findForServer($platform, $serverId);
        $checks = $channelRepo->countChecksByChannel($platform, $serverId, $days);
        $summary = (new ModerationEventRepository($pdo))->summarize($platform, $serverId, $days);

        $categories = [];

        foreach (array_keys(Config::load('channel-defaults')['rules']) as $category) {
            $categories[$category] = $summary['byCategory'][$category] ?? 0;
        }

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
            'checked' => array_sum($checks),
            'acted' => $summary['acted'],
            'failed' => $summary['failed'],
            'categories' => $categories,
            'channels' => array_map(
                static fn(Channel $channel): array => [
                    'name' => $channel->getName(),
                    'status' => $channel->getStatus(),
                    'checked' => $checks[$channel->getId()] ?? 0,
                    'acted' => $summary['actedByChannel'][$channel->getId()] ?? 0,
                ],
                $channels,
            ),
        ];
    }

    /**
     * Renders the localized subject, plain-text body, and styled HTML body for a weekly stats summary.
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
        $period = $stats['periodStart'] . ' - ' . $stats['periodEnd'];

        $subject = sprintf($lang->text('report.email.subject'), $appName, $cleanServerName);

        // --- Plain-text version ---
        $textLines = [
            sprintf($lang->text('report.email.heading'), $cleanServerName),
            sprintf($lang->text('report.email.period'), $stats['platformName'], $period),
            '',
            $lang->text('overview.checked') . ': ' . $stats['checked'],
            $lang->text('overview.acted') . ': ' . $stats['acted'],
            $lang->text('overview.failed') . ': ' . $stats['failed'],
            '',
            $lang->text('overview.rules') . ':',
        ];

        foreach ($stats['categories'] as $category => $count) {
            $textLines[] = '  - ' . $lang->text('category.' . $category) . ': ' . $count;
        }

        $textLines[] = '';
        $textLines[] = $lang->text('overview.channels') . ':';

        if ($stats['channels'] === []) {
            $textLines[] = '  ' . $lang->text('report.email.no_channels');
        } else {
            foreach ($stats['channels'] as $channel) {
                $prefix = $stats['platform'] === 'discord' ? '#' : '';
                $textLines[] = sprintf(
                    '  - %s%s (%s): %s',
                    $prefix,
                    $channel['name'],
                    $lang->text('channels.status.' . $channel['status']),
                    sprintf($lang->text('overview.channel_counts'), $channel['checked'], $channel['acted']),
                );
            }
        }

        $textLines[] = '';
        $textLines[] = $lang->text('report.email.open_panel') . ': ' . $panelUrl;
        $textLines[] = $lang->text('report.email.footer');

        // --- HTML version (inline CSS for maximum email-client compatibility) ---
        $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $categoryRows = '';

        foreach ($stats['categories'] as $category => $count) {
            $categoryRows .= sprintf(
                '<tr><td style="padding:8px 0;border-bottom:1px solid #2A3056;color:#C3C7DE;">%s</td>'
                . '<td style="padding:8px 0;border-bottom:1px solid #2A3056;text-align:right;font-weight:700;color:#E7E9F5;">%d</td></tr>',
                $e($lang->text('category.' . $category)),
                $count,
            );
        }

        $channelRows = '';

        if ($stats['channels'] === []) {
            $channelRows = sprintf(
                '<p style="margin:8px 0 0;color:#9097B8;font-size:14px;">%s</p>',
                $e($lang->text('report.email.no_channels')),
            );
        } else {
            $prefix = $stats['platform'] === 'discord' ? '#' : '';
            $items = '';

            foreach ($stats['channels'] as $channel) {
                $items .= sprintf(
                    '<tr><td style="padding:8px 0;border-bottom:1px solid #2A3056;color:#E7E9F5;font-weight:600;">%s%s'
                    . ' <span style="color:#9097B8;font-weight:400;font-size:12px;">(%s)</span></td>'
                    . '<td style="padding:8px 0;border-bottom:1px solid #2A3056;text-align:right;color:#C3C7DE;font-size:13px;">%s</td></tr>',
                    $prefix,
                    $e($channel['name']),
                    $e($lang->text('channels.status.' . $channel['status'])),
                    $e(sprintf($lang->text('overview.channel_counts'), $channel['checked'], $channel['acted'])),
                );
            }

            $channelRows = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin-top:8px;">'
                . $items . '</table>';
        }

        $failedColor = $stats['failed'] > 0 ? '#FF5D78' : '#E7E9F5';
        $html = <<<HTML
<!DOCTYPE html>
<html lang="{$e($lang->code())}">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>{$e($subject)}</title>
</head>
<body style="margin:0;padding:24px 12px;background-color:#0D0F1C;color:#E7E9F5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;background-color:#151930;border:1px solid #2A3056;border-radius:14px;overflow:hidden;">
    <tr>
      <td style="padding:24px 24px 16px;border-bottom:1px solid #2A3056;">
        <div style="font-size:12px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#8F9CFF;">{$e($appName)}</div>
        <h1 style="margin:6px 0 4px;font-size:22px;line-height:1.25;color:#E7E9F5;">{$e(sprintf($lang->text('report.email.heading'), $cleanServerName))}</h1>
        <p style="margin:0;font-size:13px;color:#9097B8;">{$e(sprintf($lang->text('report.email.period'), $stats['platformName'], $period))}</p>
      </td>
    </tr>
    <tr>
      <td style="padding:20px 24px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:separate;border-spacing:8px 0;margin:0 -8px;">
          <tr>
            <td width="33%" style="background-color:#1C2140;border:1px solid #2A3056;border-radius:10px;padding:12px;text-align:center;">
              <div style="font-size:22px;font-weight:800;color:#E7E9F5;">{$stats['checked']}</div>
              <div style="margin-top:4px;font-size:12px;color:#9097B8;">{$e($lang->text('overview.checked'))}</div>
            </td>
            <td width="33%" style="background-color:#1C2140;border:1px solid #2A3056;border-radius:10px;padding:12px;text-align:center;">
              <div style="font-size:22px;font-weight:800;color:#8F9CFF;">{$stats['acted']}</div>
              <div style="margin-top:4px;font-size:12px;color:#9097B8;">{$e($lang->text('overview.acted'))}</div>
            </td>
            <td width="33%" style="background-color:#1C2140;border:1px solid #2A3056;border-radius:10px;padding:12px;text-align:center;">
              <div style="font-size:22px;font-weight:800;color:{$failedColor};">{$stats['failed']}</div>
              <div style="margin-top:4px;font-size:12px;color:#9097B8;">{$e($lang->text('overview.failed'))}</div>
            </td>
          </tr>
        </table>

        <h2 style="margin:24px 0 8px;font-size:15px;color:#E7E9F5;">{$e($lang->text('overview.rules'))}</h2>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
          {$categoryRows}
        </table>

        <h2 style="margin:24px 0 0;font-size:15px;color:#E7E9F5;">{$e($lang->text('overview.channels'))}</h2>
        {$channelRows}

        <div style="margin-top:24px;text-align:center;">
          <a href="{$e($panelUrl)}" style="display:inline-block;padding:10px 22px;background-color:#8F9CFF;color:#0D0F1C;font-weight:700;font-size:14px;text-decoration:none;border-radius:999px;">{$e($lang->text('report.email.open_panel'))}</a>
        </div>
      </td>
    </tr>
    <tr>
      <td style="padding:16px 24px;border-top:1px solid #2A3056;font-size:12px;color:#9097B8;line-height:1.5;">
        {$e($lang->text('report.email.footer'))}
      </td>
    </tr>
  </table>
</body>
</html>
HTML;

        return [
            'subject' => $subject,
            'text' => implode("\n", $textLines) . "\n",
            'html' => $html,
        ];
    }

    /**
     * Renders a neutral ownership-confirmation email for a new weekly-report recipient address.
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
        $heading = $lang->text('report.verify_email.heading');
        $body = sprintf($lang->text('report.verify_email.body'), $appName);
        $cta = $lang->text('report.verify_email.cta');
        $ignore = $lang->text('report.verify_email.ignore');

        $text = implode("\n", [
            $heading,
            '',
            $body,
            '',
            $cta . ': ' . $verifyUrl,
            '',
            $ignore,
        ]) . "\n";

        $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $html = <<<HTML
<!DOCTYPE html>
<html lang="{$e($lang->code())}">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>{$e($subject)}</title>
</head>
<body style="margin:0;padding:24px 12px;background-color:#0D0F1C;color:#E7E9F5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;margin:0 auto;background-color:#151930;border:1px solid #2A3056;border-radius:14px;overflow:hidden;">
    <tr>
      <td style="padding:24px;">
        <div style="font-size:12px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#8F9CFF;">{$e($appName)}</div>
        <h1 style="margin:8px 0 12px;font-size:20px;line-height:1.3;color:#E7E9F5;">{$e($heading)}</h1>
        <p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:#C3C7DE;">{$e($body)}</p>
        <div style="text-align:center;margin:20px 0;">
          <a href="{$e($verifyUrl)}" style="display:inline-block;padding:10px 22px;background-color:#8F9CFF;color:#0D0F1C;font-weight:700;font-size:14px;text-decoration:none;border-radius:999px;">{$e($cta)}</a>
        </div>
        <p style="margin:20px 0 0;font-size:12px;line-height:1.5;color:#9097B8;">{$e($ignore)}</p>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;

        return [
            'subject' => $subject,
            'text' => $text,
            'html' => $html,
        ];
    }
}
