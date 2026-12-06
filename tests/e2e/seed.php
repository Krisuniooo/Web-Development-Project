<?php

declare(strict_types=1);

use App\Config;
use App\Database;
use App\Model\ChannelRule;
use App\Model\ModerationEvent;
use App\Repository\ChannelRepository;
use App\Repository\ModerationEventRepository;
use App\Repository\ServerRepository;
use App\Repository\ServiceStatusRepository;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

// Seeds deterministic Discord server, channel, bot heartbeat, and sample moderation events into the isolated
// E2E test database so Overview charts, Channels, Limits, and Logs all render realistic data.

$pdo = (new Database())->connect();
$serverId = '300000000000000003';
$channelPlatformId = '500000000000000001';

(new ServerRepository($pdo))->saveActive('discord', $serverId, 'Test Guild');
(new ServiceStatusRepository($pdo))->report(ServiceStatusRepository::bot('discord'));

$channels = new ChannelRepository($pdo);
$defaults = Config::load('channel-defaults');
$channels->createFirst('discord', $serverId, $channelPlatformId, 'general', $defaults['model'], 'en', $defaults['rules']);

$connected = $channels->findForServer('discord', $serverId);
$channel = $connected[0];
$channels->countCheck($channel->getId());
$channels->countCheck($channel->getId());
$channels->countCheck($channel->getId());

$events = new ModerationEventRepository($pdo);

if ($events->findForServer('discord', $serverId, null, 1) === []) {
    $events->add(new ModerationEvent(
        null,
        $channel->getId(),
        $channelPlatformId,
        'general',
        '600000000000000001',
        '700000000000000001',
        'ChatterOne',
        'profanity',
        'balanced',
        'basal-mini',
        ChannelRule::ACTION_DELETE,
        'This sample message had a badword in it.',
        0.93,
    ));
    $events->add(new ModerationEvent(
        null,
        $channel->getId(),
        $channelPlatformId,
        'general',
        '600000000000000002',
        '700000000000000001',
        'ChatterOne',
        'harassment',
        'balanced',
        'basal-mini',
        ChannelRule::ACTION_TIMEOUT,
        'Sample repeat insult message.',
        0.89,
    ));
    $events->add(new ModerationEvent(
        null,
        $channel->getId(),
        $channelPlatformId,
        'general',
        '600000000000000003',
        '700000000000000002',
        'GamerTwo',
        'harassment',
        'strict',
        'basal-mini',
        ChannelRule::ACTION_FLAG,
        'this boss killed me again',
        0.76,
    ));
}

echo "Seeded E2E database successfully.\n";
