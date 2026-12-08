<?php

declare(strict_types=1);

namespace Tests;

use App\Config;
use App\Moderation\MessageClassifier;
use RuntimeException;

/** The decision only: brokenRules() compares scores with thresholds and asks no model. */
final class MessageClassifierTest extends TestCase
{
    private const MODEL = 'basal-mini';
    private const LANGUAGE = 'en';

    public function testScoreAtTheThresholdBreaksTheRule(): void
    {
        $scores = ['racism' => $this->threshold('racism', 'balanced')];

        $this->assertSame(['racism'], $this->broken($scores, ['racism' => 'balanced']));
    }

    public function testScoreJustBelowTheThresholdIsAllowed(): void
    {
        $scores = ['racism' => $this->threshold('racism', 'balanced') - 0.001];

        $this->assertSame([], $this->broken($scores, ['racism' => 'balanced']));
    }

    public function testStricterLevelBlocksWhatARelaxedOneAllows(): void
    {
        $scores = ['harassment' => $this->threshold('harassment', 'balanced')];

        $this->assertSame(['harassment'], $this->broken($scores, ['harassment' => 'strict']));
        $this->assertSame([], $this->broken($scores, ['harassment' => 'relaxed']));
    }

    public function testRuleSetToOffIsSkippedEvenForTheHighestScore(): void
    {
        $this->assertSame([], $this->broken(['profanity' => 1.0], ['profanity' => 'off']));
    }

    public function testCategoryWithoutARuleIsSkipped(): void
    {
        $this->assertSame([], $this->broken(['profanity' => 1.0], []));
    }

    public function testOnlyTheBrokenRulesAreReturned(): void
    {
        $scores = ['racism' => 0.0, 'harassment' => 1.0, 'profanity' => 1.0];
        $levels = ['racism' => 'strict', 'harassment' => 'strict', 'profanity' => 'off'];

        $this->assertSame(['harassment'], $this->broken($scores, $levels));
    }

    public function testLanguageWithoutThresholdsThrows(): void
    {
        $classifier = new MessageClassifier(self::MODEL);

        $this->assertThrows(
            RuntimeException::class,
            fn() => $classifier->brokenRules(['racism' => 1.0], 'xx', ['racism' => 'balanced']),
        );
    }

    public function testUnknownLevelThrows(): void
    {
        $this->assertThrows(RuntimeException::class, fn() => $this->broken(['racism' => 1.0], ['racism' => 'harsh']));
    }

    public function testUnknownModelThrows(): void
    {
        $this->assertThrows(RuntimeException::class, fn() => new MessageClassifier('no-such-model'));
    }

    public function testEachLevelDecidesAsIfEveryRuleWereSetToIt(): void
    {
        // breaks racism at strict only, and harassment at every level
        $scores = [
            'racism' => $this->threshold('racism', 'strict'),
            'harassment' => $this->threshold('harassment', 'relaxed'),
        ];

        $this->assertSame(
            ['relaxed' => ['harassment'], 'balanced' => ['harassment'], 'strict' => ['racism', 'harassment']],
            (new MessageClassifier(self::MODEL))->brokenRulesByLevel($scores, self::LANGUAGE),
        );
    }

    public function testQuestionsCanBeFilteredToActiveCategoriesAndSupportScam(): void
    {
        $mini = new MessageClassifier('basal-mini');
        $subset = $mini->questions('en', ['scam', 'racism']);
        $this->assertSame(['racism', 'scam'], array_keys($subset));

        $plSubset = $mini->questions('pl', ['scam']);
        $this->assertSame(['scam'], array_keys($plSubset));

        $pico = new MessageClassifier('basal-pico');
        $this->assertSame(['racism', 'harassment', 'profanity', 'scam'], array_keys($pico->questions('en')));

        $this->assertThrows(RuntimeException::class, fn() => $mini->questions('en', []));
        $this->assertThrows(RuntimeException::class, fn() => $mini->questions('en', ['nonexistent']));
    }

    public function testIsReadyCachedReusesProbeWithinTtlAndRefreshesAfterExpiry(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cw-model-cache-' . bin2hex(random_bytes(6));
        mkdir($dir, 0750, true);

        try {
            $mini = new MessageClassifier('basal-mini');
            $calls = 0;
            $ready = true;
            $probe = static function () use (&$calls, &$ready): bool {
                $calls++;

                return $ready;
            };

            $this->assertSame(true, $mini->isReadyCached(30, $dir, $probe, 2000));
            $this->assertSame(1, $calls);

            $ready = false;
            $this->assertSame(true, $mini->isReadyCached(30, $dir, $probe, 2029));
            $this->assertSame(1, $calls);

            $this->assertSame(false, $mini->isReadyCached(30, $dir, $probe, 2030));
            $this->assertSame(2, $calls);
        } finally {
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    /**
     * @param array<string, float> $scores
     * @param array<string, string> $levels
     * @return list<string>
     */
    private function broken(array $scores, array $levels): array
    {
        return (new MessageClassifier(self::MODEL))->brokenRules($scores, self::LANGUAGE, $levels);
    }

    /** Read from the config, so tuning the thresholds does not break the tests. */
    private function threshold(string $category, string $level): float
    {
        $models = Config::load('moderation');

        return $models[self::MODEL]['thresholds'][self::LANGUAGE][$category][$level];
    }
}
