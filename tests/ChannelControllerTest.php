<?php

declare(strict_types=1);

namespace Tests;

use App\Controller\ChannelController;
use App\Model\ChannelRule;

/** What the forms of the panel may change: the rules of a channel, and where a moderator is sent back to. */
final class ChannelControllerTest extends TestCase
{
    private const CATEGORIES = ['racism', 'harassment'];
    private const LEVELS = ['off', 'relaxed', 'balanced', 'strict'];

    public function testEveryCategoryWithAKnownLevelAndActionIsSaved(): void
    {
        $rules = ChannelController::postedRules(7, [
            'racism' => ['level' => 'strict', 'action' => 'timeout'],
            'harassment' => ['level' => 'off', 'action' => 'flag'],
        ], self::CATEGORIES, self::LEVELS);

        $this->assertSame(2, count($rules));
        $this->assertSame(['racism', 'strict', 'timeout'], [$rules[0]->getCategory(), $rules[0]->getLevel(), $rules[0]->getAction()]);
        $this->assertSame(7, $rules[1]->getChannelId());
    }

    public function testActionTheBotDoesNotTakeIsRefused(): void
    {
        // the form is sent by the browser, so any action can be typed into it
        $this->assertSame(null, ChannelController::postedRules(7, [
            'racism' => ['level' => 'strict', 'action' => 'ban'],
            'harassment' => ['level' => 'off', 'action' => ChannelRule::ACTION_FLAG],
        ], self::CATEGORIES, self::LEVELS));
    }

    public function testUnknownLevelIsRefused(): void
    {
        $this->assertSame(null, ChannelController::postedRules(7, [
            'racism' => ['level' => 'harsh', 'action' => 'delete'],
            'harassment' => ['level' => 'off', 'action' => 'flag'],
        ], self::CATEGORIES, self::LEVELS));
    }

    public function testFormWithoutEveryCategoryIsRefused(): void
    {
        // saving only some rules would leave the rest as they were, which the moderator did not see
        $this->assertSame(null, ChannelController::postedRules(7, [
            'racism' => ['level' => 'strict', 'action' => 'delete'],
        ], self::CATEGORIES, self::LEVELS));
        $this->assertSame(null, ChannelController::postedRules(7, [
            'racism' => 'strict',
            'harassment' => ['level' => 'off', 'action' => 'flag'],
        ], self::CATEGORIES, self::LEVELS));
    }

    public function testSafeLogsBackAllowsOnlyLocalLogsUrls(): void
    {
        $this->assertSame('/app/logs', ChannelController::safeLogsBack('/app/logs'));
        $this->assertSame('/app/logs/42', ChannelController::safeLogsBack('/app/logs/42'));
        $this->assertSame('/app/logs?wrong=1&category=profanity&before=99', ChannelController::safeLogsBack('/app/logs?wrong=1&category=profanity&before=99'));
    }

    public function testSafeLogsBackSendsAnythingElseToTheLogs(): void
    {
        // another site, another page of the panel, or a value that would add a header to the redirect
        $this->assertSame('/app/logs', ChannelController::safeLogsBack('https://evil.example/app/logs'));
        $this->assertSame('/app/logs', ChannelController::safeLogsBack('//evil.example/app/logs'));
        $this->assertSame('/app/logs', ChannelController::safeLogsBack('/app/limits'));
        $this->assertSame('/app/logs', ChannelController::safeLogsBack("/app/logs\r\nX-Injected: 1"));
        $this->assertSame('/app/logs', ChannelController::safeLogsBack("/app/logs?wrong=1\x00"));
        $this->assertSame('/app/logs', ChannelController::safeLogsBack('/app/logs?wrong=1 bad'));
        $this->assertSame('/app/logs', ChannelController::safeLogsBack('/app/logs/abc'));
        $this->assertSame('/app/logs', ChannelController::safeLogsBack(null));
    }
}
