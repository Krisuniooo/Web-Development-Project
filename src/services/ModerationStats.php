<?php

declare(strict_types=1);

namespace App\Service;

use App\Config;
use App\Model\Channel;
use App\Repository\ChannelRepository;
use App\Repository\ModerationEventRepository;
use PDO;

/**
 * What the bot did on one server in the last days, counted the same way for the overview of the panel and for
 * the weekly report email: the messages it checked, the actions it took and those that failed, by channel and by rule.
 */
final class ModerationStats
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @return array{
     *     checked: int,
     *     acted: int,
     *     failed: int,
     *     channels: list<array{channel: Channel, checked: int, acted: int}>,
     *     categories: array<string, int>,
     * }
     */
    public function forServer(string $platform, string $serverId, int $days): array
    {
        $channels = new ChannelRepository($this->pdo);

        return self::combine(
            $channels->findForServer($platform, $serverId),
            $channels->countChecksByChannel($platform, $serverId, $days),
            (new ModerationEventRepository($this->pdo))->summarize($platform, $serverId, $days),
            array_keys(Config::load('channel-defaults')['rules']),
        );
    }

    /**
     * The numbers of forServer() from what the repositories answered.
     *
     * @param list<Channel> $channels the channels connected now
     * @param array<int, int> $checks the checked messages by the channel's id
     * @param array{acted: int, failed: int, actedByChannel: array<int, int>, byCategory: array<string, int>} $summary
     * @param list<string> $categories every rule, so one that nobody broke shows 0 and the list always looks the same
     * @return array{
     *     checked: int,
     *     acted: int,
     *     failed: int,
     *     channels: list<array{channel: Channel, checked: int, acted: int}>,
     *     categories: array<string, int>,
     * }
     */
    public static function combine(array $channels, array $checks, array $summary, array $categories): array
    {
        return [
            // the checks of a channel replaced since are gone with it, so the total is that of the channels now
            'checked' => array_sum($checks),
            'acted' => $summary['acted'],
            'failed' => $summary['failed'],
            'channels' => array_map(static fn(Channel $channel): array => [
                'channel' => $channel,
                'checked' => $checks[$channel->getId()] ?? 0,
                'acted' => $summary['actedByChannel'][$channel->getId()] ?? 0,
            ], $channels),
            'categories' => array_combine(
                $categories,
                array_map(static fn(string $category): int => $summary['byCategory'][$category] ?? 0, $categories),
            ),
        ];
    }
}
