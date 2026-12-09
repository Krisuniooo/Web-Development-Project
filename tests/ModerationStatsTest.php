<?php

declare(strict_types=1);

namespace Tests;

use App\Model\Channel;
use App\Service\ModerationStats;

/** The counts the overview of the panel and the weekly report email both show. */
final class ModerationStatsTest extends TestCase
{
    private const SUMMARY = [
        'acted' => 6,
        'failed' => 1,
        'actedByChannel' => [10 => 4, 11 => 2],
        // a rule no longer in config/channel-defaults.php still has old events
        'byCategory' => ['harassment' => 4, 'profanity' => 2, 'retired' => 3],
    ];

    public function testCountsEachChannelAndEveryRuleEvenOneNobodyBroke(): void
    {
        $general = new Channel(10, 1, '900', 'general', 'basal-mini', 'en', 'active');
        $memes = new Channel(11, 2, '901', 'memes', 'basal-pico', 'en', 'paused');

        $stats = ModerationStats::combine([$general, $memes], [10 => 120, 11 => 4], self::SUMMARY, ['racism', 'harassment', 'profanity']);

        $this->assertSame(124, $stats['checked']);
        $this->assertSame(6, $stats['acted']);
        $this->assertSame(1, $stats['failed']);
        $this->assertSame([
            ['channel' => $general, 'checked' => 120, 'acted' => 4],
            ['channel' => $memes, 'checked' => 4, 'acted' => 2],
        ], $stats['channels']);
        // in the order of the rules, with 0 for one nobody broke and nothing for a rule that is gone
        $this->assertSame(['racism' => 0, 'harassment' => 4, 'profanity' => 2], $stats['categories']);
    }

    public function testChannelWithoutChecksOrActionsShowsZeros(): void
    {
        $quiet = new Channel(12, 1, '902', 'quiet', 'basal-mini', 'pl', 'active');

        $stats = ModerationStats::combine([$quiet], [], ['acted' => 0, 'failed' => 0, 'actedByChannel' => [], 'byCategory' => []], ['racism']);

        $this->assertSame(0, $stats['checked']);
        $this->assertSame([['channel' => $quiet, 'checked' => 0, 'acted' => 0]], $stats['channels']);
        $this->assertSame(['racism' => 0], $stats['categories']);
    }

    public function testServerWithoutChannelsHasNoChannelRows(): void
    {
        $stats = ModerationStats::combine([], [], ['acted' => 0, 'failed' => 0, 'actedByChannel' => [], 'byCategory' => []], ['racism', 'spam']);

        $this->assertSame([], $stats['channels']);
        $this->assertSame(['racism' => 0, 'spam' => 0], $stats['categories']);
    }
}
