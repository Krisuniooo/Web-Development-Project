<?php

declare(strict_types=1);

namespace App\Moderation;

use App\Config;
use App\HealthCache;
use CurlHandle;
use RuntimeException;

/** Asks a moderation model how strongly a message breaks each rule, and compares the answers with the thresholds. */
final class MessageClassifier
{
    // from the fewest blocked messages to the most; off is not one of them, it skips the rule
    public const LEVELS = ['relaxed', 'balanced', 'strict'];
    public const LEVEL_OFF = 'off';
    // the model answers in 2 to 3 seconds, longer when other messages wait in its queue
    private const TIMEOUT_SECONDS = 60;
    // a model that is up answers at once
    private const STATUS_TIMEOUT_SECONDS = 3;
    // a model that is up takes the connection at once, even when busy; a stopped one is found out sooner this way
    private const CONNECT_TIMEOUT_SECONDS = 3;

    private array $model;

    /**
     * @param array<string, array<string, string>> $questions asked instead of those in the config, by language and category;
     *     only for trying a new question with bin/measure.php
     */
    public function __construct(private string $modelName, array $questions = [])
    {
        $models = Config::load('moderation');

        if (!isset($models[$modelName])) {
            throw new RuntimeException("config/moderation.php has no model $modelName");
        }

        $this->model = $models[$modelName];

        foreach ($questions as $language => $byCategory) {
            foreach ($byCategory as $category => $question) {
                if (!isset($this->model['questions'][$language][$category])) {
                    throw new RuntimeException("The model $modelName has no question about $category in $language to replace");
                }

                $this->model['questions'][$language][$category] = $question;
            }
        }
    }

    /** @return list<string> the languages the model has questions in */
    public function languages(): array
    {
        return array_keys($this->model['questions']);
    }

    /** Whether the model is running and can take messages; while it starts, it does not answer yet. */
    public function isReady(): bool
    {
        try {
            $request = $this->prepare('/health', null, self::STATUS_TIMEOUT_SECONDS);

            return ($this->answer($request, curl_exec($request))['status'] ?? null) === 'ok';
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Cached wrapper around isReady() for public /status and panel pages so down or starting Basal containers
     * cannot block PHP-FPM workers on every request.
     *
     * @param (callable(): bool)|null $probe optional probe override for unit testing
     */
    public function isReadyCached(
        int $ttlSeconds = 30,
        ?string $cacheDir = null,
        ?callable $probe = null,
        ?int $now = null,
    ): bool {
        return HealthCache::remember(
            'model-health',
            $this->modelName . ':' . (string) ($this->model['url'] ?? ''),
            $ttlSeconds,
            fn(): bool => $probe !== null ? (bool) $probe() : $this->isReady(),
            $cacheDir,
            $now,
        );
    }

    /**
     * The model's answer for each category, from 0 (no) to 1 (yes). Waits for it.
     *
     * @param list<string>|null $categories subset of categories to ask, or null for all configured in this language
     * @return array<string, float>
     */
    public function scores(string $text, string $language, ?array $categories = null): array
    {
        $request = $this->scoresRequest($text, $language, $categories);

        return $this->readScores($request, curl_exec($request), $language, $categories);
    }

    /**
     * The question about a message, ready to send. The bot sends it alongside others without waiting,
     * and gives the finished request to readScores().
     *
     * @param list<string>|null $categories subset of categories to ask, or null for all configured in this language
     */
    public function scoresRequest(string $text, string $language, ?array $categories = null): CurlHandle
    {
        return $this->prepare('/v1/systemone', [
            'state' => $text,
            // one question per active category, each answered with a number
            'questions' => array_map(
                fn(string $question): array => ['type' => 'noul', 'instructions' => $question],
                $this->questions($language, $categories),
            ),
        ], self::TIMEOUT_SECONDS);
    }

    /**
     * The scores from a finished request of scoresRequest().
     *
     * @param string|false|null $response what the request returned, false or null when it got nothing
     * @param list<string>|null $categories subset of categories that were asked, or null for all
     * @return array<string, float>
     */
    public function readScores(CurlHandle $request, string|false|null $response, string $language, ?array $categories = null): array
    {
        $answer = $this->answer($request, $response);
        $scores = [];

        foreach (array_keys($this->questions($language, $categories)) as $category) {
            $score = $answer['answers'][$category]['noul'] ?? null;

            if (!is_int($score) && !is_float($score)) {
                throw new RuntimeException("The model $this->modelName gave no answer for $category");
            }

            $scores[$category] = (float) $score;
        }

        return $scores;
    }

    /**
     * The categories whose rule the message breaks at the levels the channel has.
     *
     * @param array<string, float> $scores from scores()
     * @param array<string, string> $levels by category: off, relaxed, balanced or strict
     * @return list<string>
     */
    public function brokenRules(array $scores, string $language, array $levels): array
    {
        $broken = [];

        foreach ($scores as $category => $score) {
            $level = $levels[$category] ?? self::LEVEL_OFF;

            if ($level === self::LEVEL_OFF) {
                continue;
            }

            $threshold = $this->model['thresholds'][$language][$category][$level] ?? null;

            if ($threshold === null) {
                throw new RuntimeException("The model $this->modelName has no $level threshold for $category in $language");
            }

            if (self::breaks($score, $threshold)) {
                $broken[] = $category;
            }
        }

        return $broken;
    }

    /**
     * What each level would decide, as if the channel had every rule at that level: for trying a message.
     *
     * @param array<string, float> $scores from scores()
     * @return array<string, list<string>> the broken categories, by level
     */
    public function brokenRulesByLevel(array $scores, string $language): array
    {
        $byLevel = [];

        foreach (self::LEVELS as $level) {
            $byLevel[$level] = $this->brokenRules($scores, $language, array_fill_keys(array_keys($scores), $level));
        }

        return $byLevel;
    }

    /** A message breaks a rule when the model's answer reaches the threshold; measuring uses the same rule. */
    public static function breaks(float $score, float $threshold): bool
    {
        return $score >= $threshold;
    }

    /**
     * @param list<string>|null $categories subset of categories to return, or null for every category in this language
     * @return array<string, string> the questions in this language, by category
     */
    public function questions(string $language, ?array $categories = null): array
    {
        $all = $this->model['questions'][$language]
            ?? throw new RuntimeException("The model $this->modelName has no questions in the language $language");

        if ($categories === null) {
            return $all;
        }

        $wanted = array_flip($categories);

        foreach ($categories as $category) {
            if (!isset($all[$category])) {
                throw new RuntimeException("The model $this->modelName has no question about $category in $language");
            }
        }

        $filtered = array_intersect_key($all, $wanted);

        if ($filtered === []) {
            throw new RuntimeException("No moderation categories requested for $this->modelName in $language");
        }

        return $filtered;
    }

    private function prepare(string $path, ?array $body, int $timeoutSeconds): CurlHandle
    {
        $request = curl_init($this->model['url'] . $path);
        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => $timeoutSeconds,
        ]);

        if ($body !== null) {
            curl_setopt_array($request, [
                CURLOPT_POST => true,
                // broken bytes become a replacement character, so the rest of the text is still checked
                CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            ]);
        }

        return $request;
    }

    /** The decoded answer of a finished request; the errors name only the model and the status, never the text of the message. */
    private function answer(CurlHandle $request, string|false|null $response): array
    {
        if (!is_string($response) || curl_errno($request) !== 0) {
            throw new RuntimeException("The model $this->modelName did not answer: " . curl_error($request));
        }

        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        $data = json_decode($response, true);

        if ($status !== 200 || !is_array($data)) {
            throw new RuntimeException("The model $this->modelName answered with HTTP $status");
        }

        return $data;
    }
}
