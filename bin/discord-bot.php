<?php

declare(strict_types=1);

use App\Config;
use App\Database;
use App\Discord\DiscordBotClient;
use App\Discord\DiscordClient;
use App\Discord\DiscordEvents;
use App\Discord\DiscordGateway;
use App\Discord\DiscordModerator;
use App\Moderation\ModerationQueue;
use App\Moderation\PendingRequests;
use App\Repository\ServiceStatusRepository;

require_once dirname(__DIR__) . '/vendor/autoload.php';

// Exit code 0 means the bot stopped on purpose, so Docker does not start it again.
// A crash ends with another code, and then Docker does.

$token = trim((string) getenv('DISCORD_BOT_TOKEN'));

if ($token === '') {
    fwrite(STDERR, "The bot is off: DISCORD_BOT_TOKEN is empty. Copy the token from the Discord Developer Portal (Bot > Reset Token) into .env\n");
    exit(0);
}

try {
    // the database settings are checked here, the connections open after logging in to Discord
    $database = new Database();
    // the questions to the model and the deletions on Discord, which the Gateway connection never waits for
    $requests = new PendingRequests();
    $botClient = new DiscordBotClient($token, DiscordClient::apiUrl());
    $moderator = new DiscordModerator(
        $requests,
        $botClient,
        $database,
    );
    $queue = new ModerationQueue($requests, $moderator->act(...), $moderator->countChecked(...));
    $queue->warmUp(array_keys(Config::load('moderation')));
    $events = new DiscordEvents($database, $queue, $botClient);
    $gateway = new DiscordGateway(
        $token,
        // Discord's own address, or a fake one for tests
        getenv('DISCORD_GATEWAY_URL') ?: DiscordGateway::URL,
        $events->handle(...),
        // between events: the report for the panel and the queue; an idle queue still wakes the bot in time for the next report
        function () use ($events, $queue): float {
            $events->reportAlive();

            return min($queue->tick() ?? ServiceStatusRepository::REPORT_SECONDS, ServiceStatusRepository::REPORT_SECONDS);
        },
    );
    $gateway->run();
} catch (RuntimeException $error) {
    fwrite(STDERR, 'The bot stopped: ' . $error->getMessage() . "\n");
    exit(0);
}
