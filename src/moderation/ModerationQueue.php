<?php

declare(strict_types=1);

namespace App\Moderation;

use App\Log;
use Closure;
use CurlHandle;
use Throwable;

/**
 * The messages waiting for the model, kept only in the bot's memory, so their text never reaches the disk
 * unless the bot acts on the message. Messages are served round-robin per channel so a flood in one chat
 * cannot starve others, repeated texts reuse recent scores from an in-memory LRU cache (keyed by hash,
 * never keeping clean message text), and anything waiting longer than MAX_WAIT_SECONDS is skipped so
 * moderation stays immediate. A restart loses the messages that were waiting.
 */
final class ModerationQueue
{
    // how many messages the model checks at once for the bot; the rest wait here, so the time limit counts from sending.
    // MODERATION_PARALLEL_REQUESTS changes it for a model server that answers several requests at once;
    // basal-serve --mode gguf answers one at a time, so more requests only make them wait there instead
    public const PARALLEL_REQUESTS = 2;
    public const MAX_PARALLEL_REQUESTS = 16;
    // a message that waited longer is skipped: acting on it late would confuse the chat
    public const MAX_WAIT_SECONDS = 15;
    // during a raid the flooding channel's oldest messages give way, so the memory stays small
    public const MAX_WAITING = 1000;
    // short-lived in-memory LRU cache of deterministic model scores for repeated spam messages
    public const SCORE_CACHE_SIZE = 512;
    public const SCORE_CACHE_TTL_SECONDS = 300;
    // cap locally-completed (cached/all-off) messages per tick so spam raids cannot stall the WebSocket event loop
    public const MAX_LOCAL_PER_TICK = 16;
    // how soon tick() wants to run again while there is work
    private const BUSY_SECONDS = 0.05;

    /** @var array<string, list<array>> waiting messages grouped by channel key, ordered for round-robin fairness */
    private array $queues = [];

    // kept beside $queues, so MAX_WAITING is checked without counting every channel's queue
    private int $waitingCount = 0;

    // how many messages are with the model now
    private int $checking = 0;

    /** @var array<string, MessageClassifier> by model */
    private array $classifiers = [];

    /** @var array<string, array{scores: array<string, float>, expiresAt: float}> LRU cache keyed by sha256(model, language, text) */
    private array $scoreCache = [];

    /** @var Closure(): float */
    private Closure $clock;

    /** @var Closure(string): MessageClassifier */
    private Closure $classifierFactory;

    private int $parallelLimit;

    /**
     * @param Closure(array, array<string, float>, list<string>): void $onBroken gets a message that breaks a rule,
     *     its scores and the categories whose rule it breaks
     * @param Closure(array): void $onChecked gets every message the model answered about, for counting; must not throw
     * @param (Closure(): float)|null $clock monotonic/wall timestamp in seconds (overrideable in tests)
     * @param (Closure(string): MessageClassifier)|null $classifierFactory creates a classifier per model slug (overrideable in tests)
     */
    public function __construct(
        private PendingRequests $requests,
        private Closure $onBroken,
        private Closure $onChecked,
        ?Closure $clock = null,
        ?Closure $classifierFactory = null,
    ) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
        $this->classifierFactory = $classifierFactory ?? static fn(string $model): MessageClassifier => new MessageClassifier($model);
        $this->parallelLimit = self::resolveParallelLimit(getenv('MODERATION_PARALLEL_REQUESTS'));
    }

    /** The value of MODERATION_PARALLEL_REQUESTS kept within 1..MAX_PARALLEL_REQUESTS; PARALLEL_REQUESTS when unset or not a number. */
    public static function resolveParallelLimit(string|false $value): int
    {
        $parsed = is_string($value) ? filter_var(trim($value), FILTER_VALIDATE_INT) : false;

        return is_int($parsed) ? max(1, min(self::MAX_PARALLEL_REQUESTS, $parsed)) : self::PARALLEL_REQUESTS;
    }

    /**
     * @param array{id: string, serverId: string, channelId: string, authorId: string, authorName: string, text: string} $message
     * @param array{channelId: int, name: string, model: string, language: string, timeoutSeconds: int, escalationAfter: int, escalationWindowMinutes: int, rules: array<string, array{level: string, action: string}>} $settings
     *     of its channel, as ChannelRepository::moderationSettings() gives them
     */
    public function add(array $message, array $settings): void
    {
        if ($this->waitingCount >= self::MAX_WAITING) {
            $this->dropFromLargestQueue();
        }

        $channelKey = 'c:' . $settings['channelId'];
        $this->queues[$channelKey][] = $message + ['settings' => $settings, 'addedAt' => ($this->clock)()];
        $this->waitingCount++;
    }

    /**
     * Sends waiting messages while there is room and moves all requests on, never waiting.
     * Returns how many seconds may pass before the next call, or null when there is nothing to do.
     */
    public function tick(): ?float
    {
        $this->sendWaiting();
        $isBusy = $this->requests->tick();

        return $this->waitingCount === 0 && !$isBusy ? null : self::BUSY_SECONDS;
    }

    /** Read only by the tests, which check that MAX_WAITING holds and that skipped or finished messages leave the queue. */
    public function waitingCount(): int
    {
        return $this->waitingCount;
    }

    /** Read only by the tests, which check that the cache never grows past SCORE_CACHE_SIZE. */
    public function cachedScoreCount(): int
    {
        return count($this->scoreCache);
    }

    /**
     * Queues one non-blocking warmup inference per model slug so basal-serve initializes KV caches and threads
     * before the first real chat message arrives (avoiding cold-start timeouts against MAX_WAIT_SECONDS).
     * Never counts toward channel_checks or populates the score cache.
     *
     * @param list<string> $models
     */
    public function warmUp(array $models): void
    {
        foreach ($models as $slug) {
            try {
                $classifier = $this->classifier($slug);
                $languages = $classifier->languages();

                if ($languages === []) {
                    continue;
                }

                $language = $languages[0];
                // one category is enough to initialize KV caches and worker threads quickly
                $firstCategory = array_slice(array_keys($classifier->questions($language)), 0, 1);
                $request = $classifier->scoresRequest('ok', $language, $firstCategory);
            } catch (Throwable $error) {
                Log::line(sprintf('Warmup skipped for %s: %s', $slug, preg_replace('/\s+/', ' ', $error->getMessage())));
                continue;
            }

            $sentAt = ($this->clock)();
            $this->requests->send(
                $request,
                function (CurlHandle $done, ?string $response) use ($classifier, $slug, $language, $firstCategory, $sentAt): void {
                    try {
                        $classifier->readScores($done, $response, $language, $firstCategory);
                        Log::line(sprintf('Warmed up %s in %.1f s', $slug, ($this->clock)() - $sentAt));
                    } catch (Throwable $error) {
                        Log::line(sprintf('Warmup failed for %s: %s', $slug, preg_replace('/\s+/', ' ', $error->getMessage())));
                    }
                },
            );
        }
    }

    /**
     * Stores model scores for (model, language, text) under a fixed-size hash key, merging into any non-expired
     * cached scores for the same text (so channels with different enabled rules share cached category scores)
     * and evicting the oldest entry past SCORE_CACHE_SIZE.
     *
     * @param array<string, float> $scores
     */
    public function rememberScores(string $model, string $language, string $text, array $scores): void
    {
        $now = ($this->clock)();
        $key = self::cacheKey($model, $language, $text);
        $merged = $scores;

        if (isset($this->scoreCache[$key]) && $this->scoreCache[$key]['expiresAt'] > $now) {
            $merged = array_replace($this->scoreCache[$key]['scores'], $scores);
        }

        unset($this->scoreCache[$key]);
        $this->scoreCache[$key] = [
            'scores' => $merged,
            'expiresAt' => $now + self::SCORE_CACHE_TTL_SECONDS,
        ];

        while (count($this->scoreCache) > self::SCORE_CACHE_SIZE) {
            array_shift($this->scoreCache);
        }
    }

    /**
     * Looks up cached scores for (model, language, text), refreshing LRU order on hit and expiring stale entries.
     * When $requiredCategories is provided, returns null unless every requested category is present in the entry.
     *
     * @param list<string>|null $requiredCategories
     * @return array<string, float>|null
     */
    public function lookupScores(string $model, string $language, string $text, ?array $requiredCategories = null): ?array
    {
        $key = self::cacheKey($model, $language, $text);

        if (!isset($this->scoreCache[$key])) {
            return null;
        }

        $entry = $this->scoreCache[$key];
        unset($this->scoreCache[$key]);

        if ($entry['expiresAt'] <= ($this->clock)()) {
            return null;
        }

        // refresh recency so active spam phrases stay cached under LRU eviction
        $this->scoreCache[$key] = $entry;

        if ($requiredCategories !== null) {
            foreach ($requiredCategories as $category) {
                if (!isset($entry['scores'][$category])) {
                    return null;
                }
            }
        }

        return $entry['scores'];
    }

    private function sendWaiting(): void
    {
        $localProcessed = 0;

        // serve cached, all-off, or expired messages in bounded batches per tick, and send fresh ones while model slots are free
        while ($this->waitingCount > 0) {
            $canFinishLocally = $this->nextWaitingCanFinishLocally();

            if ($this->checking >= $this->parallelLimit && (!$canFinishLocally || $localProcessed >= self::MAX_LOCAL_PER_TICK)) {
                break;
            }

            if ($canFinishLocally && $localProcessed >= self::MAX_LOCAL_PER_TICK) {
                break;
            }

            $message = $this->dequeueFair();
            $now = ($this->clock)();
            $waited = $now - $message['addedAt'];

            if ($waited > self::MAX_WAIT_SECONDS) {
                Log::line(sprintf('Message %s not checked: it waited %.1f s', $message['id'], $waited));
                continue;
            }

            $settings = $message['settings'];
            $activeCategories = self::activeCategories($settings);

            if ($activeCategories === []) {
                $localProcessed++;
                $this->applyScores($message, [], $waited, null);
                continue;
            }

            $cached = $this->lookupScores($settings['model'], $settings['language'], $message['text']);
            $missingCategories = $cached === null
                ? $activeCategories
                : array_values(array_diff($activeCategories, array_keys($cached)));

            if ($missingCategories === []) {
                $localProcessed++;
                $this->applyScores($message, $cached, $waited, null);
                continue;
            }

            try {
                $request = $this->classifier($settings['model'])->scoresRequest(
                    $message['text'],
                    $settings['language'],
                    $missingCategories,
                );
            } catch (Throwable $error) {
                $this->logFailure($message, 'not checked', $error);
                continue;
            }

            $this->checking++;
            $sentAt = ($this->clock)();
            $this->requests->send(
                $request,
                fn(CurlHandle $done, ?string $response) => $this->finish(
                    $message,
                    $done,
                    $response,
                    $sentAt,
                    $missingCategories,
                    $cached ?? [],
                ),
            );
        }
    }

    /** Whether the next round-robin message can finish without taking a model slot (stale, all-off, or full cache hit). */
    private function nextWaitingCanFinishLocally(): bool
    {
        $firstKey = array_key_first($this->queues);

        if ($firstKey === null) {
            return false;
        }

        $message = $this->queues[$firstKey][0];
        $now = ($this->clock)();

        if ($now - $message['addedAt'] > self::MAX_WAIT_SECONDS) {
            return true;
        }

        $settings = $message['settings'];
        $activeCategories = self::activeCategories($settings);

        if ($activeCategories === []) {
            return true;
        }

        $key = self::cacheKey($settings['model'], $settings['language'], $message['text']);

        if (!isset($this->scoreCache[$key]) || $this->scoreCache[$key]['expiresAt'] <= $now) {
            return false;
        }

        foreach ($activeCategories as $category) {
            if (!isset($this->scoreCache[$key]['scores'][$category])) {
                return false;
            }
        }

        return true;
    }

    /** Pops the oldest message from the next channel in round-robin order and rotates that channel to the back. */
    private function dequeueFair(): array
    {
        $channelKey = (string) array_key_first($this->queues);
        $channelQueue = $this->queues[$channelKey];
        unset($this->queues[$channelKey]);

        $message = array_shift($channelQueue);
        $this->waitingCount--;

        if ($channelQueue !== []) {
            $this->queues[$channelKey] = $channelQueue;
        }

        return $message;
    }

    /** Drops one oldest message from whichever channel currently holds the most queued messages. */
    private function dropFromLargestQueue(): void
    {
        $largestKey = null;
        $largestCount = -1;

        foreach ($this->queues as $key => $messages) {
            $count = count($messages);

            if ($count > $largestCount) {
                $largestCount = $count;
                $largestKey = $key;
            }
        }

        if ($largestKey === null) {
            return;
        }

        $oldest = array_shift($this->queues[$largestKey]);
        $this->waitingCount--;

        if ($this->queues[$largestKey] === []) {
            unset($this->queues[$largestKey]);
        }

        Log::line("Message {$oldest['id']} not checked: the queue is full");
    }

    /**
     * Reads the model's answer for one message, merges any previously cached scores, updates the cache,
     * and evaluates channel rules; an error costs only this message.
     *
     * @param list<string> $askedCategories
     * @param array<string, float> $cachedScores
     */
    private function finish(
        array $message,
        CurlHandle $request,
        ?string $response,
        float $sentAt,
        array $askedCategories,
        array $cachedScores,
    ): void {
        $this->checking--;
        $settings = $message['settings'];

        try {
            $freshScores = $this->classifier($settings['model'])->readScores($request, $response, $settings['language'], $askedCategories);
        } catch (Throwable $error) {
            $this->logFailure($message, 'not checked', $error);
            return;
        }

        $this->rememberScores($settings['model'], $settings['language'], $message['text'], $freshScores);
        $mergedScores = array_replace($cachedScores, $freshScores);
        $this->applyScores($message, $mergedScores, $sentAt - $message['addedAt'], ($this->clock)() - $sentAt);
    }

    /**
     * Categories actively enforced on this channel (everything whose level is not off).
     *
     * @param array{rules: array<string, array{level: string, action: string}>} $settings
     * @return list<string>
     */
    public static function activeCategories(array $settings): array
    {
        $active = [];

        foreach ($settings['rules'] as $category => $rule) {
            if (($rule['level'] ?? MessageClassifier::LEVEL_OFF) !== MessageClassifier::LEVEL_OFF) {
                $active[] = $category;
            }
        }

        return $active;
    }

    /**
     * Evaluates $scores against the message's channel rules, logs the decision without text, counts the check
     * and invokes $onBroken when at least one rule was broken. $checkedInSeconds is null on a cache hit.
     *
     * @param array<string, float> $scores
     */
    private function applyScores(array $message, array $scores, float $waitedSeconds, ?float $checkedInSeconds): void
    {
        $settings = $message['settings'];
        $levels = array_map(fn(array $rule): string => $rule['level'], $settings['rules']);

        try {
            $broken = $this->classifier($settings['model'])->brokenRules($scores, $settings['language'], $levels);
        } catch (Throwable $error) {
            $this->logFailure($message, 'not checked', $error);
            return;
        }

        $timing = $checkedInSeconds === null
            ? sprintf('waited %.1f s, cached', $waitedSeconds)
            : sprintf('waited %.1f s, checked in %.1f s', $waitedSeconds, $checkedInSeconds);

        Log::line(sprintf(
            'Message %s in channel %s: %s | %s | %s',
            $message['id'],
            $message['channelId'],
            $broken === []
                ? 'allowed'
                : 'breaks ' . implode(', ', array_map(fn(string $category): string => "$category ({$levels[$category]})", $broken)),
            implode(', ', array_map(fn(string $category, float $score): string => sprintf('%s %.2f', $category, $score), array_keys($scores), $scores)),
            $timing,
        ));

        ($this->onChecked)($message);

        if ($broken === []) {
            return;
        }

        try {
            ($this->onBroken)($message, $scores, $broken);
        } catch (Throwable $error) {
            $this->logFailure($message, 'not acted on', $error);
        }
    }

    private function classifier(string $model): MessageClassifier
    {
        return $this->classifiers[$model] ??= ($this->classifierFactory)($model);
    }

    /** Fixed-size hash key so the cache never retains raw text of clean messages in memory. */
    private static function cacheKey(string $model, string $language, string $text): string
    {
        return hash('sha256', $model . "\0" . $language . "\0" . trim($text));
    }

    /** The reason names the model, the service or the status, never the text of the message. */
    private function logFailure(array $message, string $what, Throwable $error): void
    {
        Log::line(sprintf('Message %s %s: %s', $message['id'], $what, preg_replace('/\s+/', ' ', $error->getMessage())));
    }
}
