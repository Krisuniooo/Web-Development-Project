<?php

declare(strict_types=1);

namespace Tests;

use App\Twitch\TwitchEventSub;
use App\WebSocketClient;
use RuntimeException;

/** Where the bot lets Twitch move its connection to. */
final class TwitchEventSubTest extends TestCase
{
    private const FAKE_URL = 'ws://127.0.0.1:8080/ws';

    public function testTwitchsOwnAddressesAreTrusted(): void
    {
        $this->assertSame(true, TwitchEventSub::isTrustedReconnectUrl('wss://eventsub.wss.twitch.tv/ws?challenge=abc', TwitchEventSub::URL));
        $this->assertSame(true, TwitchEventSub::isTrustedReconnectUrl('WSS://EventSub.WSS.Twitch.TV/ws', TwitchEventSub::URL));
    }

    public function testTwitchsAddressWithoutTlsIsRefused(): void
    {
        $this->assertSame(false, TwitchEventSub::isTrustedReconnectUrl('ws://eventsub.wss.twitch.tv/ws', TwitchEventSub::URL));
    }

    public function testAddressesThatOnlyLookLikeTwitchsAreRefused(): void
    {
        $this->assertSame(false, TwitchEventSub::isTrustedReconnectUrl('wss://eventsub.twitch.tv.example.com/ws', TwitchEventSub::URL));
        $this->assertSame(false, TwitchEventSub::isTrustedReconnectUrl('wss://nottwitch.tv/ws', TwitchEventSub::URL));
        $this->assertSame(false, TwitchEventSub::isTrustedReconnectUrl('wss://twitch.tv@example.com/ws', TwitchEventSub::URL));
        $this->assertSame(false, TwitchEventSub::isTrustedReconnectUrl('wss://example.com\\.twitch.tv/ws', TwitchEventSub::URL));
        $this->assertSame(false, TwitchEventSub::isTrustedReconnectUrl('not an address', TwitchEventSub::URL));
    }

    public function testFakeEventSubOfTestsMayMoveTheBotOnItsOwnHost(): void
    {
        $this->assertSame(true, TwitchEventSub::isTrustedReconnectUrl('ws://127.0.0.1:8080/ws?reconnect=1', self::FAKE_URL));
        $this->assertSame(false, TwitchEventSub::isTrustedReconnectUrl('ws://10.0.0.5:8080/ws', self::FAKE_URL));
        // the fake's host is not trusted on the real one
        $this->assertSame(false, TwitchEventSub::isTrustedReconnectUrl('ws://127.0.0.1:8080/ws', TwitchEventSub::URL));
    }

    public function testAddressesWithControlCharactersOrSpacesAreRefused(): void
    {
        $badUrls = [
            "wss://eventsub.wss.twitch.tv/ws?x=1\r\nX-Injected: yes",
            "wss://eventsub.wss.twitch.tv/ws\n",
            "wss://eventsub.wss.twitch.tv/ws HTTP/1.1",
            "wss://eventsub.wss.twitch.tv/ws\0",
        ];

        foreach ($badUrls as $url) {
            $this->assertSame(false, TwitchEventSub::isTrustedReconnectUrl($url, TwitchEventSub::URL));
            $this->assertThrows(RuntimeException::class, static fn() => WebSocketClient::connect($url));
        }
    }
}
