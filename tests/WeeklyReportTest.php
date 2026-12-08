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
}
