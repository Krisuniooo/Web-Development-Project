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
use Closure;
use CurlHandle;
use PDO;
use Throwable;

/**
 * Acts on a message that breaks a rule of its channel, the same on every platform: picks the rule with the strongest
 * action, runs that action without waiting (flag, delete or timeout), retries cleanly on HTTP 429 rate limits and
 * saves the event once done or failed. It also counts every message the model checked, so the panel can show that
 * the bot works. Each platform supplies the HTTP requests for deleting messages and timing out authors.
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
    // non-blocking HTTP 429 retry limits; longer platform waits fail cleanly instead of acting late
    public const MAX_RATE_LIMIT_RETRIES = 2;
    public const MAX_RETRY_AFTER_SECONDS = 10.0;
    private const MIN_RETRY_AFTER_SECONDS = 0.1;
    private const DEFAULT_RETRY_AFTER_SECONDS = 1.0;

    private ?PDO $pdo = null;

    /** @var array<string, int> in-flight delete/timeout counts per "channelId:authorId" to prevent escalation races */
    private array $inFlightOffences = [];

    /** @var array<string, int> in-flight timeout counts per "channelId:authorId" to coalesce duplicate timeouts */
    private array $inFlightTimeouts = [];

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
     * How many seconds to wait before retrying an HTTP 429 response, or null when the status is not 429
     * or the platform asks to wait longer than MAX_RETRY_AFTER_SECONDS.
     *
     * @param array<string, string> $headers lowercased HTTP response headers
     */
    public static function retryAfterSeconds(int $status, ?string $response, array $headers = [], ?float $now = null): ?float
    {
        if ($status !== 429) {
            return null;
        }

        $seconds = null;

        // Discord includes exact fractional seconds in the 429 JSON body
        if ($response !== null && $response !== '') {
            $body = json_decode($response, true);

            if (is_array($body) && is_numeric($body['retry_after'] ?? null)) {
                $seconds = (float) $body['retry_after'];
            }
        }

        // fall back to standard and platform-specific rate-limit headers
        if ($seconds === null && is_numeric($headers['x-ratelimit-reset-after'] ?? null)) {
            $seconds = (float) $headers['x-ratelimit-reset-after'];
        }

        if ($seconds === null && isset($headers['retry-after'])) {
            $retryHeader = $headers['retry-after'];

            if (is_numeric($retryHeader)) {
                $seconds = (float) $retryHeader;
            } else {
                $parsed = strtotime($retryHeader);

                if ($parsed !== false) {
                    $seconds = $parsed - ($now ?? microtime(true));
                }
            }
        }

        // Twitch reports the reset time as a Unix timestamp in seconds
        if ($seconds === null && is_numeric($headers['ratelimit-reset'] ?? null)) {
            $seconds = (float) $headers['ratelimit-reset'] - ($now ?? microtime(true));
        }

        $seconds ??= self::DEFAULT_RETRY_AFTER_SECONDS;

        if ($seconds > self::MAX_RETRY_AFTER_SECONDS) {
            return null;
        }

        return max(self::MIN_RETRY_AFTER_SECONDS, $seconds);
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
        $offenceKey = $settings['channelId'] . ':' . $message['authorId'];
        $priorOffences = 0;

        // include in-flight offences alongside DB rows so parallel/cached bursts escalate accurately
        if ($baseAction === ChannelRule::ACTION_DELETE && $escalationAfter > 0) {
            $priorOffences = $this->recentOffences($settings['channelId'], $message['authorId'], $escalationWindow)
                + ($this->inFlightOffences[$offenceKey] ?? 0);
        }

        $action = self::resolveAction($baseAction, $priorOffences, $escalationAfter);
        $isEscalated = $action !== $baseAction;

        if ($action === ChannelRule::ACTION_FLAG) {
            Log::line(sprintf('Message %s flagged for %s', $message['id'], $category));
            $this->save($message, $category, ChannelRule::ACTION_FLAG, $scores[$category]);
            return;
        }

        if ($action === ChannelRule::ACTION_DELETE) {
            $this->incrementInFlight($this->inFlightOffences, $offenceKey);
            $released = false;
            $release = function () use ($offenceKey, &$released): void {
                if ($released) {
                    return;
                }
                $released = true;
                $this->decrementInFlight($this->inFlightOffences, $offenceKey);
            };
            $this->sendAction(
                fn(): CurlHandle => $this->deleteRequest($message['channelId'], $message['id']),
                $this->checkDeleted(...),
                $message,
                $category,
                ChannelRule::ACTION_DELETE,
                $scores[$category],
                'deleted',
                'not deleted',
                $release,
            );
            return;
        }

        // on platforms like Discord, timing out does not remove the message itself, so delete the offending message too
        if (!$this->deletesMessageOnPunish()) {
            $this->deleteQuietly($message);
        }

        // coalesce duplicate concurrent timeout API calls for the same author while one is already in flight
        if (($this->inFlightTimeouts[$offenceKey] ?? 0) > 0) {
            Log::line(sprintf('Message %s timeout coalesced: timeout already in flight for author %s', $message['id'], $message['authorId']));
            return;
        }

        // audit log reason names the product and rule category only, never quoting chat text
        $appName = Config::load('app')['name'] ?? 'ChatWarden';
        $reason = $isEscalated ? "$appName: $category (repeat offence)" : "$appName: $category";
        $duration = (int) ($settings['timeoutSeconds'] ?? Channel::DEFAULT_TIMEOUT_SECONDS);
        $doneLabel = $isEscalated
            ? sprintf('timed out (%ds, escalated on offence #%d)', $duration, $priorOffences + 1)
            : "timed out ({$duration}s)";

        $this->incrementInFlight($this->inFlightOffences, $offenceKey);
        $this->incrementInFlight($this->inFlightTimeouts, $offenceKey);
        $released = false;
        $release = function () use ($offenceKey, &$released): void {
            if ($released) {
                return;
            }
            $released = true;
            $this->decrementInFlight($this->inFlightOffences, $offenceKey);
            $this->decrementInFlight($this->inFlightTimeouts, $offenceKey);
        };
        $this->sendAction(
            fn(): CurlHandle => $this->timeoutRequest($message['serverId'], $message['authorId'], $duration, $reason),
            $this->checkTimedOut(...),
            $message,
            $category,
            ChannelRule::ACTION_TIMEOUT,
            $scores[$category],
            $doneLabel,
            'not timed out',
            $release,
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

    /**
     * Sends one moderation action asynchronously, retrying non-blockingly on short HTTP 429 rate limits
     * with small jitter, and logs + records the final outcome (releasing in-flight counters on every path).
     * Avoids self-referential closure captures so message payloads are freed immediately on completion.
     *
     * @param Closure(): CurlHandle $makeRequest
     * @param Closure(): void $onFinish
     */
    private function sendAction(
        Closure $makeRequest,
        callable $check,
        array $message,
        string $category,
        string $action,
        float $score,
        string $doneLabel,
        string $failedLabel,
        Closure $onFinish,
        int $attempt = 0,
    ): void {
        $onBuildError = function (Throwable $error) use ($message, $category, $action, $score, $failedLabel, $onFinish): void {
            Log::line(sprintf('Message %s %s: %s', $message['id'], $failedLabel, $error->getMessage()));
            $this->save($message, $category, $action, $score, $error->getMessage());
            $onFinish();
        };

        $onDone = $this->buildActionHandler(
            $makeRequest,
            $check,
            $message,
            $category,
            $action,
            $score,
            $doneLabel,
            $failedLabel,
            $onFinish,
            $onBuildError,
            $attempt,
        );

        try {
            $request = $makeRequest();
        } catch (Throwable $error) {
            $onBuildError($error);
            return;
        }

        $this->requests->send($request, $onDone);
    }

    /**
     * @param Closure(): CurlHandle $makeRequest
     * @param Closure(): void $onFinish
     * @param Closure(Throwable): void $onBuildError
     * @return Closure(CurlHandle, ?string, array<string, string>): void
     */
    private function buildActionHandler(
        Closure $makeRequest,
        callable $check,
        array $message,
        string $category,
        string $action,
        float $score,
        string $doneLabel,
        string $failedLabel,
        Closure $onFinish,
        Closure $onBuildError,
        int $attempt,
    ): Closure {
        return function (CurlHandle $done, ?string $response, array $headers = []) use (
            $makeRequest,
            $check,
            $message,
            $category,
            $action,
            $score,
            $doneLabel,
            $failedLabel,
            $onFinish,
            $onBuildError,
            $attempt,
        ): void {
            if (curl_errno($done) === 0 && $attempt < self::MAX_RATE_LIMIT_RETRIES) {
                $status = (int) curl_getinfo($done, CURLINFO_RESPONSE_CODE);
                $delay = self::retryAfterSeconds($status, $response, $headers);

                if ($delay !== null) {
                    $nextAttempt = $attempt + 1;
                    $jitter = random_int(50, 350) / 1000.0;
                    Log::line(sprintf(
                        'Message %s rate limited (HTTP 429), retrying in %.1f s (attempt %d/%d)',
                        $message['id'],
                        $delay + $jitter,
                        $nextAttempt,
                        self::MAX_RATE_LIMIT_RETRIES,
                    ));
                    $this->requests->sendAfter(
                        $delay + $jitter,
                        $makeRequest,
                        $this->buildActionHandler(
                            $makeRequest,
                            $check,
                            $message,
                            $category,
                            $action,
                            $score,
                            $doneLabel,
                            $failedLabel,
                            $onFinish,
                            $onBuildError,
                            $nextAttempt,
                        ),
                        $onBuildError,
                    );
                    return;
                }
            }

            try {
                $check($done, $response);
            } catch (Throwable $error) {
                Log::line(sprintf('Message %s %s: %s', $message['id'], $failedLabel, $error->getMessage()));
                // saved too, with the platform's reason, so the panel shows why the action failed
                $this->save($message, $category, $action, $score, $error->getMessage());
                $onFinish();
                return;
            }

            Log::line(sprintf('Message %s %s for %s', $message['id'], $doneLabel, $category));
            $this->save($message, $category, $action, $score);
            $onFinish();
        };
    }

    /** Best-effort deletion paired with timeout on platforms where punishing the author leaves their message behind. */
    private function deleteQuietly(array $message, int $attempt = 0): void
    {
        $makeRequest = fn(): CurlHandle => $this->deleteRequest($message['channelId'], $message['id']);
        $onError = static function (Throwable $error) use ($message): void {
            Log::line(sprintf('Message %s companion delete skipped: %s', $message['id'], $error->getMessage()));
        };

        try {
            $request = $makeRequest();
        } catch (Throwable $error) {
            $onError($error);
            return;
        }

        $this->requests->send($request, $this->buildQuietDeleteHandler($makeRequest, $message, $onError, $attempt));
    }

    /**
     * @param Closure(): CurlHandle $makeRequest
     * @param Closure(Throwable): void $onError
     * @return Closure(CurlHandle, ?string, array<string, string>): void
     */
    private function buildQuietDeleteHandler(Closure $makeRequest, array $message, Closure $onError, int $attempt): Closure
    {
        return function (CurlHandle $done, ?string $response, array $headers = []) use ($makeRequest, $message, $onError, $attempt): void {
            if (curl_errno($done) === 0 && $attempt < 1) {
                $status = (int) curl_getinfo($done, CURLINFO_RESPONSE_CODE);
                $delay = self::retryAfterSeconds($status, $response, $headers);

                if ($delay !== null) {
                    $jitter = random_int(50, 350) / 1000.0;
                    $this->requests->sendAfter(
                        $delay + $jitter,
                        $makeRequest,
                        $this->buildQuietDeleteHandler($makeRequest, $message, $onError, $attempt + 1),
                        $onError,
                    );
                    return;
                }
            }

            try {
                $this->checkDeleted($done, $response);
            } catch (Throwable $error) {
                Log::line(sprintf('Message %s companion delete failed: %s', $message['id'], $error->getMessage()));
            }
        };
    }

    /** @param array<string, int> $bucket */
    private function incrementInFlight(array &$bucket, string $key): void
    {
        $bucket[$key] = ($bucket[$key] ?? 0) + 1;
    }

    /** @param array<string, int> $bucket */
    private function decrementInFlight(array &$bucket, string $key): void
    {
        if (!isset($bucket[$key])) {
            return;
        }

        if ($bucket[$key] <= 1) {
            unset($bucket[$key]);
            return;
        }

        $bucket[$key]--;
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
                false,
                is_string($settings['language'] ?? null) ? $settings['language'] : null,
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
