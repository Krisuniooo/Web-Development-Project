<?php

declare(strict_types=1);

namespace Tests;

use App\Discord\DiscordEvents;
use App\Discord\DiscordGateway;

/** Tests for Discord Gateway RESUME URL validation and stale replayed message filtering. */
final class DiscordGatewayTest extends TestCase
{
    public function testBuildResumeUrlValidatesSchemeHostAndPreservesQuery(): void
    {
        $this->assertSame(
            'wss://gateway-us-east1-b.discord.gg/?v=10&encoding=json',
            DiscordGateway::buildResumeUrl('wss://gateway-us-east1-b.discord.gg', DiscordGateway::URL),
        );
        $this->assertSame(
            'wss://gateway-us-east1-b.discord.gg/?v=10&encoding=json',
            DiscordGateway::buildResumeUrl('wss://gateway-us-east1-b.discord.gg/?v=10&encoding=json', DiscordGateway::URL),
        );
        // local test gateway keeps ws:// on the same host
        $this->assertSame(
            'ws://fake:8080/resume?v=10&encoding=json',
            DiscordGateway::buildResumeUrl('ws://fake:8080/resume', 'ws://fake:8080/?v=10&encoding=json'),
        );

        // rejects scheme downgrade, third-party hosts, lookalike domains, credentials and fragments
        $this->assertSame(null, DiscordGateway::buildResumeUrl('ws://gateway-us-east1-b.discord.gg', DiscordGateway::URL));
        $this->assertSame(null, DiscordGateway::buildResumeUrl('wss://evil.example', DiscordGateway::URL));
        $this->assertSame(null, DiscordGateway::buildResumeUrl('wss://notdiscord.gg', DiscordGateway::URL));
        $this->assertSame(null, DiscordGateway::buildResumeUrl('wss://user@gateway-us-east1-b.discord.gg', DiscordGateway::URL));
        $this->assertSame(null, DiscordGateway::buildResumeUrl('wss://gateway-us-east1-b.discord.gg/#frag', DiscordGateway::URL));
    }

    public function testIsTooOldSkipsStaleReplaysAndUsesEditedTimestampForEdits(): void
    {
        $now = 1_700_000_000.0;
        $iso = static fn(int $offsetSeconds): string => gmdate('Y-m-d\TH:i:s.000000+00:00', (int) $now + $offsetSeconds);

        $this->assertSame(15, DiscordEvents::MAX_MESSAGE_AGE_SECONDS);
        // fresh new messages (including small clock skew ahead) are checked
        $this->assertSame(false, DiscordEvents::isTooOld(['timestamp' => $iso(-5)], false, $now));
        $this->assertSame(false, DiscordEvents::isTooOld(['timestamp' => $iso(-15)], false, $now));
        $this->assertSame(false, DiscordEvents::isTooOld(['timestamp' => $iso(2)], false, $now));
        // replayed messages older than 15 seconds are skipped
        $this->assertSame(true, DiscordEvents::isTooOld(['timestamp' => $iso(-16)], false, $now));

        // editing a 2-hour-old message just now must still be moderated (judged by edited_timestamp)
        $this->assertSame(false, DiscordEvents::isTooOld([
            'timestamp' => $iso(-7200),
            'edited_timestamp' => $iso(-3),
        ], true, $now));
        // a stale replayed edit older than 15 seconds is skipped
        $this->assertSame(true, DiscordEvents::isTooOld([
            'timestamp' => $iso(-7200),
            'edited_timestamp' => $iso(-20),
        ], true, $now));

        // missing or unparseable timestamps do not silently drop live messages
        $this->assertSame(false, DiscordEvents::isTooOld([], false, $now));
        $this->assertSame(false, DiscordEvents::isTooOld(['timestamp' => 'not-a-date'], false, $now));
    }
}
