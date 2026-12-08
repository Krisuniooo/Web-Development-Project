<?php

declare(strict_types=1);

use App\Config;
use App\Database;
use App\Model\ChannelRule;
use App\Model\ModerationEvent;
use App\Repository\AdminUserRepository;
use App\Repository\BotAccountRepository;
use App\Repository\ChannelRepository;
use App\Repository\ModerationEventRepository;
use App\Repository\ServerRepository;
use App\Repository\ServiceStatusRepository;
use App\Secrets;
use App\Service\AdminAuth;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

// Seeds deterministic Discord and Twitch servers, channels, bot heartbeats, bot account, and sample
// moderation events into the isolated E2E test database.

$pdo = (new Database())->connect();
$servers = new ServerRepository($pdo);
$channels = new ChannelRepository($pdo);
$status = new ServiceStatusRepository($pdo);
$defaults = Config::load('channel-defaults');

// --- Discord fixture: Test Guild + #general + 3 sample events ---
$discordServerId = '300000000000000003';
$discordChannelId = '500000000000000001';

$servers->saveActive('discord', $discordServerId, 'Test Guild');
$status->report(ServiceStatusRepository::bot('discord'));
$channels->createFirst('discord', $discordServerId, $discordChannelId, 'general', $defaults['model'], 'en', $defaults['rules']);

$connected = $channels->findForServer('discord', $discordServerId);
$channel = $connected[0];
$channels->countCheck($channel->getId());
$channels->countCheck($channel->getId());
$channels->countCheck($channel->getId());

$events = new ModerationEventRepository($pdo);

if ($events->findForServer('discord', $discordServerId, null, 1) === []) {
    $events->add(new ModerationEvent(
        null,
        $channel->getId(),
        $discordChannelId,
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
        $discordChannelId,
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
        $discordChannelId,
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

// --- Twitch fixture: authorized bot account + FriendStream (where bot is NOT yet a moderator) ---
$secrets = Secrets::fromEnvironment();
(new BotAccountRepository($pdo))->save(
    'twitch',
    '800000001',
    'ChatWardenBot',
    $secrets->seal('fake-twitch-bot-refresh'),
    $secrets->seal('fake-twitch-bot-access'),
    time() + 14400,
);
$status->report(ServiceStatusRepository::bot('twitch'));

$twitchModChannelId = '900000002';
$servers->saveActive('twitch', $twitchModChannelId, 'FriendStream');
$channels->createFirst('twitch', $twitchModChannelId, $twitchModChannelId, 'FriendStream', $defaults['model'], 'en', $defaults['rules']);
// Mark bot_is_moderator = false on FriendStream so E2E verifies the /mod warning banners on Overview and Channels
$servers->saveBotModerator('twitch', []);

// Standalone /admin account (independent of Discord/Twitch OAuth)
(new AdminUserRepository($pdo))->upsert('admin', AdminAuth::hashPassword('TestAdmin123!'));

echo "Seeded E2E database successfully.\n";
