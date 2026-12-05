<?php

declare(strict_types=1);

namespace App\Moderation;

use App\Config;
use App\Database;
use App\Log;
use App\Model\Channel;
use App\Model\ChannelRule;
use App\Model\ModerationEvent;
use App\Repository\ChannelRepository;
use App\Repository\ModerationEventRepository;
use CurlHandle;
use PDO;
use Throwable;

/**
 * Acts on a message that breaks a rule of its channel, the same on every platform: picks the rule with the strongest
 * action, runs that action without waiting (flag, delete or timeout) and saves the event once done or failed.
 * It also counts every message the model checked, so the panel can show that the bot works.
 * Each platform supplies the HTTP requests for deleting messages and timing out authors.
 */
abstract class Moderator
{
    // when a message breaks several rules, the strongest action wins
    private const STRENGTH = [
        ChannelRule::ACTION_FLAG => 1,
        ChannelRule::ACTION_DELETE => 2,
        ChannelRule::ACTION_TIMEOUT => 3,
    ];
    // the longest reason of a failed action that is kept
    private const FAILURE_LENGTH = 200;

    private ?PDO $pdo = null;

    public function __construct(
        private PendingRequests $requests,
        private Database $database,
    ) {
    }

    /** The deletion of a message on the platform, ready to send. */
    abstract protected function deleteRequest(string $channelId, string $messageId): CurlHandle;

    /** Throws with the platform's reason, such as a missing permission, when the deletion did not happen. */
    abstract protected function checkDeleted(CurlHandle $request, ?string $response): void;

    /** Times out the author on the platform for $durationSeconds, ready to send; $reason must never include message text. */
    abstract protected function timeoutRequest(string $serverId, string $userId, int $durationSeconds, string $reason): CurlHandle;

    /** Throws with the platform's reason, such as a missing permission or higher role, when the timeout did not happen. */
    abstract protected function checkTimedOut(CurlHandle $request, ?string $response): void;

    /** Whether timing out on this platform already deletes the author's offending message (true on Twitch, false on Discord). */
    protected function deletesMessageOnPunish(): bool
    {
        return false;
    }

    /**
     * Picks the winning category when a message breaks one or more rules: strongest action wins
     * (timeout > delete > flag), tie-broken by the highest model score.
     *
     * @param array<string, array{level: string, action: string}> $rules
     * @param array<string, float> $scores
     * @param non-empty-list<string> $broken
     */
    public static function pickCategory(array $rules, array $scores, array $broken): string
    {
        usort($broken, fn(string $a, string $b): int => [self::STRENGTH[$rules[$b]['action']] ?? 0, $scores[$b] ?? 0.0]
            <=> [self::STRENGTH[$rules[$a]['action']] ?? 0, $scores[$a] ?? 0.0]);

        return $broken[0];
    }

    /**
     * Escalates a "delete" action to "timeout" once the author reaches $escalationAfter offences
     * (including the current message) within the channel's rolling window. Observe-only "flag" stays "flag",
     * "timeout" stays "timeout", and $escalationAfter <= 0 disables escalation.
     */
    public static function resolveAction(string $baseAction, int $priorOffences, int $escalationAfter): string
    {
        if ($baseAction !== ChannelRule::ACTION_DELETE || $escalationAfter <= 0) {
            return $baseAction;
        }

        return max(0, $priorOffences) + 1 >= $escalationAfter ? ChannelRule::ACTION_TIMEOUT : $baseAction;
    }

    /**
     * @param array $message from ModerationQueue, with the settings of its channel
     * @param array<string, float> $scores
     * @param list<string> $broken the categories whose rule the message breaks
     */
    public function act(array $message, array $scores, array $broken): void
    {
        $settings = $message['settings'];
        $rules = $settings['rules'];
        $category = self::pickCategory($rules, $scores, $broken);
        $baseAction = $rules[$category]['action'];
        $escalationAfter = (int) ($settings['escalationAfter'] ?? Channel::DEFAULT_ESCALATION_AFTER);
        $escalationWindow = (int) ($settings['escalationWindowMinutes'] ?? Channel::DEFAULT_ESCALATION_WINDOW_MINUTES);
        $priorOffences = 0;

        // only query recent offences when escalation can actually upgrade this action (delete -> timeout)
        if ($baseAction === ChannelRule::ACTION_DELETE && $escalationAfter > 0) {
            $priorOffences = $this->recentOffences($settings['channelId'], $message['authorId'], $escalationWindow);
        }

        $action = self::resolveAction($baseAction, $priorOffences, $escalationAfter);
        $isEscalated = $action !== $baseAction;

        if ($action === ChannelRule::ACTION_FLAG) {
            Log::line(sprintf('Message %s flagged for %s', $message['id'], $category));
            $this->save($message, $category, ChannelRule::ACTION_FLAG, $scores[$category]);
            return;
        }

        if ($action === ChannelRule::ACTION_DELETE) {
            $this->sendAction(
                $this->deleteRequest($message['channelId'], $message['id']),
                $this->checkDeleted(...),
                $message,
                $category,
                ChannelRule::ACTION_DELETE,
                $scores[$category],
                'deleted',
                'not deleted',
            );
            return;
        }

        // on platforms like Discord, timing out does not remove the message itself, so delete the offending message too
        if (!$this->deletesMessageOnPunish()) {
            $this->deleteQuietly($message);
        }

        // audit log reason names the product and rule category only, never quoting chat text
        $appName = Config::load('app')['name'] ?? 'ChatWarden';
        $reason = $isEscalated ? "$appName: $category (repeat offence)" : "$appName: $category";
        $duration = (int) ($settings['timeoutSeconds'] ?? Channel::DEFAULT_TIMEOUT_SECONDS);
        $doneLabel = $isEscalated
            ? sprintf('timed out (%ds, escalated on offence #%d)', $duration, $priorOffences + 1)
            : "timed out ({$duration}s)";
        $this->sendAction(
            $this->timeoutRequest($message['serverId'], $message['authorId'], $duration, $reason),
            $this->checkTimedOut(...),
            $message,
            $category,
            ChannelRule::ACTION_TIMEOUT,
            $scores[$category],
            $doneLabel,
            'not timed out',
        );
    }

    /** Recent enforced offences for one author on this channel; falls back to 0 on DB error so moderation still acts. */
    private function recentOffences(int $channelId, string $authorId, int $windowMinutes): int
    {
        try {
            return (new ModerationEventRepository($this->pdo()))->countRecentByAuthor($channelId, $authorId, $windowMinutes);
        } catch (Throwable $error) {
            $this->pdo = null;
            Log::line(sprintf('Could not count recent offences for author %s: %s', $authorId, strtok($error->getMessage(), "\n")));
            return 0;
        }
    }

    /** Sends one moderation action asynchronously and logs + records the outcome (or platform refusal reason). */
    private function sendAction(
        CurlHandle $request,
        callable $check,
        array $message,
        string $category,
        string $action,
        float $score,
        string $doneLabel,
        string $failedLabel,
    ): void {
        $this->requests->send(
            $request,
            function (CurlHandle $done, ?string $response) use ($check, $message, $category, $action, $score, $doneLabel, $failedLabel): void {
                try {
                    $check($done, $response);
                } catch (Throwable $error) {
                    Log::line(sprintf('Message %s %s: %s', $message['id'], $failedLabel, $error->getMessage()));
                    // saved too, with the platform's reason, so the panel shows why the action failed
                    $this->save($message, $category, $action, $score, $error->getMessage());
                    return;
                }

                Log::line(sprintf('Message %s %s for %s', $message['id'], $doneLabel, $category));
                $this->save($message, $category, $action, $score);
            },
        );
    }

    /** Best-effort deletion paired with timeout/ban on platforms where punishing the author leaves their message behind. */
    private function deleteQuietly(array $message): void
    {
        try {
            $request = $this->deleteRequest($message['channelId'], $message['id']);
        } catch (Throwable $error) {
            Log::line(sprintf('Message %s companion delete skipped: %s', $message['id'], $error->getMessage()));
            return;
        }

        $this->requests->send(
            $request,
            function (CurlHandle $done, ?string $response) use ($message): void {
                try {
                    $this->checkDeleted($done, $response);
                } catch (Throwable $error) {
                    Log::line(sprintf('Message %s companion delete failed: %s', $message['id'], $error->getMessage()));
                }
            },
        );
    }

    /** Counts a message the model checked, whether it broke a rule or not. Only the number is kept. */
    public function countChecked(array $message): void
    {
        try {
            (new ChannelRepository($this->pdo()))->countCheck($message['settings']['channelId']);
        } catch (Throwable $error) {
            $this->pdo = null;
            Log::line(sprintf('Message %s: the check was not counted: %s', $message['id'], strtok($error->getMessage(), "\n")));
        }
    }

    /** Saves the event with the text, so the logs show what was moderated; $failure is why the action did not happen. */
    private function save(array $message, string $category, string $action, float $score, ?string $failure = null): void
    {
        $settings = $message['settings'];

        try {
            (new ModerationEventRepository($this->pdo()))->add(new ModerationEvent(
                null,
                $settings['channelId'],
                $message['channelId'],
                $settings['name'],
                $message['id'],
                $message['authorId'],
                $message['authorName'],
                $category,
                $settings['rules'][$category]['level'],
                $settings['model'],
                $action,
                $message['text'],
                $score,
                null,
                $failure === null ? null : mb_substr($failure, 0, self::FAILURE_LENGTH),
            ));
        } catch (Throwable $error) {
            $this->pdo = null;
            // only the first line: the database adds the whole row after it, and that holds the text
            Log::line(sprintf('Message %s: the event was not saved: %s', $message['id'], strtok($error->getMessage(), "\n")));
        }
    }

    /** Connects at the first use, and again after an error, so a broken connection is not kept. */
    private function pdo(): PDO
    {
        return $this->pdo ??= $this->database->connect();
    }
}
