<?php

declare(strict_types=1);

namespace Tests;

use App\Database;
use App\Discord\DiscordBotClient;
use App\Model\ChannelRule;
use App\Moderation\Moderator;
use App\Secrets;
use App\Twitch\BotToken;
use App\Twitch\TwitchBotClient;
use App\Twitch\TwitchClient;
use ReflectionClass;
use RuntimeException;

/** Pure logic of moderation action selection and timeout request builders on Discord and Twitch. */
final class ModeratorTest extends TestCase
{
    public function testStrongestBrokenActionWinsRegardlessOfOrderOrLowerScore(): void
    {
        $rules = [
            'profanity' => ['level' => 'strict', 'action' => ChannelRule::ACTION_FLAG],
            'harassment' => ['level' => 'balanced', 'action' => ChannelRule::ACTION_DELETE],
            'racism' => ['level' => 'relaxed', 'action' => ChannelRule::ACTION_TIMEOUT],
        ];
        $scores = ['profanity' => 0.99, 'harassment' => 0.95, 'racism' => 0.72];

        $this->assertSame('racism', Moderator::pickCategory($rules, $scores, ['profanity', 'harassment', 'racism']));
        $this->assertSame('harassment', Moderator::pickCategory($rules, $scores, ['profanity', 'harassment']));
    }

    public function testEqualActionStrengthPicksHighestScore(): void
    {
        $rules = [
            'profanity' => ['level' => 'balanced', 'action' => ChannelRule::ACTION_TIMEOUT],
            'harassment' => ['level' => 'balanced', 'action' => ChannelRule::ACTION_TIMEOUT],
            'racism' => ['level' => 'balanced', 'action' => ChannelRule::ACTION_TIMEOUT],
        ];
        $scores = ['profanity' => 0.74, 'harassment' => 0.91, 'racism' => 0.85];

        $this->assertSame('harassment', Moderator::pickCategory($rules, $scores, ['profanity', 'racism', 'harassment']));
    }

    public function testDeleteEscalatesToTimeoutOnceOffenceThresholdIsReached(): void
    {
        // threshold 3: 1st (0 prior) and 2nd (1 prior) stay delete; 3rd (2 prior) and beyond escalate to timeout
        $this->assertSame(ChannelRule::ACTION_DELETE, Moderator::resolveAction(ChannelRule::ACTION_DELETE, 0, 3));
        $this->assertSame(ChannelRule::ACTION_DELETE, Moderator::resolveAction(ChannelRule::ACTION_DELETE, 1, 3));
        $this->assertSame(ChannelRule::ACTION_TIMEOUT, Moderator::resolveAction(ChannelRule::ACTION_DELETE, 2, 3));
        $this->assertSame(ChannelRule::ACTION_TIMEOUT, Moderator::resolveAction(ChannelRule::ACTION_DELETE, 5, 3));
        // threshold 2: 2nd offence (1 prior) escalates
        $this->assertSame(ChannelRule::ACTION_DELETE, Moderator::resolveAction(ChannelRule::ACTION_DELETE, 0, 2));
        $this->assertSame(ChannelRule::ACTION_TIMEOUT, Moderator::resolveAction(ChannelRule::ACTION_DELETE, 1, 2));
    }

    public function testDisabledEscalationAndNonDeleteActionsAreNeverEscalated(): void
    {
        // escalation off (0 or negative) never upgrades delete
        $this->assertSame(ChannelRule::ACTION_DELETE, Moderator::resolveAction(ChannelRule::ACTION_DELETE, 10, 0));
        $this->assertSame(ChannelRule::ACTION_DELETE, Moderator::resolveAction(ChannelRule::ACTION_DELETE, 10, -1));
        // observe-only flag never escalates to punishment
        $this->assertSame(ChannelRule::ACTION_FLAG, Moderator::resolveAction(ChannelRule::ACTION_FLAG, 10, 2));
        // timeout is already the strongest action
        $this->assertSame(ChannelRule::ACTION_TIMEOUT, Moderator::resolveAction(ChannelRule::ACTION_TIMEOUT, 0, 3));
        // negative prior count is treated safely as 0
        $this->assertSame(ChannelRule::ACTION_DELETE, Moderator::resolveAction(ChannelRule::ACTION_DELETE, -5, 2));
    }

    public function testDiscordTimeoutTimestampUsesUtcAndClampsToAllowedRange(): void
    {
        $now = 1_700_000_000; // 2023-11-14T22:13:20Z

        $this->assertSame('2023-11-14T22:23:20Z', DiscordBotClient::timeoutUntil(600, $now));
        // below 1s clamps up to 1s
        $this->assertSame('2023-11-14T22:13:21Z', DiscordBotClient::timeoutUntil(0, $now));
        $this->assertSame('2023-11-14T22:13:21Z', DiscordBotClient::timeoutUntil(-50, $now));
        // above 28 days clamps down to Discord's 28-day ceiling
        $this->assertSame(
            gmdate('Y-m-d\TH:i:s\Z', $now + DiscordBotClient::MAX_TIMEOUT_SECONDS),
            DiscordBotClient::timeoutUntil(DiscordBotClient::MAX_TIMEOUT_SECONDS + 9999, $now),
        );
    }

    public function testDiscordActionRequestsRejectNonSnowflakeIds(): void
    {
        $client = new DiscordBotClient('test-token', 'https://discord.example/api/v10');

        $this->assertThrows(RuntimeException::class, fn() => $client->deleteMessageRequest('123/../456', '999'));
        $this->assertThrows(RuntimeException::class, fn() => $client->deleteMessageRequest('123', 'not-an-id'));
        $this->assertThrows(RuntimeException::class, fn() => $client->timeoutMemberRequest('123/../456', '999', 600, 'ChatWarden: racism'));
        $this->assertThrows(RuntimeException::class, fn() => $client->timeoutMemberRequest('123', 'abc', 600, 'ChatWarden: racism'));
    }

    public function testDiscordTimeoutRequestBuildsValidCurlHandle(): void
    {
        $client = new DiscordBotClient('test-token', 'https://discord.example/api/v10');

        $timeout = $client->timeoutMemberRequest('100000000000000001', '200000000000000002', 600, 'ChatWarden: harassment');

        $this->assertSame(
            'https://discord.example/api/v10/guilds/100000000000000001/members/200000000000000002',
            curl_getinfo($timeout, CURLINFO_EFFECTIVE_URL),
        );
    }

    public function testTwitchTimeoutPayloadAlwaysIncludesClampedDurationAndReason(): void
    {
        $this->assertSame(
            ['data' => ['user_id' => '200', 'duration' => 600, 'reason' => 'ChatWarden: profanity']],
            TwitchBotClient::timeoutPayload('200', 600, 'ChatWarden: profanity'),
        );
        // below 1s and above 14d clamp to Twitch limits so a permanent ban (omitted duration) can never happen
        $this->assertSame(1, TwitchBotClient::timeoutPayload('200', 0, 'x')['data']['duration']);
        $this->assertSame(1, TwitchBotClient::timeoutPayload('200', -100, 'x')['data']['duration']);
        $this->assertSame(
            TwitchBotClient::MAX_TIMEOUT_SECONDS,
            TwitchBotClient::timeoutPayload('200', TwitchBotClient::MAX_TIMEOUT_SECONDS + 500, 'x')['data']['duration'],
        );
        // reason is capped at Twitch's 500-character limit
        $this->assertSame(500, mb_strlen(TwitchBotClient::timeoutPayload('200', 60, str_repeat('a', 600))['data']['reason']));
    }

    public function testTwitchTimeoutRequestRejectsInvalidIds(): void
    {
        // Database is never connected here (invalid IDs are rejected before reading the token); avoid requiring .env in CI
        $token = new BotToken(
            (new ReflectionClass(Database::class))->newInstanceWithoutConstructor(),
            new TwitchClient('id', 'secret', 'https://app.example/cb', 'https://id.example/oauth2', 'https://api.example/helix'),
            new Secrets(base64_encode(str_repeat('k', 32))),
        );
        $client = new TwitchBotClient('id', 'https://api.example/helix', $token);

        $this->assertThrows(RuntimeException::class, fn() => $client->timeoutUserRequest('100/../1', '200', 600, 'reason'));
        $this->assertThrows(RuntimeException::class, fn() => $client->timeoutUserRequest('100', 'not-digits', 600, 'reason'));
        // Empty or whitespace message ID would clear the entire Twitch chat if sent to Helix
        $this->assertThrows(RuntimeException::class, fn() => $client->deleteMessageRequest('100', ''));
        $this->assertThrows(RuntimeException::class, fn() => $client->deleteMessageRequest('100', '   '));
        $this->assertThrows(RuntimeException::class, fn() => $client->deleteMessageRequest('100', "id\nwith-newline"));
    }

    public function testRetryAfterParsesDiscordAndTwitchRateLimitHintsAndCapsLongWaits(): void
    {
        $now = 1_700_000_000.0;

        // non-429 responses never schedule a rate-limit retry
        $this->assertSame(null, Moderator::retryAfterSeconds(403, '{"retry_after": 1.0}', ['retry-after' => '1'], $now));
        $this->assertSame(null, Moderator::retryAfterSeconds(500, null, [], $now));

        // Discord JSON body retry_after takes precedence (exact fractional seconds)
        $this->assertSame(1.25, Moderator::retryAfterSeconds(429, '{"retry_after": 1.25}', ['retry-after' => '2'], $now));
        // Discord header fallback
        $this->assertSame(2.5, Moderator::retryAfterSeconds(429, null, ['x-ratelimit-reset-after' => '2.5'], $now));
        // standard numeric Retry-After and HTTP-date Retry-After
        $this->assertSame(3.0, Moderator::retryAfterSeconds(429, null, ['retry-after' => '3'], $now));
        $httpDate = gmdate('D, d M Y H:i:s', (int) $now + 4) . ' GMT';
        $this->assertSame(4.0, Moderator::retryAfterSeconds(429, null, ['retry-after' => $httpDate], $now));
        // Twitch Ratelimit-Reset Unix timestamp
        $this->assertSame(2.0, Moderator::retryAfterSeconds(429, null, ['ratelimit-reset' => (string) ((int) $now + 2)], $now));
        // missing hints fall back to 1.0 s; zero/past hints clamp up to 0.1 s
        $this->assertSame(1.0, Moderator::retryAfterSeconds(429, null, [], $now));
        $this->assertSame(0.1, Moderator::retryAfterSeconds(429, '{"retry_after": 0}', [], $now));
        // waits longer than MAX_RETRY_AFTER_SECONDS fail cleanly instead of retrying prematurely
        $this->assertSame(null, Moderator::retryAfterSeconds(429, '{"retry_after": 15.0}', [], $now));
        $this->assertSame(null, Moderator::retryAfterSeconds(429, null, ['ratelimit-reset' => (string) ((int) $now + 30)], $now));
    }
}
