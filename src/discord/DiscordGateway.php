<?php

declare(strict_types=1);

namespace App\Discord;

use App\Log;
use App\WebSocketClient;
use Closure;
use RuntimeException;
use Throwable;

/**
 * Keeps the bot connected to the Discord Gateway: logs in, sends heartbeats, resumes the session across brief
 * drops/reconnects (OP 6) to avoid burning IDENTIFY limits, and falls back cleanly to IDENTIFY when a session
 * cannot be resumed or an application/DB error occurs.
 */
final class DiscordGateway
{
    // Discord's own address, with the same version as the API in DiscordClient
    public const URL = 'wss://gateway.discord.gg/?v=10&encoding=json';
    // Close code 1000/1001 invalidates the Discord Gateway session immediately; 4000 preserves it for OP 6 RESUME.
    public const CLOSE_RESUMABLE = 4000;

    // server events, such as joining or leaving a server
    private const INTENT_GUILDS = 1 << 0;
    // new messages on those servers; direct messages need another intent, which the bot does not ask for
    private const INTENT_GUILD_MESSAGES = 1 << 9;
    // the text of the messages; privileged, so Discord allows it only when it is turned on in the Developer Portal
    private const INTENT_MESSAGE_CONTENT = 1 << 15;

    private const OP_DISPATCH = 0;
    private const OP_HEARTBEAT = 1;
    private const OP_IDENTIFY = 2;
    private const OP_RESUME = 6;
    private const OP_RECONNECT = 7;
    private const OP_INVALID_SESSION = 9;
    private const OP_HELLO = 10;
    private const OP_HEARTBEAT_ACK = 11;

    private const HELLO_TIMEOUT_SECONDS = 10;

    // Discord resets the token after 1000 logins in a day, so the pause between attempts doubles, from the first up to the longest
    private const FIRST_PAUSE_SECONDS = 1;
    private const MAX_PAUSE_SECONDS = 120;
    // a connection that lasted this long was healthy, so the pause starts again from the first one
    private const HEALTHY_SECONDS = 1800;
    // Discord gives the time between heartbeats in milliseconds
    private const MILLISECONDS_PER_SECOND = 1000;

    // these come back after every new connection, so the bot stops and says what to fix
    private const FATAL_CLOSE_CODES = [
        4004 => 'Discord rejected the token. Copy a new one from the Developer Portal (Bot > Reset Token) into DISCORD_BOT_TOKEN',
        4010 => 'Discord rejected the shard settings',
        4011 => 'The bot is on too many servers for one connection and needs sharding',
        4012 => 'Discord no longer supports this Gateway version',
        4013 => 'Discord rejected the intents the bot asked for',
        4014 => 'Message Content Intent is turned off. Turn it on in the Developer Portal (Bot > Privileged Gateway Intents)',
    ];
    // close codes where Discord explicitly says the old session cannot be resumed
    private const NON_RESUMABLE_CLOSE_CODES = [4007, 4009];

    private ?string $sessionId = null;
    private ?string $resumeUrl = null;
    private ?int $sequence = null;

    /**
     * @param Closure(string, array): void $onEvent gets the event type, such as GUILD_CREATE, and its data
     * @param Closure(): float $betweenEvents runs between events, such as the moderation queue, and must not wait;
     *     returns how many seconds may pass before it runs again
     */
    public function __construct(
        private string $token,
        private string $url,
        private Closure $onEvent,
        private Closure $betweenEvents,
    ) {
    }

    /**
     * Validates Discord's resume_gateway_url against the initial Gateway URL (preserving query parameters such as
     * ?v=10&encoding=json) and refusing unexpected schemes or third-party hosts so the bot token never leaves Discord.
     */
    public static function buildResumeUrl(string $resumeGatewayUrl, string $initialUrl): ?string
    {
        $resume = parse_url(trim($resumeGatewayUrl));
        $initial = parse_url(trim($initialUrl));

        if (!is_array($resume) || !is_array($initial)) {
            return null;
        }

        $resumeScheme = strtolower((string) ($resume['scheme'] ?? ''));
        $initialScheme = strtolower((string) ($initial['scheme'] ?? ''));
        $resumeHost = strtolower((string) ($resume['host'] ?? ''));
        $initialHost = strtolower((string) ($initial['host'] ?? ''));

        if ($resumeScheme === '' || $resumeScheme !== $initialScheme || $resumeHost === '' || $initialHost === '') {
            return null;
        }

        if (isset($resume['user']) || isset($resume['pass']) || isset($resume['fragment'])) {
            return null;
        }

        $sameHost = $resumeHost === $initialHost;
        $discordHost = ($initialHost === 'discord.gg' || str_ends_with($initialHost, '.discord.gg'))
            && ($resumeHost === 'discord.gg' || str_ends_with($resumeHost, '.discord.gg'));

        if (!$sameHost && !$discordHost) {
            return null;
        }

        $port = isset($resume['port']) ? ':' . $resume['port'] : '';
        $path = ($resume['path'] ?? '') !== '' ? $resume['path'] : '/';
        $query = ($resume['query'] ?? '') !== '' ? $resume['query'] : ($initial['query'] ?? '');

        return $resumeScheme . '://' . $resumeHost . $port . $path . ($query !== '' ? '?' . $query : '');
    }

    /** Stays connected until Discord refuses the bot for a reason that connecting again cannot fix. */
    public function run(): void
    {
        $pauseSeconds = self::FIRST_PAUSE_SECONDS;

        while (true) {
            $startedAt = time();
            $requestedReconnect = false;

            try {
                [$reason, $requestedReconnect] = $this->stayConnected();
            } catch (RuntimeException $error) {
                $closeCode = $error->getCode();

                if (isset(self::FATAL_CLOSE_CODES[$closeCode])) {
                    throw new RuntimeException(self::FATAL_CLOSE_CODES[$closeCode] . " (close code $closeCode)");
                }

                if (in_array($closeCode, self::NON_RESUMABLE_CLOSE_CODES, true)) {
                    $this->clearSession();
                }

                $reason = $error->getMessage();
            }

            if ($requestedReconnect || time() - $startedAt >= self::HEALTHY_SECONDS) {
                $pauseSeconds = self::FIRST_PAUSE_SECONDS;
            }

            // one line, even when the reason has several, such as some database errors
            Log::line("Disconnected, connecting again in $pauseSeconds s: " . preg_replace('/\s+/', ' ', $reason));
            sleep($pauseSeconds);
            $pauseSeconds = min($pauseSeconds * 2, self::MAX_PAUSE_SECONDS);
        }
    }

    /**
     * One connection from start to end. Returns the reason and whether Discord explicitly asked to reconnect (OP 7).
     *
     * @return array{string, bool}
     */
    private function stayConnected(): array
    {
        $canResume = $this->sessionId !== null && $this->sequence !== null;
        $connectUrl = $canResume && $this->resumeUrl !== null ? $this->resumeUrl : $this->url;
        $established = false;

        try {
            $socket = WebSocketClient::connect($connectUrl);
        } catch (RuntimeException $error) {
            if ($canResume) {
                $this->clearSession();
            }

            throw $error;
        }

        try {
            // Discord speaks first and says how often it wants a heartbeat
            $message = $socket->receive(self::HELLO_TIMEOUT_SECONDS);
            $hello = $message === null ? null : self::decode($message);
            $interval = $hello['d']['heartbeat_interval'] ?? null;

            if (($hello['op'] ?? null) !== self::OP_HELLO || !is_int($interval) || $interval <= 0) {
                throw new RuntimeException('Discord did not start with Hello');
            }

            if ($canResume) {
                self::send($socket, self::OP_RESUME, [
                    'token' => $this->token,
                    'session_id' => $this->sessionId,
                    'seq' => $this->sequence,
                ]);
                Log::line("Resuming Discord session (seq {$this->sequence})");
            } else {
                self::send($socket, self::OP_IDENTIFY, [
                    'token' => $this->token,
                    'intents' => self::INTENT_GUILDS | self::INTENT_GUILD_MESSAGES | self::INTENT_MESSAGE_CONTENT,
                    'properties' => ['os' => 'linux', 'browser' => 'ChatWarden', 'device' => 'ChatWarden'],
                ]);
            }

            $acknowledged = true;
            // the first heartbeat goes at a random moment, so bots that start together do not all come at once
            $nextHeartbeat = microtime(true) + random_int(0, $interval) / self::MILLISECONDS_PER_SECOND;

            while (true) {
                if (microtime(true) >= $nextHeartbeat) {
                    // no answer to the last heartbeat: the connection hangs, even if it looks open
                    if (!$acknowledged) {
                        throw new RuntimeException('Discord did not answer the last heartbeat');
                    }

                    self::send($socket, self::OP_HEARTBEAT, $this->sequence);
                    $acknowledged = false;
                    $nextHeartbeat = microtime(true) + $interval / self::MILLISECONDS_PER_SECOND;
                }

                // waits for an event, but never past the time of the next heartbeat, nor past what the other work asks for
                try {
                    $betweenWait = ($this->betweenEvents)();
                } catch (Throwable $error) {
                    // DB or app error in periodic work (e.g. reportAlive) drops the session so READY reopens everything cleanly
                    $this->clearSession();
                    throw $error;
                }

                $waitSeconds = min($nextHeartbeat - microtime(true), $betweenWait);
                $message = $socket->receive($waitSeconds);

                if ($message === null) {
                    continue;
                }

                $event = self::decode($message);

                if (is_int($event['s'] ?? null)) {
                    $this->sequence = $event['s'];
                }

                if ($event['op'] === self::OP_HEARTBEAT_ACK) {
                    $acknowledged = true;
                } elseif ($event['op'] === self::OP_HEARTBEAT) {
                    // Discord can ask for a heartbeat right away
                    self::send($socket, self::OP_HEARTBEAT, $this->sequence);
                } elseif ($event['op'] === self::OP_RECONNECT) {
                    return ['Discord asked the bot to connect again', true];
                } elseif ($event['op'] === self::OP_INVALID_SESSION) {
                    $resumable = ($event['d'] ?? false) === true;

                    if (!$resumable) {
                        $this->clearSession();
                    }

                    return [$resumable ? 'Discord asked the bot to resume the session' : 'Discord ended the session', false];
                } elseif ($event['op'] === self::OP_DISPATCH) {
                    $type = $event['t'] ?? null;
                    $data = $event['d'] ?? null;

                    if (!is_string($type) || !is_array($data)) {
                        continue;
                    }

                    if ($type === 'READY') {
                        $name = $data['user']['username'] ?? null;
                        // READY lists every server the bot is on, their details come in later events
                        $servers = $data['guilds'] ?? null;
                        $sessionId = $data['session_id'] ?? null;
                        $resumeGatewayUrl = $data['resume_gateway_url'] ?? null;
                        $this->sessionId = is_string($sessionId) && $sessionId !== '' ? $sessionId : null;
                        $this->resumeUrl = is_string($resumeGatewayUrl) && $resumeGatewayUrl !== ''
                            ? self::buildResumeUrl($resumeGatewayUrl, $this->url)
                            : null;
                        $established = true;
                        Log::line(sprintf(
                            'Logged in as %s, servers: %d',
                            is_string($name) ? $name : 'an unknown name',
                            is_array($servers) ? count($servers) : 0,
                        ));
                    } elseif ($type === 'RESUMED') {
                        $established = true;
                        Log::line('Resumed Discord session');
                    }

                    try {
                        ($this->onEvent)($type, $data);
                    } catch (Throwable $error) {
                        // force fresh IDENTIFY + READY after any event handler / DB failure so state is rebuilt cleanly
                        $this->clearSession();
                        throw $error;
                    }
                }
            }
        } catch (Throwable $error) {
            if ($canResume && !$established) {
                $this->clearSession();
            }

            throw $error;
        } finally {
            $socket->close(self::closeCode($this->sessionId));
        }
    }

    /** Uses a non-1000/1001 close code whenever the session is retained so Discord allows OP 6 RESUME. */
    public static function closeCode(?string $sessionId): int
    {
        return $sessionId !== null && $sessionId !== '' ? self::CLOSE_RESUMABLE : WebSocketClient::CLOSE_NORMAL;
    }

    private function clearSession(): void
    {
        $this->sessionId = null;
        $this->resumeUrl = null;
        $this->sequence = null;
    }

    private static function decode(string $message): array
    {
        $event = json_decode($message, true);

        if (!is_array($event) || !is_int($event['op'] ?? null)) {
            throw new RuntimeException('Discord sent a message the bot does not understand');
        }

        return $event;
    }

    private static function send(WebSocketClient $socket, int $op, mixed $data): void
    {
        $socket->send(json_encode(['op' => $op, 'd' => $data], JSON_THROW_ON_ERROR));
    }
}
