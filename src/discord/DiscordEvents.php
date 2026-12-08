<?php

declare(strict_types=1);

namespace App\Discord;

use App\Config;
use App\Database;
use App\Log;
use App\Moderation\ModerationQueue;
use App\Repository\ChannelRepository;
use App\Repository\ServerRepository;
use App\Repository\ServiceStatusRepository;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

/**
 * Turns Gateway events into changes in the database: which servers the bot is on,
 * and the first channel with the default settings when a server has none yet.
 * It also puts the messages from the channels the bot moderates in the queue for the model,
 * except those of the people the server's settings tell it to leave alone.
 */
final class DiscordEvents
{
    private const PLATFORM = 'discord';
    // skip replayed messages older than this so reconnects never produce confusing delayed moderation
    public const MAX_MESSAGE_AGE_SECONDS = 15;
    // bounded LRU cache of member role IDs so partial MESSAGE_UPDATE edits never lose exempt-role/admin checks
    private const MEMBER_ROLES_CACHE_SIZE = 2048;
    private const MEMBER_ROLES_TTL_SECONDS = 900;

    private ?ServerRepository $servers = null;
    private ?ChannelRepository $channels = null;
    private ?ServiceStatusRepository $status = null;
    private float $reportedAt = 0.0;
    private ?string $botUserId = null;
    private array $defaults;
    private DiscordAdministrators $administrators;
    /** @var array<string, array{roles: list<string>, expiresAt: float}> keyed by "serverId:authorId" */
    private array $memberRoles = [];

    public function __construct(
        private Database $database,
        private ModerationQueue $queue,
        private ?DiscordBotClient $botClient = null,
    ) {
        $this->defaults = Config::load('channel-defaults');
        $this->administrators = new DiscordAdministrators();
    }

    public function handle(string $type, array $data): void
    {
        try {
            $this->dispatch($type, $data);
        } catch (RuntimeException $error) {
            $this->forgetConnection();

            throw $error;
        }
    }

    private function dispatch(string $type, array $data): void
    {
        // the owner and the roles of each server, for telling an administrator by the roles on a message
        $this->administrators->update($type, $data);

        if ($type === 'READY') {
            // a new database connection for every login: after any error the bot logs in again,
            // so a broken connection is never used twice
            $pdo = $this->database->connect();
            $this->servers = new ServerRepository($pdo);
            $this->channels = new ChannelRepository($pdo);
            $this->status = new ServiceStatusRepository($pdo);
            // logged in, so the panel hears about it at once
            $this->reportedAt = 0.0;
            $this->botUserId = is_string($data['user']['id'] ?? null) ? $data['user']['id'] : null;
            // every server comes again after READY, and one the bot left meanwhile does not
            $this->administrators->forgetAll();
            $this->memberRoles = [];

            // READY lists every server the bot is on; one missing here was left while the bot was offline
            $kept = array_filter(
                array_column(is_array($data['guilds'] ?? null) ? $data['guilds'] : [], 'id'),
                DiscordClient::isId(...),
            );
            $this->servers()->markRemovedExcept(self::PLATFORM, array_values($kept));
        } elseif ($type === 'GUILD_CREATE' || $type === 'GUILD_UPDATE') {
            $id = $data['id'] ?? null;
            $name = $data['name'] ?? null;

            if (DiscordClient::isId($id) && is_string($name) && $name !== '' && !self::isOutage($data)) {
                $this->servers()->saveActive(self::PLATFORM, $id, $name);

                // GUILD_UPDATE has no channels in it
                if ($type === 'GUILD_CREATE') {
                    $this->createFirstChannel($id, $data);
                }
            }
        } elseif ($type === 'GUILD_DELETE') {
            $id = $data['id'] ?? null;

            if (DiscordClient::isId($id) && !self::isOutage($data)) {
                $this->servers()->markRemoved(self::PLATFORM, $id);
            }
        } elseif ($type === 'MESSAGE_CREATE') {
            $this->checkMessage($data, isEdit: false);
        } elseif ($type === 'MESSAGE_UPDATE' && is_string($data['edited_timestamp'] ?? null)) {
            // an edited message is checked like a new one, so a clean text cannot be changed into a bad one;
            // without the time of an edit the update is Discord's own, such as a link preview added to the same text
            $this->checkMessage($data, isEdit: true);
        }
    }

    /**
     * Tells the panel the bot is connected. The bot calls it between Gateway events, so it writes only now and then;
     * when the bot stops or loses Discord, the last report grows old and the panel shows it.
     */
    public function reportAlive(): void
    {
        if ($this->status === null || microtime(true) - $this->reportedAt < ServiceStatusRepository::REPORT_SECONDS) {
            return;
        }

        try {
            $this->status->report(ServiceStatusRepository::bot(self::PLATFORM));
        } catch (RuntimeException $error) {
            $this->forgetConnection();

            throw $error;
        }

        $this->reportedAt = microtime(true);
    }

    /**
     * Drops the database connection after an error. The bot then logs in again, and the reports between events,
     * which come before READY, wait for the new connection instead of failing on the broken one again and again.
     */
    private function forgetConnection(): void
    {
        $this->servers = null;
        $this->channels = null;
        $this->status = null;
    }

    /**
     * Whether a Discord message (or its edit) is older than MAX_MESSAGE_AGE_SECONDS, such as a stale event
     * replayed after a longer disconnect. Edits are judged by edited_timestamp so editing an old message is still checked.
     */
    public static function isTooOld(array $message, bool $isEdit = false, ?float $now = null): bool
    {
        $raw = $isEdit ? ($message['edited_timestamp'] ?? null) : ($message['timestamp'] ?? null);

        if (!is_string($raw) || $raw === '') {
            return false;
        }

        try {
            $sentAt = (float) (new DateTimeImmutable($raw))->format('U.u');
        } catch (Throwable) {
            return false;
        }

        return (($now ?? microtime(true)) - $sentAt) > self::MAX_MESSAGE_AGE_SECONDS;
    }

    /** Puts a message from a moderated channel in the queue for the model, with the settings its channel has now. */
    private function checkMessage(array $message, bool $isEdit = false): void
    {
        $text = $message['content'] ?? null;
        $serverId = $message['guild_id'] ?? null;
        $channelId = $message['channel_id'] ?? null;
        $messageId = $message['id'] ?? null;
        $author = is_array($message['author'] ?? null) ? $message['author'] : [];
        $authorId = $author['id'] ?? null;

        // other bots and webhooks are not people
        if (($author['bot'] ?? false) === true || isset($message['webhook_id'])) {
            return;
        }

        // a message without text, such as a picture alone or "X joined the server", has nothing to check
        if (!is_string($text) || $text === '') {
            return;
        }

        // without a real author there is nobody the event could be about
        if (!DiscordClient::isId($serverId) || !DiscordClient::isId($channelId) || !DiscordClient::isId($messageId) || !DiscordClient::isId($authorId)) {
            return;
        }

        $settings = $this->channels()->moderationSettings(self::PLATFORM, $serverId, $channelId);

        if ($settings === null) {
            return;
        }

        if (self::isTooOld($message, $isEdit)) {
            Log::line(sprintf('Message %s skipped: older than %d s', $messageId, self::MAX_MESSAGE_AGE_SECONDS));
            return;
        }

        // MESSAGE_CREATE includes member.roles, while partial MESSAGE_UPDATE payloads often omit member entirely.
        $hasInlineRoles = is_array($message['member']['roles'] ?? null);
        $roleIds = null;

        if ($hasInlineRoles) {
            $roleIds = array_values(array_filter($message['member']['roles'], 'is_string'));
            $this->rememberMemberRoles($serverId, $authorId, $roleIds);
        } elseif ($isEdit) {
            $roleIds = $this->lookupMemberRoles($serverId, $authorId);
        } else {
            $roleIds = [];
        }

        $exempt = $this->evaluateExemption($serverId, $authorId, $roleIds, $isEdit);

        if ($exempt) {
            return;
        }

        // the name the server shows
        $authorName = $message['member']['nick'] ?? $author['global_name'] ?? $author['username'] ?? null;

        $this->queue->add([
            'id' => $messageId,
            'serverId' => $serverId,
            'channelId' => $channelId,
            'authorId' => $authorId,
            'authorName' => is_string($authorName) && $authorName !== '' ? $authorName : $authorId,
            'text' => $text,
        ], $settings);
    }

    /**
     * Checks whether the author is exempt, fetching live member roles on partial MESSAGE_UPDATE edits
     * when roles were omitted and the server has active admin or role exemptions (failing closed on API error
     * so an exempt moderator/admin edit is never wrongly moderated).
     *
     * @param list<string>|null $roleIds
     */
    private function evaluateExemption(string $serverId, string $authorId, ?array $roleIds, bool $isEdit): bool
    {
        $exemptions = $this->servers()->findExemptions(self::PLATFORM, $serverId);

        if ($exemptions === null) {
            return false;
        }

        // Owners match without needing role IDs
        if ($exemptions['admins'] && $this->administrators->includes($serverId, ['user' => ['id' => $authorId], 'roles' => $roleIds ?? []])) {
            return true;
        }

        if ($roleIds === null && $isEdit && ($exemptions['admins'] || $exemptions['roleIds'] !== [])) {
            if ($this->botClient === null) {
                Log::line("Skipped partial edit on server $serverId: member roles missing and no bot client to verify exemptions");
                return true;
            }

            try {
                $roleIds = $this->botClient->fetchMemberRoleIds($serverId, $authorId);
                $this->rememberMemberRoles($serverId, $authorId, $roleIds);
            } catch (RuntimeException $error) {
                Log::line("Skipped partial edit on server $serverId: could not verify member exemptions (" . strtok($error->getMessage(), "\n") . ')');
                return true;
            }
        }

        $effectiveRoles = $roleIds ?? [];

        if (array_intersect($effectiveRoles, $exemptions['roleIds']) !== []) {
            return true;
        }

        return $exemptions['admins'] && $this->administrators->includes($serverId, ['user' => ['id' => $authorId], 'roles' => $effectiveRoles]);
    }

    /** @param list<string> $roleIds */
    public function rememberMemberRoles(string $serverId, string $authorId, array $roleIds, ?float $now = null): void
    {
        $key = $serverId . ':' . $authorId;
        unset($this->memberRoles[$key]);
        $this->memberRoles[$key] = [
            'roles' => array_values($roleIds),
            'expiresAt' => ($now ?? microtime(true)) + self::MEMBER_ROLES_TTL_SECONDS,
        ];

        while (count($this->memberRoles) > self::MEMBER_ROLES_CACHE_SIZE) {
            array_shift($this->memberRoles);
        }
    }

    /** @return list<string>|null */
    public function lookupMemberRoles(string $serverId, string $authorId, ?float $now = null): ?array
    {
        $key = $serverId . ':' . $authorId;

        if (!isset($this->memberRoles[$key])) {
            return null;
        }

        $entry = $this->memberRoles[$key];
        unset($this->memberRoles[$key]);

        if ($entry['expiresAt'] <= ($now ?? microtime(true))) {
            return null;
        }

        $this->memberRoles[$key] = $entry;

        return $entry['roles'];
    }

    /**
     * GUILD_CREATE comes after every login too, so this is not "the bot was just added" but "the server has no channel".
     * That covers a bot added while offline, and a server that gets the bot back keeps its old settings.
     */
    private function createFirstChannel(string $serverId, array $guild): void
    {
        $channel = $this->defaultChannel($guild);

        // without a channel the bot can see there is nothing to choose; the panel can set one later
        if ($channel === null) {
            return;
        }

        $this->channels()->createFirst(
            self::PLATFORM,
            $serverId,
            $channel['id'],
            $channel['name'],
            $this->defaults['model'],
            ($guild['preferred_locale'] ?? null) === 'pl' ? 'pl' : 'en',
            $this->defaults['rules'],
        );
    }

    /**
     * The system channel, where Discord greets new members, or else the first text channel in the order of the sidebar.
     * Only a channel the bot can see counts.
     *
     * @return array{id: string, name: string}|null
     */
    private function defaultChannel(array $guild): ?array
    {
        $channels = DiscordChannels::visibleText(
            $guild,
            $this->botMember($guild),
            is_array($guild['channels'] ?? null) ? $guild['channels'] : [],
        );

        foreach ($channels as $channel) {
            if ($channel['id'] === ($guild['system_channel_id'] ?? null)) {
                return $channel;
            }
        }

        return $channels[0] ?? null;
    }

    /** The bot as a member of the server, with its roles. GUILD_CREATE always includes it. */
    private function botMember(array $guild): array
    {
        foreach (is_array($guild['members'] ?? null) ? $guild['members'] : [] as $member) {
            if (is_array($member) && $this->botUserId !== null && ($member['user']['id'] ?? null) === $this->botUserId) {
                return $member;
            }
        }

        // should it ever be missing, the bot is judged by @everyone alone
        return ['user' => ['id' => $this->botUserId], 'roles' => []];
    }

    private function servers(): ServerRepository
    {
        return $this->servers ?? throw new RuntimeException('A server event came before READY');
    }

    private function channels(): ChannelRepository
    {
        return $this->channels ?? throw new RuntimeException('A server event came before READY');
    }

    // the server is down at Discord for a while, but the bot is still on it
    private static function isOutage(array $data): bool
    {
        return ($data['unavailable'] ?? false) === true;
    }
}
