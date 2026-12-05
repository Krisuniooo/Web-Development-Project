<?php

declare(strict_types=1);

namespace App\Twitch;

use App\Database;
use App\Moderation\Moderator;
use App\Moderation\PendingRequests;
use CurlHandle;

/** The moderator of Twitch's messages: it deletes messages or times out authors as the bot's account. What it does is in Moderator. */
final class TwitchModerator extends Moderator
{
    public function __construct(
        PendingRequests $requests,
        private TwitchBotClient $twitch,
        Database $database,
    ) {
        parent::__construct($requests, $database);
    }

    protected function deleteRequest(string $channelId, string $messageId): CurlHandle
    {
        return $this->twitch->deleteMessageRequest($channelId, $messageId);
    }

    protected function checkDeleted(CurlHandle $request, ?string $response): void
    {
        $this->twitch->checkDeleted($request, $response);
    }

    protected function timeoutRequest(string $serverId, string $userId, int $durationSeconds, string $reason): CurlHandle
    {
        return $this->twitch->timeoutUserRequest($serverId, $userId, $durationSeconds, $reason);
    }

    protected function checkTimedOut(CurlHandle $request, ?string $response): void
    {
        $this->twitch->checkTimedOut($request, $response);
    }

    /** Twitch removes a chatter's recent messages automatically when timing them out. */
    protected function deletesMessageOnPunish(): bool
    {
        return true;
    }
}
