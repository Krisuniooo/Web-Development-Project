<?php

declare(strict_types=1);

namespace App\Discord;

use App\Config;
use CurlHandle;
use RuntimeException;

/** Discord's API as the bot, so the panel sees what the bot sees: channels, roles, who may manage a server, and moderation actions. */
final class DiscordBotClient
{
    private const TIMEOUT_SECONDS = 5;
    private const CONNECT_TIMEOUT_SECONDS = 3;
    // Discord allows timeouts up to 28 days
    public const MAX_TIMEOUT_SECONDS = 28 * 24 * 60 * 60;
    // the form Discord asks bots to use: the address of their code and their version
    private const USER_AGENT = 'DiscordBot (%s, 1.0)';

    private string $userAgent;

    public function __construct(private string $token, private string $apiUrl)
    {
        if ($token === '') {
            throw new RuntimeException('DISCORD_BOT_TOKEN is empty');
        }

        $this->userAgent = sprintf(self::USER_AGENT, Config::load('app')['repository']);
    }

    /** The bot with the token from .env, for the panel; throws when the token is empty. */
    public static function fromEnvironment(): self
    {
        return new self(trim((string) getenv('DISCORD_BOT_TOKEN')), DiscordClient::apiUrl());
    }

    /**
     * Verifies the bot token against Discord's /users/@me endpoint and returns the bot's identity.
     *
     * @return array{id: string, username: string}
     */
    public function fetchBotUser(): array
    {
        $user = $this->request('/users/@me');
        $id = $user['id'] ?? null;
        $username = $user['username'] ?? null;

        if (!is_string($id) || !is_string($username) || $id === '' || $username === '') {
            throw new RuntimeException('Discord answered /users/@me without bot id or username');
        }

        return ['id' => $id, 'username' => $username];
    }

    /**
     * The server's text channels the bot can see, in the order of Discord's sidebar.
     *
     * @return list<array{id: string, name: string}>
     */
    public function fetchVisibleTextChannels(string $serverId): array
    {
        [$guild, $member, $channels] = $this->fetchGuildChannelsData($serverId);

        return DiscordChannels::visibleText($guild, $member, $channels);
    }

    /**
     * Same visible text channels with whether the bot can delete messages in each channel and time out members.
     *
     * @return list<array{id: string, name: string, canDelete: bool, canTimeout: bool}>
     */
    public function fetchChannelPermissions(string $serverId): array
    {
        [$guild, $member, $channels] = $this->fetchGuildChannelsData($serverId);

        return DiscordChannels::visibleTextWithPermissions($guild, $member, $channels);
    }

    /** @return array{array, array, array} */
    private function fetchGuildChannelsData(string $serverId): array
    {
        $botUserId = $this->request('/users/@me')['id'] ?? null;

        if (!is_string($botUserId)) {
            throw new RuntimeException('Discord gave no id of the bot');
        }

        return [
            $this->request("/guilds/$serverId"),
            // the bot's roles on this server decide what it can see and moderate
            $this->request("/guilds/$serverId/members/$botUserId"),
            $this->request("/guilds/$serverId/channels"),
        ];
    }

    /**
     * The server's roles a person can have, highest first as in Discord's settings: without @everyone,
     * which all members have, and without the roles Discord makes for bots, since bots are never moderated.
     *
     * @return list<array{id: string, name: string, color: ?string}> color: as in CSS, or null for a role without one
     */
    public function fetchRoles(string $serverId): array
    {
        $roles = array_filter(
            $this->request("/guilds/$serverId/roles"),
            fn(mixed $role): bool => is_array($role)
                && DiscordClient::isId($role['id'] ?? null)
                && is_string($role['name'] ?? null)
                // @everyone is the role with the id of the server
                && $role['id'] !== $serverId
                && !isset($role['tags']['bot_id']),
        );
        usort($roles, fn(array $a, array $b): int => (int) ($b['position'] ?? 0) <=> (int) ($a['position'] ?? 0));

        return array_map(fn(array $role): array => [
            'id' => $role['id'],
            'name' => $role['name'],
            'color' => DiscordClient::cssColor($role['color'] ?? null),
        ], $roles);
    }

    /**
     * Fetches a guild member's current role IDs (used when a partial MESSAGE_UPDATE omits member.roles).
     * Returns an empty list if Discord reports 404 (the user left the server); throws on API/network failure.
     *
     * @return list<string>
     */
    public function fetchMemberRoleIds(string $serverId, string $userId): array
    {
        if (!DiscordClient::isId($serverId) || !DiscordClient::isId($userId)) {
            throw new RuntimeException('Invalid Discord guild or member id');
        }

        try {
            $member = $this->request("/guilds/$serverId/members/$userId");
        } catch (RuntimeException $error) {
            if ($error->getCode() === 404) {
                return [];
            }

            throw $error;
        }

        return array_values(array_filter(is_array($member['roles'] ?? null) ? $member['roles'] : [], 'is_string'));
    }

    /**
     * Whether the user may manage the server now: its owner, an administrator or someone with Manage Server,
     * the same rule as at login.
     */
    public function canManageServer(string $serverId, string $userId): bool
    {
        try {
            $member = $this->request("/guilds/$serverId/members/$userId");
        } catch (RuntimeException $error) {
            // Discord has no such member: the user left, was banned or deleted the account
            if ($error->getCode() === 404) {
                return false;
            }

            throw $error;
        }

        $permissions = DiscordPermissions::inServer($this->request("/guilds/$serverId"), $member);

        return ($permissions & DiscordPermissions::MANAGE_GUILD) !== 0;
    }

    /** The picture of any Discord user, by their ID; Discord answers even after they left every server the bot is on. */
    public function fetchAvatarUrl(string $userId): string
    {
        // the ID goes into the address of the request and of the picture
        if (!DiscordClient::isId($userId)) {
            throw new RuntimeException('Not a Discord user ID');
        }

        $user = $this->request("/users/$userId");

        return DiscordClient::avatarUrl($userId, $user['avatar'] ?? null, $user['discriminator'] ?? '0');
    }

    /** The deletion of a message, ready to send; the bot sends it without waiting and gives the finished request to checkDeleted(). */
    public function deleteMessageRequest(string $channelId, string $messageId): CurlHandle
    {
        if (!DiscordClient::isId($channelId) || !DiscordClient::isId($messageId)) {
            throw new RuntimeException('Not a Discord channel or message ID');
        }

        $request = $this->prepare("/channels/$channelId/messages/$messageId");
        curl_setopt($request, CURLOPT_CUSTOMREQUEST, 'DELETE');

        return $request;
    }

    /**
     * Times out a server member for $durationSeconds (clamped to Discord's 1 s..28 d limit), ready to send.
     * $reason goes to the server audit log and must never include message content.
     */
    public function timeoutMemberRequest(string $serverId, string $userId, int $durationSeconds, string $reason): CurlHandle
    {
        if (!DiscordClient::isId($serverId) || !DiscordClient::isId($userId)) {
            throw new RuntimeException('Not a Discord server or user ID');
        }

        $request = $this->prepare("/guilds/$serverId/members/$userId", [
            'Content-Type: application/json',
            'X-Audit-Log-Reason: ' . rawurlencode($reason),
        ]);
        curl_setopt_array($request, [
            CURLOPT_CUSTOMREQUEST => 'PATCH',
            CURLOPT_POSTFIELDS => json_encode([
                'communication_disabled_until' => self::timeoutUntil($durationSeconds),
            ], JSON_THROW_ON_ERROR),
        ]);

        return $request;
    }

    /** UTC timestamp for Discord's communication_disabled_until field, clamped to Discord's allowed range. */
    public static function timeoutUntil(int $durationSeconds, ?int $now = null): string
    {
        $clamped = max(1, min(self::MAX_TIMEOUT_SECONDS, $durationSeconds));

        return gmdate('Y-m-d\TH:i:s\Z', ($now ?? time()) + $clamped);
    }

    /** Throws with Discord's reason, such as a missing permission, when the deletion did not happen. */
    public static function checkDeleted(CurlHandle $request, ?string $response): void
    {
        // Discord answers a deletion with no content
        self::checkStatus($request, $response, 204);
    }

    /** Throws with Discord's reason, such as a missing permission or higher role, when the timeout did not happen. */
    public static function checkTimedOut(CurlHandle $request, ?string $response): void
    {
        // Discord answers a member PATCH with the updated member object
        self::checkStatus($request, $response, 200);
    }

    private static function checkStatus(CurlHandle $request, ?string $response, int $expectedStatus): void
    {
        if (curl_errno($request) !== 0) {
            throw new RuntimeException('Discord did not answer: ' . curl_error($request));
        }

        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);

        if ($status !== $expectedStatus) {
            // its own words, such as "Missing Permissions" or "Unknown Message"; they never quote the message
            $reason = json_decode((string) $response, true)['message'] ?? null;
            throw new RuntimeException("Discord answered with HTTP $status" . (is_string($reason) ? ": $reason" : ''));
        }
    }

    /** @param list<string> $extraHeaders */
    private function prepare(string $path, array $extraHeaders = []): CurlHandle
    {
        $request = curl_init($this->apiUrl . $path);
        curl_setopt_array($request, [
            CURLOPT_HTTPHEADER => ['Authorization: Bot ' . $this->token, ...$extraHeaders],
            CURLOPT_USERAGENT => $this->userAgent,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
        ]);

        return $request;
    }

    private function request(string $path): array
    {
        $curl = $this->prepare($path);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        if ($body === false) {
            throw new RuntimeException("Discord request to $path failed: " . curl_error($curl));
        }

        $data = json_decode($body, true);

        if ($status !== 200 || !is_array($data)) {
            // the status is also the code, for a caller that tells a 404 from the rest
            throw new RuntimeException("Discord request to $path failed: HTTP $status", $status);
        }

        return $data;
    }
}
