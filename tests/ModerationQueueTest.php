<?php

declare(strict_types=1);

namespace Tests;

use App\Model\ChannelRule;
use App\Moderation\MessageClassifier;
use App\Moderation\ModerationQueue;
use App\Moderation\PendingRequests;
use RuntimeException;

/** Tests for fair per-channel queueing, 512-entry LRU score caching, 15 s wait expiry, and delayed retries. */
final class ModerationQueueTest extends TestCase
{
    public function testScoreCacheRespects512EntryLruLimitAndTtl(): void
    {
        $now = 1000.0;
        $queue = $this->makeQueue($now, $checked, $broken);
        $scores = ['profanity' => 0.9, 'harassment' => 0.1, 'racism' => 0.1];

        for ($i = 1; $i <= ModerationQueue::SCORE_CACHE_SIZE; $i++) {
            $queue->rememberScores('basal-mini', 'en', "msg-$i", ['profanity' => $i / 1000.0]);
        }

        $this->assertSame(512, $queue->cachedScoreCount());

        // touch msg-1 so msg-2 becomes the least-recently-used entry
        $this->assertSame(['profanity' => 0.001], $queue->lookupScores('basal-mini', 'en', '  msg-1  '));
        $queue->rememberScores('basal-mini', 'en', 'msg-513', $scores);

        $this->assertSame(512, $queue->cachedScoreCount());
        $this->assertSame(['profanity' => 0.001], $queue->lookupScores('basal-mini', 'en', 'msg-1'));
        $this->assertSame(null, $queue->lookupScores('basal-mini', 'en', 'msg-2'));
        $this->assertSame($scores, $queue->lookupScores('basal-mini', 'en', 'msg-513'));
        // different language or model never shares cache entries
        $this->assertSame(null, $queue->lookupScores('basal-mini', 'pl', 'msg-513'));
        $this->assertSame(null, $queue->lookupScores('basal-pico', 'en', 'msg-513'));

        // entries expire after SCORE_CACHE_TTL_SECONDS
        $now += ModerationQueue::SCORE_CACHE_TTL_SECONDS + 1.0;
        $this->assertSame(null, $queue->lookupScores('basal-mini', 'en', 'msg-513'));
    }

    public function testCachedScoresApplyEachChannelsOwnThresholds(): void
    {
        $now = 1000.0;
        $queue = $this->makeQueue($now, $checked, $broken);
        // score high enough for strict, below relaxed in config/moderation.php for basal-mini EN profanity
        $queue->rememberScores('basal-mini', 'en', 'borderline phrase', [
            'profanity' => 0.72,
            'harassment' => 0.05,
            'racism' => 0.05,
        ]);

        $queue->add($this->message('m-strict', 'borderline phrase'), $this->settings(1, 'strict'));
        $queue->add($this->message('m-relaxed', 'borderline phrase'), $this->settings(2, 'relaxed'));
        $this->quietly(fn() => $queue->tick());

        $this->assertSame(['m-strict', 'm-relaxed'], $checked);
        $this->assertSame(['m-strict'], $broken);
    }

    public function testFairQueueServesChannelsRoundRobinAndEvictsFloodingChannelWhenFull(): void
    {
        $now = 1000.0;
        $queue = $this->makeQueue($now, $checked, $broken);
        $queue->rememberScores('basal-mini', 'en', 'clean', ['profanity' => 0.01, 'harassment' => 0.01, 'racism' => 0.01]);

        $ch1 = $this->settings(1, 'balanced');
        $ch2 = $this->settings(2, 'balanced');
        $queue->add($this->message('a1', 'clean'), $ch1);
        $queue->add($this->message('a2', 'clean'), $ch1);
        $queue->add($this->message('a3', 'clean'), $ch1);
        $queue->add($this->message('b1', 'clean'), $ch2);
        $queue->add($this->message('b2', 'clean'), $ch2);
        $this->quietly(fn() => $queue->tick());

        $this->assertSame(['a1', 'b1', 'a2', 'b2', 'a3'], $checked);

        // when a raid fills MAX_WAITING in channel 1, adding a message to channel 2 drops from channel 1, not channel 2
        $checked = [];
        for ($i = 1; $i <= ModerationQueue::MAX_WAITING; $i++) {
            $queue->add($this->message("raid-$i", 'clean'), $ch1);
        }

        $this->quietly(fn() => $queue->add($this->message('quiet-1', 'clean'), $ch2));
        $this->assertSame(ModerationQueue::MAX_WAITING, $queue->waitingCount());

        $this->quietly(fn() => $queue->tick());
        $this->assertSame(true, in_array('quiet-1', $checked, true));
        $this->assertSame(false, in_array('raid-1', $checked, true));
        $this->assertSame(true, in_array('raid-2', $checked, true));
        // Cached raid messages are capped at MAX_LOCAL_PER_TICK per tick so heartbeats are never starved
        $this->assertSame(ModerationQueue::MAX_LOCAL_PER_TICK, count($checked));
        $this->assertSame(ModerationQueue::MAX_WAITING - ModerationQueue::MAX_LOCAL_PER_TICK, $queue->waitingCount());
    }

    public function testMessagesWaitingLongerThan15SecondsAreSkipped(): void
    {
        $now = 1000.0;
        $queue = $this->makeQueue($now, $checked, $broken);
        $queue->rememberScores('basal-mini', 'en', 'late slur', ['profanity' => 0.99, 'harassment' => 0.99, 'racism' => 0.99]);

        $queue->add($this->message('m-late', 'late slur'), $this->settings(1, 'balanced'));
        $now += ModerationQueue::MAX_WAIT_SECONDS + 0.5;
        $this->quietly(fn() => $queue->tick());

        $this->assertSame(15, ModerationQueue::MAX_WAIT_SECONDS);
        $this->assertSame([], $checked);
        $this->assertSame([], $broken);
        $this->assertSame(0, $queue->waitingCount());
    }

    public function testPendingRequestsDispatchesDelayedRetryOnlyOnceDue(): void
    {
        $now = 2000.0;
        $requests = new PendingRequests(static function () use (&$now): float {
            return $now;
        });
        $built = 0;
        $errors = [];

        $requests->sendAfter(
            2.5,
            static function () use (&$built): \CurlHandle {
                $built++;
                throw new RuntimeException('boom');
            },
            static function (): void {},
            static function (\Throwable $error) use (&$errors): void {
                $errors[] = $error->getMessage();
            },
        );

        $this->assertSame(1, $requests->delayedCount());
        $this->assertSame(true, $requests->tick());
        $this->assertSame(0, $built);

        $now += 2.4;
        $this->assertSame(true, $requests->tick());
        $this->assertSame(0, $built);

        $now += 0.2;
        $this->assertSame(false, $requests->tick());
        $this->assertSame(1, $built);
        $this->assertSame(['boom'], $errors);
        $this->assertSame(0, $requests->delayedCount());
    }

    public function testPendingRequestsCapsDelayedRetryQueueAndCallsOnErrorOnEviction(): void
    {
        $now = 3000.0;
        $requests = new PendingRequests(static function () use (&$now): float {
            return $now;
        });
        $evicted = 0;

        for ($i = 0; $i < PendingRequests::MAX_DELAYED + 5; $i++) {
            $requests->sendAfter(
                5.0,
                static fn(): \CurlHandle => throw new RuntimeException('never built'),
                static function (): void {},
                static function (\Throwable $error) use (&$evicted): void {
                    if (str_contains($error->getMessage(), 'queue full')) {
                        $evicted++;
                    }
                },
            );
        }

        $this->assertSame(PendingRequests::MAX_DELAYED, $requests->delayedCount());
        $this->assertSame(5, $evicted);
    }

    public function testWarmUpSkipsUnknownModelsCleanlyWithoutAffectingQueueOrCache(): void
    {
        $now = 1000.0;
        $queue = $this->makeQueue($now, $checked, $broken);

        $this->quietly(fn() => $queue->warmUp(['missing-model']));

        $this->assertSame(0, $queue->waitingCount());
        $this->assertSame(0, $queue->cachedScoreCount());
        $this->assertSame([], $checked);
        $this->assertSame([], $broken);
    }

    public function testActiveCategoriesSkipsOffRulesAndAllOffChannelFinishesLocally(): void
    {
        $now = 1000.0;
        $queue = $this->makeQueue($now, $checked, $broken);
        $mixed = $this->settings(1, 'relaxed');
        $mixed['rules']['profanity']['level'] = MessageClassifier::LEVEL_OFF;
        $mixed['rules']['scam'] = ['level' => MessageClassifier::LEVEL_OFF, 'action' => ChannelRule::ACTION_DELETE];

        $this->assertSame(['harassment', 'racism'], ModerationQueue::activeCategories($mixed));

        // a channel with every rule set to off skips the model completely and still completes locally
        $allOff = $this->settings(2, MessageClassifier::LEVEL_OFF);
        $queue->add($this->message('m-off', 'never reaches basal'), $allOff);
        $this->quietly(fn() => $queue->tick());

        $this->assertSame(['m-off'], $checked);
        $this->assertSame([], $broken);
        $this->assertSame(0, $queue->waitingCount());
    }

    public function testScoreCacheMergesPerCategoryScoresAndDetectsMissingCategories(): void
    {
        $now = 1000.0;
        $queue = $this->makeQueue($now, $checked, $broken);

        // channel 1 only asked racism + harassment
        $queue->rememberScores('basal-mini', 'en', 'free nitro link', ['racism' => 0.02, 'harassment' => 0.03]);
        $this->assertSame(['racism' => 0.02, 'harassment' => 0.03], $queue->lookupScores('basal-mini', 'en', 'free nitro link', ['racism']));
        // channel 2 also needs scam, which is not cached yet
        $this->assertSame(null, $queue->lookupScores('basal-mini', 'en', 'free nitro link', ['racism', 'scam']));

        // merging the newly fetched scam score keeps the earlier racism/harassment scores intact
        $queue->rememberScores('basal-mini', 'en', 'free nitro link', ['scam' => 0.96]);
        $this->assertSame(
            ['racism' => 0.02, 'harassment' => 0.03, 'scam' => 0.96],
            $queue->lookupScores('basal-mini', 'en', 'free nitro link', ['racism', 'harassment', 'scam']),
        );
    }

    public function testResolveParallelLimitReadsEnvAndClampsBounds(): void
    {
        $this->assertSame(ModerationQueue::PARALLEL_REQUESTS, ModerationQueue::resolveParallelLimit(false));
        $this->assertSame(ModerationQueue::PARALLEL_REQUESTS, ModerationQueue::resolveParallelLimit(''));
        $this->assertSame(ModerationQueue::PARALLEL_REQUESTS, ModerationQueue::resolveParallelLimit('abc'));
        $this->assertSame(6, ModerationQueue::resolveParallelLimit(' 6 '));
        $this->assertSame(1, ModerationQueue::resolveParallelLimit('0'));
        $this->assertSame(ModerationQueue::MAX_PARALLEL_REQUESTS, ModerationQueue::resolveParallelLimit('99'));
    }

    /**
     * @param list<string>|null $checked
     * @param list<string>|null $broken
     */
    private function makeQueue(float &$now, ?array &$checked, ?array &$broken): ModerationQueue
    {
        $checked = [];
        $broken = [];
        $clock = static function () use (&$now): float {
            return $now;
        };

        return new ModerationQueue(
            new PendingRequests($clock),
            static function (array $message) use (&$broken): void {
                $broken[] = $message['id'];
            },
            static function (array $message) use (&$checked): void {
                $checked[] = $message['id'];
            },
            $clock,
            static fn(string $model): MessageClassifier => new MessageClassifier($model),
        );
    }

    private function message(string $id, string $text): array
    {
        return [
            'id' => $id,
            'serverId' => '100',
            'channelId' => '200',
            'authorId' => '300',
            'authorName' => 'tester',
            'text' => $text,
        ];
    }

    private function settings(int $channelId, string $level): array
    {
        return [
            'channelId' => $channelId,
            'name' => "chan-$channelId",
            'model' => 'basal-mini',
            'language' => 'en',
            'timeoutSeconds' => 600,
            'escalationAfter' => 0,
            'escalationWindowMinutes' => 60,
            'rules' => [
                'profanity' => ['level' => $level, 'action' => ChannelRule::ACTION_DELETE],
                'harassment' => ['level' => $level, 'action' => ChannelRule::ACTION_DELETE],
                'racism' => ['level' => $level, 'action' => ChannelRule::ACTION_DELETE],
            ],
        ];
    }

    /** Runs $fn while suppressing Log::line() stdout so bin/test.php output stays concise. */
    private function quietly(callable $fn): void
    {
        ob_start();

        try {
            $fn();
        } finally {
            ob_end_clean();
        }
    }
}
