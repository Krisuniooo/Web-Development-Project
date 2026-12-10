<?php

declare(strict_types=1);

namespace App\Repository;

use App\Model\Channel;
use App\Model\ChannelRule;
use PDO;
use Throwable;

final class ChannelRepository
{
    // the places for channels on one server, as the CHECK on channels.slot in the first migration allows
    public const SLOTS = [1, 2];

    public function __construct(private PDO $pdo)
    {
    }

    /** @return list<Channel> the server's channels, in the order of their slots */
    public function findForServer(string $platform, string $platformServerId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT channels.* FROM channels JOIN servers ON servers.id = channels.server_id
             WHERE servers.platform = :platform AND servers.platform_server_id = :platform_server_id
             ORDER BY channels.slot',
        );
        $statement->execute([
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
        ]);

        return array_map(fn(array $row): Channel => new Channel(
            (int) $row['id'],
            (int) $row['slot'],
            $row['platform_channel_id'],
            $row['name'],
            $row['model'],
            $row['language'],
            $row['status'],
            (int) ($row['timeout_seconds'] ?? Channel::DEFAULT_TIMEOUT_SECONDS),
            (int) ($row['escalation_after'] ?? Channel::DEFAULT_ESCALATION_AFTER),
            (int) ($row['escalation_window_minutes'] ?? Channel::DEFAULT_ESCALATION_WINDOW_MINUTES),
        ), $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function setLanguage(int $channelId, string $language): void
    {
        $statement = $this->pdo->prepare('UPDATE channels SET language = :language WHERE id = :id');
        $statement->execute([
            'language' => $language,
            'id' => $channelId,
        ]);
    }

    /** The database turns down a model that does not go with the channel's language, such as pico with Polish. */
    public function setModel(int $channelId, string $model): void
    {
        $statement = $this->pdo->prepare('UPDATE channels SET model = :model WHERE id = :id');
        $statement->execute([
            'model' => $model,
            'id' => $channelId,
        ]);
    }

    public function setStatus(int $channelId, string $status): void
    {
        $statement = $this->pdo->prepare('UPDATE channels SET status = :status WHERE id = :id');
        $statement->execute([
            'status' => $status,
            'id' => $channelId,
        ]);
    }

    /** Adds one to the messages the bot checked on the channel today (UTC). */
    public function countCheck(int $channelId): void
    {
        $statement = $this->pdo->prepare(
            "INSERT INTO channel_checks (channel_id, day, checked)
             VALUES (:channel_id, CAST(now() AT TIME ZONE 'UTC' AS DATE), 1)
             ON CONFLICT (channel_id, day) DO UPDATE SET checked = channel_checks.checked + 1",
        );
        $statement->execute(['channel_id' => $channelId]);
    }

    /**
     * How many messages the bot checked on each channel of the server in the last $days UTC days, today included.
     *
     * @return array<int, int> by the channel's id; a channel with no check is left out
     */
    public function countChecksByChannel(string $platform, string $platformServerId, int $days): array
    {
        $statement = $this->pdo->prepare(
            "SELECT channel_checks.channel_id, SUM(channel_checks.checked) FROM channel_checks
             JOIN channels ON channels.id = channel_checks.channel_id
             JOIN servers ON servers.id = channels.server_id
             WHERE servers.platform = :platform AND servers.platform_server_id = :platform_server_id
               AND channel_checks.day >= CAST(now() AT TIME ZONE 'UTC' AS DATE) - (CAST(:days AS INTEGER) - 1)
             GROUP BY channel_checks.channel_id",
        );
        $statement->bindValue('platform', $platform);
        $statement->bindValue('platform_server_id', $platformServerId);
        $statement->bindValue('days', max(1, $days), PDO::PARAM_INT);
        $statement->execute();

        return array_map('intval', $statement->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** @return array<string, ChannelRule> the channel's rules by category */
    public function findRules(int $channelId): array
    {
        $statement = $this->pdo->prepare('SELECT category, level, action FROM channel_rules WHERE channel_id = :channel_id');
        $statement->execute(['channel_id' => $channelId]);
        $rules = [];

        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rules[$row['category']] = new ChannelRule($channelId, $row['category'], $row['level'], $row['action']);
        }

        return $rules;
    }

    /**
     * Saves the given rules (and optional timeout / escalation settings for the channel) together or not at all,
     * adding the rules a channel does not have yet.
     *
     * @param list<ChannelRule> $rules
     */
    public function saveRules(
        array $rules,
        ?int $timeoutSeconds = null,
        ?int $escalationAfter = null,
        ?int $escalationWindowMinutes = null,
    ): void {
        $this->pdo->beginTransaction();

        try {
            $statement = $this->pdo->prepare(
                'INSERT INTO channel_rules (channel_id, category, level, action) VALUES (:channel_id, :category, :level, :action)
                 ON CONFLICT (channel_id, category) DO UPDATE SET level = EXCLUDED.level, action = EXCLUDED.action',
            );

            foreach ($rules as $rule) {
                $statement->execute([
                    'channel_id' => $rule->getChannelId(),
                    'category' => $rule->getCategory(),
                    'level' => $rule->getLevel(),
                    'action' => $rule->getAction(),
                ]);
            }

            if ($rules !== []) {
                $channelUpdates = [];
                $channelParams = ['id' => $rules[0]->getChannelId()];

                if ($timeoutSeconds !== null) {
                    $channelUpdates[] = 'timeout_seconds = :timeout_seconds';
                    $channelParams['timeout_seconds'] = $timeoutSeconds;
                }

                if ($escalationAfter !== null) {
                    $channelUpdates[] = 'escalation_after = :escalation_after';
                    $channelParams['escalation_after'] = $escalationAfter;
                }

                if ($escalationWindowMinutes !== null) {
                    $channelUpdates[] = 'escalation_window_minutes = :escalation_window_minutes';
                    $channelParams['escalation_window_minutes'] = $escalationWindowMinutes;
                }

                if ($channelUpdates !== []) {
                    $update = $this->pdo->prepare('UPDATE channels SET ' . implode(', ', $channelUpdates) . ' WHERE id = :id');
                    $update->execute($channelParams);
                }
            }

            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $error;
        }
    }

    /**
     * Points a slot at another channel of the same server; the language, model, rules and status stay.
     * The database turns it down when the other channel is already connected.
     */
    public function setPlatformChannel(int $channelId, string $platformChannelId, string $name): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE channels SET platform_channel_id = :platform_channel_id, name = :name WHERE id = :id',
        );
        $statement->execute([
            'platform_channel_id' => $platformChannelId,
            'name' => $name,
            'id' => $channelId,
        ]);
    }

    /** Removes a channel along with its rules, check counts and moderation events (ON DELETE CASCADE). */
    public function delete(int $channelId): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM channels WHERE id = :id');
        $statement->execute(['id' => $channelId]);

        return $statement->rowCount() === 1;
    }

    /**
     * What the bot needs to check a message from this channel and act on it, or null when it does not moderate it:
     * the server was removed, the channel is not saved for this server, or it is paused.
     *
     * @return array{
     *     channelId: int,
     *     name: string,
     *     model: string,
     *     language: string,
     *     timeoutSeconds: int,
     *     escalationAfter: int,
     *     escalationWindowMinutes: int,
     *     rules: array<string, array{level: string, action: string}>,
     * }|null
     *     rules by category
     */
    public function moderationSettings(string $platform, string $platformServerId, string $platformChannelId): ?array
    {
        $statement = $this->pdo->prepare(
            "SELECT channels.id, channels.name, channels.model, channels.language,
                    channels.timeout_seconds, channels.escalation_after, channels.escalation_window_minutes,
                    channel_rules.category, channel_rules.level, channel_rules.action
             FROM channels JOIN servers ON servers.id = channels.server_id
             LEFT JOIN channel_rules ON channel_rules.channel_id = channels.id
             WHERE servers.platform = :platform AND servers.platform_server_id = :platform_server_id
               AND servers.status = 'active'
               AND channels.platform_channel_id = :platform_channel_id AND channels.status = 'active'",
        );
        $statement->execute([
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
            'platform_channel_id' => $platformChannelId,
        ]);
        // one row for each rule of the channel
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        if ($rows === []) {
            return null;
        }

        $rules = [];

        foreach ($rows as $row) {
            // a channel without rules still comes back once, with no category
            if ($row['category'] !== null) {
                $rules[$row['category']] = ['level' => $row['level'], 'action' => $row['action']];
            }
        }

        return [
            'channelId' => (int) $rows[0]['id'],
            'name' => $rows[0]['name'],
            'model' => $rows[0]['model'],
            'language' => $rows[0]['language'],
            'timeoutSeconds' => (int) ($rows[0]['timeout_seconds'] ?? Channel::DEFAULT_TIMEOUT_SECONDS),
            'escalationAfter' => (int) ($rows[0]['escalation_after'] ?? Channel::DEFAULT_ESCALATION_AFTER),
            'escalationWindowMinutes' => (int) ($rows[0]['escalation_window_minutes'] ?? Channel::DEFAULT_ESCALATION_WINDOW_MINUTES),
            'rules' => $rules,
        ];
    }

    /**
     * The ids on the platform of the channels the bot moderates now: not paused, on a server the bot is on.
     * A bot that listens to chats, such as Twitch's, asks for them to know which chats to follow.
     *
     * @return list<string>
     */
    public function activeChannelIds(string $platform): array
    {
        $statement = $this->pdo->prepare(
            "SELECT channels.platform_channel_id FROM channels JOIN servers ON servers.id = channels.server_id
             WHERE servers.platform = :platform AND servers.status = 'active' AND channels.status = 'active'
             ORDER BY channels.id",
        );
        $statement->execute(['platform' => $platform]);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    /** The language of the server's first channel, or null while the server has no channel. */
    public function firstLanguage(string $platform, string $platformServerId): ?string
    {
        $statement = $this->pdo->prepare(
            'SELECT channels.language FROM channels JOIN servers ON servers.id = channels.server_id
             WHERE servers.platform = :platform AND servers.platform_server_id = :platform_server_id
             ORDER BY channels.slot LIMIT 1',
        );
        $statement->execute([
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
        ]);
        $language = $statement->fetchColumn();

        return is_string($language) ? $language : null;
    }

    /**
     * Adds the first channel of a server with its rules, unless the server already has a channel.
     * Returns whether it added one.
     *
     * @param array<string, array{level: string, action: string}> $rules by category
     */
    public function createFirst(
        string $platform,
        string $platformServerId,
        string $platformChannelId,
        string $name,
        string $model,
        string $language,
        array $rules,
    ): bool {
        return $this->insertWithRules(
            'INSERT INTO channels (server_id, slot, platform_channel_id, name, model, language)
             SELECT id, :slot, :platform_channel_id, :name, :model, :language FROM servers
             WHERE platform = :platform AND platform_server_id = :platform_server_id
               AND NOT EXISTS (SELECT 1 FROM channels WHERE channels.server_id = servers.id)
             RETURNING id',
            [
                'slot' => self::SLOTS[0],
                'platform_channel_id' => $platformChannelId,
                'name' => $name,
                'model' => $model,
                'language' => $language,
                'platform' => $platform,
                'platform_server_id' => $platformServerId,
            ],
            $rules,
        );
    }

    /**
     * Saves the server as active and adds its first channel with its rules, all together or nothing: a server that is
     * its own only chat (a Twitch channel) is connected from the panel, before the bot has a row for it. A server that
     * already has its channel keeps it and is only made active again.
     *
     * @param array<string, array{level: string, action: string}> $rules by category
     */
    public function createFirstWithServer(
        string $platform,
        string $platformServerId,
        string $serverName,
        string $platformChannelId,
        string $name,
        string $model,
        string $language,
        array $rules,
    ): void {
        $this->pdo->beginTransaction();

        try {
            (new ServerRepository($this->pdo))->saveActive($platform, $platformServerId, $serverName);
            $this->createFirst($platform, $platformServerId, $platformChannelId, $name, $model, $language, $rules);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $error;
        }
    }

    /**
     * Adds a channel of a server with its rules in the given slot. Returns whether it added one.
     * The database turns it down when the slot or the channel is already taken.
     *
     * @param array<string, array{level: string, action: string}> $rules by category
     */
    public function add(
        string $platform,
        string $platformServerId,
        int $slot,
        string $platformChannelId,
        string $name,
        string $model,
        string $language,
        array $rules,
    ): bool {
        return $this->insertWithRules(
            'INSERT INTO channels (server_id, slot, platform_channel_id, name, model, language)
             SELECT id, :slot, :platform_channel_id, :name, :model, :language FROM servers
             WHERE platform = :platform AND platform_server_id = :platform_server_id
             RETURNING id',
            [
                'slot' => $slot,
                'platform_channel_id' => $platformChannelId,
                'name' => $name,
                'model' => $model,
                'language' => $language,
                'platform' => $platform,
                'platform_server_id' => $platformServerId,
            ],
            $rules,
        );
    }

    /**
     * Runs an INSERT of one channel that returns its id, then adds the channel's rules.
     * Returns whether the INSERT added a channel.
     *
     * @param array<string, array{level: string, action: string}> $rules by category
     */
    private function insertWithRules(string $insert, array $parameters, array $rules): bool
    {
        // the channel and its rules are saved together or not at all; reuse an outer transaction when the caller opened one
        $ownTransaction = !$this->pdo->inTransaction();

        if ($ownTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            $statement = $this->pdo->prepare($insert);
            $statement->execute($parameters);
            $channelId = $statement->fetchColumn();

            if ($channelId !== false) {
                $rule = $this->pdo->prepare(
                    'INSERT INTO channel_rules (channel_id, category, level, action) VALUES (:channel_id, :category, :level, :action)',
                );

                foreach ($rules as $category => $settings) {
                    $rule->execute([
                        'channel_id' => $channelId,
                        'category' => $category,
                        'level' => $settings['level'],
                        'action' => $settings['action'],
                    ]);
                }
            }

            if ($ownTransaction) {
                $this->pdo->commit();
            }

            return $channelId !== false;
        } catch (Throwable $error) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $error;
        }
    }
}
