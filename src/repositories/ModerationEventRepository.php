<?php

declare(strict_types=1);

namespace App\Repository;

use App\Model\ModerationEvent;
use DateTimeImmutable;
use PDO;

final class ModerationEventRepository
{
    // how long the text and the author of a moderated message are kept; bin/cleanup.php removes them after that,
    // and the rest of the event stays for statistics
    public const KEEP_CONTENT_DAYS = 30;

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * The events from the channels of one server, newest first; with $beforeId only those older than that event.
     * A channel, a category, an action or $onlyWrong narrows the list to matching events.
     *
     * @return list<ModerationEvent>
     */
    public function findForServer(
        string $platform,
        string $platformServerId,
        ?int $beforeId,
        int $limit,
        ?string $platformChannelId = null,
        ?string $category = null,
        ?string $action = null,
        bool $onlyWrong = false,
    ): array {
        $conditions = ['servers.platform = :platform', 'servers.platform_server_id = :platform_server_id'];
        $parameters = ['platform' => $platform, 'platform_server_id' => $platformServerId, 'limit' => $limit];

        // each of these joins the query only when it was asked for
        $optional = [
            'before_id' => ['moderation_events.id < :before_id', $beforeId],
            'platform_channel_id' => ['moderation_events.platform_channel_id = :platform_channel_id', $platformChannelId],
            'category' => ['moderation_events.category = CAST(:category AS moderation_category)', $category],
            'action' => ['moderation_events.action = CAST(:action AS moderation_action)', $action],
        ];

        foreach ($optional as $name => [$condition, $value]) {
            if ($value !== null) {
                $conditions[] = $condition;
                $parameters[$name] = $value;
            }
        }

        if ($onlyWrong) {
            $conditions[] = 'moderation_events.is_wrong = TRUE';
        }

        $statement = $this->pdo->prepare(
            'SELECT moderation_events.* FROM moderation_events
             JOIN channels ON channels.id = moderation_events.channel_id
             JOIN servers ON servers.id = channels.server_id
             WHERE ' . implode(' AND ', $conditions) . '
             ORDER BY moderation_events.id DESC LIMIT :limit',
        );

        foreach ($parameters as $name => $value) {
            $statement->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        $statement->execute();

        return array_map($this->toEvent(...), $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * One event with the server of its channel, so the caller can tell a missing event from one of another server.
     *
     * @return array{event: ModerationEvent, platform: string, platformServerId: string}|null
     */
    public function findWithServer(int $id): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT moderation_events.*, servers.platform, servers.platform_server_id FROM moderation_events
             JOIN channels ON channels.id = moderation_events.channel_id
             JOIN servers ON servers.id = channels.server_id
             WHERE moderation_events.id = :id',
        );
        $statement->bindValue('id', $id, PDO::PARAM_INT);
        $statement->execute();
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : [
            'event' => $this->toEvent($row),
            'platform' => $row['platform'],
            'platformServerId' => $row['platform_server_id'],
        ];
    }

    /**
     * What the bot did on one server in the last $days days: the actions done and failed,
     * the done ones by channel, and every broken rule by category, whether its action worked or not.
     *
     * @return array{acted: int, failed: int, actedByChannel: array<int, int>, byCategory: array<string, int>}
     */
    public function summarize(string $platform, string $platformServerId, int $days): array
    {
        $statement = $this->pdo->prepare(
            "SELECT moderation_events.channel_id, CAST(moderation_events.category AS TEXT) AS category,
                    moderation_events.failure IS NULL AS is_done, count(*) AS events
             FROM moderation_events
             JOIN channels ON channels.id = moderation_events.channel_id
             JOIN servers ON servers.id = channels.server_id
             WHERE servers.platform = :platform AND servers.platform_server_id = :platform_server_id
               AND moderation_events.created_at >= CAST(CAST(now() AT TIME ZONE 'UTC' AS DATE) - (CAST(:days AS INTEGER) - 1) AS TIMESTAMP) AT TIME ZONE 'UTC'
             GROUP BY 1, 2, 3",
        );
        $statement->bindValue('platform', $platform);
        $statement->bindValue('platform_server_id', $platformServerId);
        $statement->bindValue('days', max(1, $days), PDO::PARAM_INT);
        $statement->execute();

        $summary = ['acted' => 0, 'failed' => 0, 'actedByChannel' => [], 'byCategory' => []];

        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $events = (int) $row['events'];
            $summary['byCategory'][$row['category']] = ($summary['byCategory'][$row['category']] ?? 0) + $events;

            if ($row['is_done']) {
                $summary['acted'] += $events;
                $channelId = (int) $row['channel_id'];
                $summary['actedByChannel'][$channelId] = ($summary['actedByChannel'][$channelId] ?? 0) + $events;
            } else {
                $summary['failed'] += $events;
            }
        }

        return $summary;
    }

    /**
     * How many messages the bot successfully blocked (deleted or timed out) or flagged on each UTC day
     * of the last $days days (today included), oldest first, with zero for quiet days so a chart has no gaps.
     *
     * @return list<array{day: string, deleted: int, flagged: int}>
     */
    public function actionsByDay(string $platform, string $platformServerId, int $days): array
    {
        $statement = $this->pdo->prepare(
            "WITH bounds AS (
                 SELECT CAST(now() AT TIME ZONE 'UTC' AS DATE) AS today,
                        CAST(now() AT TIME ZONE 'UTC' AS DATE) - (CAST(:days AS INTEGER) - 1) AS first_day
             ),
             days AS (
                 SELECT generate_series(bounds.first_day, bounds.today, INTERVAL '1 day')::date AS day
                 FROM bounds
             ),
             counts AS (
                 SELECT CAST(moderation_events.created_at AT TIME ZONE 'UTC' AS DATE) AS day,
                        count(*) FILTER (WHERE moderation_events.action IN ('delete', 'timeout')) AS deleted,
                        count(*) FILTER (WHERE moderation_events.action = 'flag') AS flagged
                 FROM moderation_events
                 JOIN channels ON channels.id = moderation_events.channel_id
                 JOIN servers ON servers.id = channels.server_id
                 CROSS JOIN bounds
                 WHERE servers.platform = :platform
                   AND servers.platform_server_id = :platform_server_id
                   AND moderation_events.action IN ('delete', 'timeout', 'flag')
                   AND moderation_events.failure IS NULL
                   AND moderation_events.created_at >= CAST(bounds.first_day AS TIMESTAMP) AT TIME ZONE 'UTC'
                 GROUP BY 1
             )
             SELECT to_char(days.day, 'YYYY-MM-DD') AS day,
                    COALESCE(counts.deleted, 0) AS deleted,
                    COALESCE(counts.flagged, 0) AS flagged
             FROM days
             LEFT JOIN counts ON counts.day = days.day
             ORDER BY days.day",
        );
        $statement->bindValue('platform', $platform);
        $statement->bindValue('platform_server_id', $platformServerId);
        $statement->bindValue('days', max(1, $days), PDO::PARAM_INT);
        $statement->execute();

        return array_map(fn(array $row): array => [
            'day' => $row['day'],
            'deleted' => (int) $row['deleted'],
            'flagged' => (int) $row['flagged'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The authors who broke the rules most often on one server in the last $days days, with the name they used last
     * and the rule they broke most. Decisions marked wrong by a moderator and authors removed by bin/cleanup.php
     * after KEEP_CONTENT_DAYS no longer count.
     * With $authorPlatformId only that author, as a list of one, or of none when they broke no rule then.
     *
     * @return list<array{id: string, name: string, events: int, category: string}>
     */
    public function topAuthors(
        string $platform,
        string $platformServerId,
        int $days,
        int $limit,
        ?string $authorPlatformId = null,
    ): array {
        $statement = $this->pdo->prepare(
            "SELECT moderation_events.author_platform_id AS id,
                    (array_agg(moderation_events.author_name ORDER BY moderation_events.id DESC))[1] AS name,
                    count(*) AS events,
                    CAST(mode() WITHIN GROUP (ORDER BY moderation_events.category) AS TEXT) AS category
             FROM moderation_events
             JOIN channels ON channels.id = moderation_events.channel_id
             JOIN servers ON servers.id = channels.server_id
             WHERE servers.platform = :platform AND servers.platform_server_id = :platform_server_id
               AND moderation_events.author_platform_id IS NOT NULL
               AND NOT moderation_events.is_wrong
               AND moderation_events.created_at >= CAST(CAST(now() AT TIME ZONE 'UTC' AS DATE) - (CAST(:days AS INTEGER) - 1) AS TIMESTAMP) AT TIME ZONE 'UTC'"
            . ($authorPlatformId === null ? '' : ' AND moderation_events.author_platform_id = :author_platform_id') . '
             GROUP BY moderation_events.author_platform_id
             ORDER BY events DESC, max(moderation_events.id) DESC
             LIMIT :limit',
        );
        $statement->bindValue('platform', $platform);
        $statement->bindValue('platform_server_id', $platformServerId);

        if ($authorPlatformId !== null) {
            $statement->bindValue('author_platform_id', $authorPlatformId);
        }

        $statement->bindValue('days', max(1, $days), PDO::PARAM_INT);
        $statement->bindValue('limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return array_map(fn(array $row): array => [
            'id' => $row['id'],
            'name' => $row['name'],
            'events' => (int) $row['events'],
            'category' => $row['category'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * How many enforced offences (delete or timeout) an author has on one channel within the last $windowMinutes minutes,
     * used to escalate repeat offenders. Observe-only flags and decisions marked wrong by a moderator do not count.
     */
    public function countRecentByAuthor(int $channelId, string $authorPlatformId, int $windowMinutes): int
    {
        $statement = $this->pdo->prepare(
            "SELECT count(*)
             FROM moderation_events
             WHERE channel_id = :channel_id
               AND author_platform_id = :author_platform_id
               AND action IN ('delete', 'timeout')
               AND NOT is_wrong
               AND created_at > now() - make_interval(mins => :minutes)",
        );
        $statement->bindValue('channel_id', $channelId, PDO::PARAM_INT);
        $statement->bindValue('author_platform_id', $authorPlatformId);
        $statement->bindValue('minutes', $windowMinutes, PDO::PARAM_INT);
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    /**
     * Marks or unmarks one event as a wrong decision (false positive), scoped strictly to the chosen server.
     * Returns whether a matching event was updated.
     */
    public function setWrong(int $eventId, string $platform, string $platformServerId, bool $isWrong): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE moderation_events
             SET is_wrong = :is_wrong,
                 marked_wrong_at = CASE WHEN :is_wrong_ts THEN now() ELSE NULL END
             FROM channels
             JOIN servers ON servers.id = channels.server_id
             WHERE moderation_events.id = :id
               AND moderation_events.channel_id = channels.id
               AND servers.platform = :platform
               AND servers.platform_server_id = :platform_server_id',
        );
        $statement->bindValue('id', $eventId, PDO::PARAM_INT);
        $statement->bindValue('is_wrong', $isWrong, PDO::PARAM_BOOL);
        $statement->bindValue('is_wrong_ts', $isWrong, PDO::PARAM_BOOL);
        $statement->bindValue('platform', $platform);
        $statement->bindValue('platform_server_id', $platformServerId);
        $statement->execute();

        return $statement->rowCount() === 1;
    }

    /**
     * Decisions marked wrong by moderators whose message text has not been stripped yet, newest first,
     * for exporting false positives to tune questions and thresholds (bin/export-feedback.php).
     *
     * @return list<array{id: int, text: string, category: string, level: string, model: string, score: ?float, language: string}>
     */
    public function findWrongWithContent(?string $language = null, ?string $model = null): array
    {
        $conditions = ['moderation_events.is_wrong = TRUE', 'moderation_events.content IS NOT NULL'];
        $params = [];

        if ($language !== null) {
            $conditions[] = 'COALESCE(moderation_events.language, channels.language) = CAST(:language AS chat_language)';
            $params['language'] = $language;
        }

        if ($model !== null) {
            $conditions[] = 'moderation_events.model = :model';
            $params['model'] = $model;
        }

        $statement = $this->pdo->prepare(
            'SELECT moderation_events.id,
                    moderation_events.content,
                    CAST(moderation_events.category AS TEXT) AS category,
                    CAST(moderation_events.level AS TEXT) AS level,
                    moderation_events.model,
                    moderation_events.score,
                    CAST(COALESCE(moderation_events.language, channels.language) AS TEXT) AS language
             FROM moderation_events
             JOIN channels ON channels.id = moderation_events.channel_id
             WHERE ' . implode(' AND ', $conditions) . '
             ORDER BY moderation_events.marked_wrong_at DESC NULLS LAST, moderation_events.id DESC',
        );
        $statement->execute($params);

        return array_map(fn(array $row): array => [
            'id' => (int) $row['id'],
            'text' => $row['content'],
            'category' => $row['category'],
            'level' => $row['level'],
            'model' => $row['model'],
            'score' => $row['score'] === null ? null : (float) $row['score'],
            'language' => $row['language'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Saves what the bot did about a message, or tried to do. */
    public function add(ModerationEvent $event): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO moderation_events (
                channel_id, platform_channel_id, channel_name, platform_message_id, author_platform_id, author_name,
                category, level, model, language, action, content, score, failure
             ) VALUES (
                :channel_id, :platform_channel_id, :channel_name, :platform_message_id, :author_platform_id, :author_name,
                :category, :level, :model, :language, :action, :content, :score, :failure
             )',
        );
        $statement->execute([
            'channel_id' => $event->getChannelId(),
            'platform_channel_id' => $event->getPlatformChannelId(),
            'channel_name' => $event->getChannelName(),
            'platform_message_id' => $event->getPlatformMessageId(),
            'author_platform_id' => $event->getAuthorPlatformId(),
            'author_name' => $event->getAuthorName(),
            'category' => $event->getCategory(),
            'level' => $event->getLevel(),
            'model' => $event->getModel(),
            'language' => $event->getLanguage(),
            'action' => $event->getAction(),
            'content' => $event->getContent(),
            'score' => $event->getScore(),
            'failure' => $event->getFailure(),
        ]);
    }

    /** Read-only count of events older than $days that still carry content or author details (used by bin/cleanup.php --dry-run). */
    public function countUnstrippedOlderThan(int $days): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*)
             FROM moderation_events
             WHERE created_at < now() - make_interval(days => :days)
               AND (content IS NOT NULL OR author_platform_id IS NOT NULL OR author_name IS NOT NULL)',
        );
        $statement->bindValue('days', max(1, $days), PDO::PARAM_INT);
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    /**
     * Removes the text and the author from the events older than $days; the rest stays for statistics.
     * Returns how many events it changed, which is none when run again.
     */
    public function stripOlderThan(int $days): int
    {
        $statement = $this->pdo->prepare(
            'UPDATE moderation_events SET content = NULL, author_platform_id = NULL, author_name = NULL
             WHERE created_at < now() - make_interval(days => :days)
               AND (content IS NOT NULL OR author_platform_id IS NOT NULL OR author_name IS NOT NULL)',
        );
        $statement->bindValue('days', max(1, $days), PDO::PARAM_INT);
        $statement->execute();

        return $statement->rowCount();
    }

    private function toEvent(array $row): ModerationEvent
    {
        return new ModerationEvent(
            (int) $row['id'],
            (int) $row['channel_id'],
            $row['platform_channel_id'],
            $row['channel_name'],
            $row['platform_message_id'],
            $row['author_platform_id'],
            $row['author_name'],
            $row['category'],
            $row['level'],
            $row['model'],
            $row['action'],
            $row['content'],
            $row['score'] === null ? null : (float) $row['score'],
            new DateTimeImmutable($row['created_at']),
            $row['failure'],
            (bool) ($row['is_wrong'] ?? false),
            is_string($row['language'] ?? null) ? $row['language'] : null,
        );
    }
}
