<?php

declare(strict_types=1);

namespace Tests;

use App\Mail\WeeklyReport;

/** Weekly stats email rendering in English and Polish, XSS escaping and subject sanitization. */
final class WeeklyReportTest extends TestCase
{
    private const SAMPLE_STATS = [
        'platform' => 'discord',
        'platformName' => 'Discord',
        'serverName' => 'Test Guild <script>',
        'days' => 7,
        'periodStart' => '2026-12-01',
        'periodEnd' => '2026-12-07',
        'checked' => 124,
        'acted' => 5,
        'failed' => 1,
        'categories' => ['racism' => 1, 'harassment' => 2, 'profanity' => 2],
        'channels' => [
            ['name' => 'general', 'status' => 'active', 'checked' => 124, 'acted' => 5],
        ],
    ];

    public function testEnglishReportContainsStatsAndEscapesHtml(): void
    {
        $email = WeeklyReport::render(self::SAMPLE_STATS, 'en', 'http://localhost:8080', 'ChatWarden');

        $this->assertSame('[ChatWarden] Weekly moderation summary — Test Guild <script>', $email['subject']);
        $this->assertSame(true, str_contains($email['text'], 'Messages checked: 124'));
        $this->assertSame(true, str_contains($email['text'], 'Moderation actions: 5'));
        $this->assertSame(true, str_contains($email['text'], 'Failed actions: 1'));
        $this->assertSame(true, str_contains($email['text'], '#general'));
        $this->assertSame(true, str_contains($email['text'], 'http://localhost:8080/app'));

        // HTML must escape server name and never include raw <script>
        $this->assertSame(false, str_contains($email['html'], '<script>'));
        $this->assertSame(true, str_contains($email['html'], 'Test Guild &lt;script&gt;'));
        $this->assertSame(true, str_contains($email['html'], 'lang="en"'));
    }

    public function testPolishReportUsesPolishCopyAndTwitchPlatformTerminology(): void
    {
        $twitchStats = array_merge(self::SAMPLE_STATS, [
            'platform' => 'twitch',
            'platformName' => 'Twitch',
            'serverName' => "StreamerOne\r\nInjected",
            'channels' => [['name' => 'StreamerOne', 'status' => 'active', 'checked' => 50, 'acted' => 2]],
        ]);

        $email = WeeklyReport::render($twitchStats, 'pl', 'https://chatwarden.example', 'ChatWarden');

        // newlines stripped from subject so header injection is impossible
        $this->assertSame(false, str_contains($email['subject'], "\n"));
        $this->assertSame(true, str_contains($email['subject'], 'Podsumowanie tygodnia'));
        $this->assertSame(true, str_contains($email['text'], 'Sprawdzone wiadomości: 124'));
        $this->assertSame(true, str_contains($email['text'], 'dla tego kanału'));
        $this->assertSame(false, str_contains($email['text'], '#StreamerOne'));
        $this->assertSame(true, str_contains($email['html'], 'lang="pl"'));
    }

    public function testVerificationEmailUsesNeutralSubjectAndIncludesTokenLink(): void
    {
        $tokenEn = str_repeat('a', 64);
        $en = WeeklyReport::renderVerification('en', 'https://chatwarden.example/', $tokenEn, 'ChatWarden');
        $this->assertSame('[ChatWarden] Confirm your email for weekly summaries', $en['subject']);
        $this->assertSame(true, str_contains($en['text'], 'https://chatwarden.example/report/verify?token=' . $tokenEn));
        $this->assertSame(true, str_contains($en['html'], 'https://chatwarden.example/report/verify?token=' . $tokenEn));
        $this->assertSame(true, str_contains($en['html'], 'lang="en"'));

        $tokenPl = str_repeat('b', 64);
        $pl = WeeklyReport::renderVerification('pl', 'https://chatwarden.example', $tokenPl, 'ChatWarden');
        $this->assertSame('[ChatWarden] Potwierdź adres e-mail do cotygodniowych podsumowań', $pl['subject']);
        $this->assertSame(true, str_contains($pl['text'], 'https://chatwarden.example/report/verify?token=' . $tokenPl));
        $this->assertSame(true, str_contains($pl['html'], 'lang="pl"'));
    }

    public function testInvalidAppUrlIsRejectedWhenRenderingEmails(): void
    {
        $this->assertSame(true, WeeklyReport::isValidAppUrl('http://localhost:8080'));
        $this->assertSame(true, WeeklyReport::isValidAppUrl('https://chatwarden.example/'));
        $this->assertSame(false, WeeklyReport::isValidAppUrl(''));
        $this->assertSame(false, WeeklyReport::isValidAppUrl('/relative'));
        $this->assertSame(false, WeeklyReport::isValidAppUrl('javascript:alert(1)'));
        $this->assertSame(false, WeeklyReport::isValidAppUrl('https://user:pass@chatwarden.example'));
        $this->assertSame(false, WeeklyReport::isValidAppUrl('https://chatwarden.example/subpath'));

        $this->assertThrows(\RuntimeException::class, fn() => WeeklyReport::render(self::SAMPLE_STATS, 'en', '', 'ChatWarden'));
        $this->assertThrows(\RuntimeException::class, fn() => WeeklyReport::renderVerification('en', 'javascript:alert(1)', str_repeat('a', 64)));
    }
}
