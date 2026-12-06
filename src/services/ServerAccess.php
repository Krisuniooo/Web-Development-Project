<?php

declare(strict_types=1);

namespace App\Service;

use App\Discord\DiscordBotClient;
use App\Model\Channel;
use App\Repository\ServerRepository;
use App\Twitch\TwitchClient;
use Closure;
use PDO;
use RuntimeException;

/**
 * Which servers the logged-in user may manage, and which of their channels and roles the bot can see.
 * The platform decides, not the session: it is asked again before the chosen server is used,
 * and its answers are kept in the session only briefly, since platforms limit how often they may be asked.
 * Discord is asked through the bot; Twitch has no bot that could know, so the user's own token from the login is used.
 */
final class ServerAccess
{
    // how long the platform's answer that the user may manage the server is trusted before asking again
    private const ACCESS_CHECK_SECONDS = 60;
    // how long the channels and the roles from Discord are used before asking again: 2 times a minute of the 10 Discord allows
    private const DISCORD_LIST_SECONDS = 30;

    // why the last platform access check failed when it did not simply return "no permission"
    public const FAILURE_UNREACHABLE = 'unreachable';
    public const FAILURE_REVOKED = 'revoked';

    private ?string $lastFailure = null;

    /**
     * @param Closure(): PDO $database the request's connection, opened when first needed
     * @param (Closure(array{platform: string, id: string}, string): bool)|null $checkAccess asks the platform whether the user may manage the server
     */
    public function __construct(private Closure $database, private ?Closure $checkAccess = null)
    {
    }

    /** Why the last access check failed (FAILURE_UNREACHABLE or FAILURE_REVOKED), or null when it answered cleanly. */
    public function lastFailure(): ?string
    {
        return $this->lastFailure;
    }

    /** @return list<array{id: string, name: string, iconUrl: ?string}> the servers the user could manage at login */
    public function servers(): array
    {
        $servers = $_SESSION['servers'] ?? [];

        return is_array($servers) ? $servers : [];
    }

    /**
     * The chosen server, checked again on every page: it must still be on the user's list, still have the bot,
     * and the user must still be allowed to manage it. Pass $fresh = true before saving changes so the platform
     * is asked anew instead of trusting the short viewing cache.
     *
     * @param array{platform: string, id: string} $user
     * @return array{id: string, name: string}|null
     */
    public function managedServer(array $user, bool $fresh = false): ?array
    {
        $id = $_SESSION['managedServerId'] ?? null;

        foreach ($this->servers() as $server) {
            if ($server['id'] === $id) {
                return $this->idsWithBot($user['platform'], [$id]) === [$id] && $this->canStillManage($user, $id, $fresh)
                    ? ['id' => $server['id'], 'name' => $server['name']]
                    : null;
            }
        }

        return null;
    }

    /**
     * Chooses the server the panel is about: only one on the user's list, and only with the bot on it,
     * since the settings are for the bot. Anything else leaves the choice as it was.
     *
     * @param array{platform: string} $user
     */
    public function choose(array $user, mixed $serverId): void
    {
        $isOwnServer = is_string($serverId) && in_array($serverId, array_column($this->servers(), 'id'), true);

        if ($isOwnServer && $this->idsWithBot($user['platform'], [$serverId]) === [$serverId]) {
            $_SESSION['managedServerId'] = $serverId;
        }
    }

    /**
     * A server from the user's list that the platform says they may manage now, whether the bot is on it or not;
     * for connecting one in the panel. Always checks the platform anew by default. Null for any other server.
     *
     * @param array{platform: string, id: string} $user
     * @return array{id: string, name: string}|null
     */
    public function confirmedServer(array $user, mixed $serverId, bool $fresh = true): ?array
    {
        foreach ($this->servers() as $server) {
            if ($server['id'] === $serverId) {
                return $this->canStillManage($user, $serverId, $fresh) ? ['id' => $server['id'], 'name' => $server['name']] : null;
            }
        }

        return null;
    }

    /**
     * The language the server's owner set on the platform, when the platform can be asked with the user's token;
     * null otherwise, and when it does not answer.
     *
     * @param array{platform: string} $user
     */
    public function serverLanguage(array $user, string $serverId): ?string
    {
        if ($user['platform'] !== 'twitch') {
            return null;
        }

        try {
            return TwitchClient::fromEnvironment()->fetchChannelLanguage($this->platformToken(), $serverId);
        } catch (RuntimeException $exception) {
            error_log('Panel could not read the language of a channel: ' . $exception->getMessage());

            return null;
        }
    }

    /**
     * Which of these servers have the bot, from the database, which the bot keeps up to date.
     * None when the database does not answer, so the list of servers still shows, only without the bot.
     *
     * @param list<string> $serverIds
     * @return list<string>
     */
    public function idsWithBot(string $platform, array $serverIds): array
    {
        if ($serverIds === []) {
            return [];
        }

        try {
            return (new ServerRepository(($this->database)()))->findActiveIds($platform, $serverIds);
        } catch (RuntimeException $exception) {
            error_log('Panel could not check which servers have the bot: ' . $exception->getMessage());

            return [];
        }
    }

    /**
     * The server's text channels the bot can see, without those already connected.
     *
     * @param list<Channel> $connected
     * @return list<array{id: string, name: string}>
     * @throws RuntimeException when Discord does not answer
     */
    public function availableChannels(string $serverId, array $connected): array
    {
        $connectedIds = array_map(fn(Channel $channel): string => $channel->getPlatformChannelId(), $connected);
        $available = array_filter(
            $this->visibleChannels($serverId),
            fn(array $channel): bool => !in_array($channel['id'], $connectedIds, true),
        );

        return array_values(array_map(
            static fn(array $channel): array => ['id' => $channel['id'], 'name' => $channel['name']],
            $available,
        ));
    }

    /**
     * The server's text channels the bot can see together with its moderation permissions in each channel,
     * sharing the same short session cache as availableChannels().
     *
     * @return list<array{id: string, name: string, canDelete: bool, canTimeout: bool}>
     * @throws RuntimeException when Discord does not answer
     */
    public function channelPermissions(string $serverId): array
    {
        return $this->visibleChannels($serverId);
    }

    /**
     * The server's roles that can be chosen as exempt from moderation, highest first.
     *
     * @return list<array{id: string, name: string, color: ?string}>
     * @throws RuntimeException when Discord does not answer
     */
    public function roles(string $serverId): array
    {
        return $this->remembered(
            'serverRoles',
            $serverId,
            fn(): array => DiscordBotClient::fromEnvironment()->fetchRoles($serverId),
        );
    }

    /**
     * Asks the platform whether the user may still manage the server and trusts a yes for a while when viewing.
     * With $fresh = true (before saving changes) it always asks the platform anew.
     * A no, after a ban, leaving or a lost permission, also takes the server off the list.
     *
     * @param array{platform: string, id: string} $user
     */
    private function canStillManage(array $user, string $serverId, bool $fresh = false): bool
    {
        $this->lastFailure = null;
        $userId = $user['id'];
        $saved = $_SESSION['accessCheck'] ?? null;

        // the viewing cache holds only for the same platform, user and server
        if (
            !$fresh
            && is_array($saved)
            && ($saved['platform'] ?? null) === $user['platform']
            && ($saved['userId'] ?? null) === $userId
            && ($saved['serverId'] ?? null) === $serverId
            && is_int($saved['time'] ?? null) && $saved['time'] > time() - self::ACCESS_CHECK_SECONDS
        ) {
            return true;
        }

        try {
            $canManage = $this->checkAccess !== null
                ? ($this->checkAccess)($user, $serverId)
                : ($user['platform'] === 'twitch'
                    ? TwitchClient::fromEnvironment()->canManageChannel($this->platformToken(), $userId, $serverId)
                    : DiscordBotClient::fromEnvironment()->canManageServer($serverId, $userId));
        } catch (RuntimeException $exception) {
            // without an answer nobody gets in, but the server stays on the list for when the platform answers again;
            // drop any earlier viewing cache so the redirect back to /app/servers shows the outage banner immediately
            error_log('Panel could not check the access to a server: ' . strtok($exception->getMessage(), "\n"));
            unset($_SESSION['accessCheck']);

            // a user's token Twitch no longer takes cannot answer later either, so end the login and tell the user why
            if ($user['platform'] === 'twitch' && TwitchClient::isUnauthorized($exception)) {
                $this->lastFailure = self::FAILURE_REVOKED;
                $_SESSION['expiresAt'] = time();
                $_SESSION['sessionEndedReason'] = 'revoked';
            } else {
                $this->lastFailure = self::FAILURE_UNREACHABLE;
            }

            return false;
        }

        if ($canManage) {
            $_SESSION['accessCheck'] = [
                'platform' => $user['platform'],
                'userId' => $userId,
                'serverId' => $serverId,
                'time' => time(),
            ];

            return true;
        }

        unset($_SESSION['managedServerId'], $_SESSION['accessCheck'], $_SESSION['visibleChannels'], $_SESSION['serverRoles']);
        $_SESSION['servers'] = array_values(array_filter(
            $this->servers(),
            fn(array $server): bool => $server['id'] !== $serverId,
        ));

        return false;
    }

    /** The user's token from the login, for a platform that is asked with it; empty when the session has none. */
    private function platformToken(): string
    {
        $token = $_SESSION['platformToken'] ?? null;

        return is_string($token) ? $token : '';
    }

    /**
     * The server's text channels the bot can see, with moderation permission flags.
     *
     * @return list<array{id: string, name: string, canDelete: bool, canTimeout: bool}>
     */
    private function visibleChannels(string $serverId): array
    {
        // drop a legacy session cache entry from before permission flags were stored
        $cached = $_SESSION['visibleChannels']['list'] ?? null;

        if (is_array($cached) && $cached !== [] && !isset($cached[0]['canDelete'])) {
            unset($_SESSION['visibleChannels']);
        }

        return $this->remembered(
            'visibleChannels',
            $serverId,
            fn(): array => DiscordBotClient::fromEnvironment()->fetchChannelPermissions($serverId),
        );
    }

    /**
     * A list Discord gave about the server, kept in the session under $key for a while; after that $fetch asks Discord again.
     *
     * @param Closure(): array $fetch
     */
    private function remembered(string $key, string $serverId, Closure $fetch): array
    {
        $saved = $_SESSION[$key] ?? null;

        if (
            is_array($saved)
            && ($saved['serverId'] ?? null) === $serverId
            && is_int($saved['time'] ?? null) && $saved['time'] > time() - self::DISCORD_LIST_SECONDS
            && is_array($saved['list'] ?? null)
        ) {
            return $saved['list'];
        }

        $list = $fetch();
        $_SESSION[$key] = ['serverId' => $serverId, 'time' => time(), 'list' => $list];

        return $list;
    }
}
