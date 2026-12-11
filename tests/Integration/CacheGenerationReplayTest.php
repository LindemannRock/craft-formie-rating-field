<?php
/**
 * LindemannRock Formie Rating Field
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\formieratingfield\tests\Integration;

use Craft;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\queue\jobs\Proxy;
use craft\queue\Queue;
use lindemannrock\formieratingfield\console\controllers\CacheController;
use lindemannrock\formieratingfield\fields\Rating;
use lindemannrock\formieratingfield\FormieRatingField;
use lindemannrock\formieratingfield\jobs\GenerateCacheJob;
use lindemannrock\formieratingfield\services\StatisticsCacheScheduler;
use lindemannrock\formieratingfield\tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use verbb\formie\elements\Form;
use verbb\formie\fields\SingleLineText;
use verbb\formie\models\FieldLayout;
use yii\db\Connection;
use yii\queue\ExecEvent;
use yii\queue\PushEvent;
use yii\queue\serializers\JsonSerializer;

/**
 * Runs interrupted reservations in a disposable Craft project.
 *
 * @since 4.0.1
 */
final class CacheGenerationReplayTest extends TestCase
{
    public static function interruptionPoints(): iterable
    {
        yield 'unacknowledged master' => ['ack', false, false, false];
        yield 'before first child' => ['before', false, false, false];
        yield 'uncommitted first child' => ['insert', false, false, false];
        yield 'finished first child' => ['partial', false, false, false];
        yield 'overlapping workers' => ['overlap', true, true, false];
        yield 'scheduled successor' => ['ack', true, false, true];
    }

    #[DataProvider('interruptionPoints')]
    public function testReservationFinishesEachPlannedBatchOnce(string $point, bool $all, bool $grouped, bool $recurring): void
    {
        $originalDb = Craft::$app->getDb();
        $originalQueue = Craft::$app->getQueue();
        $settings = FormieRatingField::$plugin->getSettings();
        $schedule = $settings->cacheGenerationSchedule;
        // The scheduler and all-form invalidation must see only this runner's database and storage.
        self::assertMatchesRegularExpression('/^formie-rating-field-fixture-[a-f0-9]{16}$/', basename(dirname(Craft::$app->getPath()->getStoragePath())));
        self::assertMatchesRegularExpression('/dbname=frf_qg_[a-f0-9]{16}$/', $originalDb->dsn);
        $db = clone $originalDb;
        $channel = 'rating-test-' . bin2hex(random_bytes(8));
        $queue = new Queue(['db' => $db, 'channel' => $channel]);
        $pid = null;
        $paused = false;
        try {
            $settings->cacheGenerationSchedule = $recurring ? 'daily' : 'disabled';
            $form = $this->ratingForm($grouped);
            $forms = [$form];
            if ($grouped) {
                $forms[] = $this->ratingForm(false);
            }
            Craft::$app->set('db', $db);
            Craft::$app->set('queue', $queue);
            [$expected, $files] = $this->batchMatrix($forms, $grouped);
            $file = reset($files);
            $master = new GenerateCacheJob([
                'formId' => $all ? null : (int)$form->id,
                'reschedule' => $recurring,
                'scheduledMaster' => $recurring,
                'recurringOwner' => $recurring ? StatisticsCacheScheduler::RECURRING_OWNER : '',
            ]);
            $id = (string)$queue->ttr(1)->push($master);
            $pid = $this->startWorker($queue, $id, $point);
            self::assertSame($pid, pcntl_waitpid($pid, $status, WUNTRACED));
            if (!pcntl_wifstopped($status)) {
                $pid = null;
            }
            self::assertFalse($queue->isFailed($id), (string)($queue->getJobDetails($id)['error'] ?? ''));
            if ($point === 'overlap') {
                self::assertSame(SIGSTOP, pcntl_wstopsig($status));
            } else {
                self::assertSame(SIGKILL, pcntl_wtermsig($status));
            }
            [$before, $scheduled] = $this->waiting($queue);
            $count = match ($point) {
                'before', 'insert' => 0,
                'ack' => count($expected),
                default => 1,
            };
            self::assertCount($count, $before);
            self::assertCount((int)$recurring, $scheduled);
            $completed = [];
            $hash = null;
            if ($point === 'partial' || $point === 'overlap' || $recurring) {
                $first = array_key_first($before);
                self::assertNotNull($first);
                $this->runJob($queue, (string)$first);
                $completed[$first] = $before[$first];
                $firstIndex = array_search($before[$first], $expected, true);
                self::assertIsInt($firstIndex);
                $file = $files[$firstIndex];
                self::assertFileExists($file);
                $hash = hash_file('sha256', $file);
            }
            $attempts = [];
            $queue->on(Queue::EVENT_BEFORE_EXEC, static function(ExecEvent $event) use (&$attempts, $id): void {
                if ((string)$event->id === $id) {
                    $attempts[] = $event->attempt;
                }
            });
            DateTimeHelper::pause(new \DateTime('@' . (time() + 10)));
            $paused = true;
            $this->runJob($queue, $id);
            self::assertSame([2], $attempts);
            if ($pid !== null) {
                posix_kill($pid, SIGCONT);
                pcntl_waitpid($pid, $status);
                $pid = null;
                self::assertTrue(pcntl_wifexited($status));
                self::assertSame(0, pcntl_wexitstatus($status));
            }
            [$waiting, $next] = $this->waiting($queue);
            self::assertSame($scheduled, $next);
            if ($hash !== null) {
                self::assertFileExists($file);
                self::assertSame($hash, hash_file('sha256', $file));
            }
            self::assertEqualsCanonicalizing($expected, array_values($completed + $waiting));
            self::assertSame([], array_diff_key($before, $completed + $waiting));
            foreach (array_keys($waiting) as $childId) {
                $this->runJob($queue, (string)$childId);
            }
            foreach ($files as $path) {
                self::assertFileExists($path);
            }
            if ($recurring) {
                DateTimeHelper::resume();
                DateTimeHelper::pause(new \DateTime('@' . (time() + 2 * 86400)));
                $this->runJob($queue, $next[0]);
            } else {
                $controller = new CacheController('cache', FormieRatingField::$plugin);
                $controller->formId = $master->formId;
                self::assertSame(0, $controller->actionGenerate());
                [$requests] = $this->waiting($queue);
                self::assertCount(1, $requests);
                $this->runJob($queue, (string)array_key_first($requests));
            }
            foreach ($files as $path) {
                self::assertFileDoesNotExist($path);
            }
            [$fresh, $following] = $this->waiting($queue);
            self::assertEqualsCanonicalizing($expected, array_values($fresh));
            self::assertSame([], array_intersect_key($fresh, $completed + $waiting));
            self::assertCount((int)$recurring, $following);
            self::assertSame([], array_intersect($next, $following));
            foreach (array_keys($fresh) as $childId) {
                $this->runJob($queue, (string)$childId);
            }
            foreach ($files as $path) {
                self::assertFileExists($path);
            }
        } finally {
            if ($pid > 0) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
            if ($paused) {
                DateTimeHelper::resume();
            }
            $db->createCommand()->delete($queue->tableName, ['channel' => $channel])->execute();
            $settings->cacheGenerationSchedule = $schedule;
            Craft::$app->set('db', $originalDb);
            Craft::$app->set('queue', $originalQueue);
            $db->close();
        }
    }

    public function testProxyRetryPublishesTheCommittedChildIdWithJsonSerialization(): void
    {
        $queue = Craft::$app->getQueue();
        self::assertInstanceOf(Queue::class, $queue);
        $form = $this->ratingForm(false);
        $serializer = $queue->serializer;
        $originalProxy = $queue->proxyQueue;
        $proxy = new \yii\queue\sync\Queue();
        $ids = [];
        $record = static function(PushEvent $event) use (&$ids): void {
            $ids[] = (string)$event->id;
        };
        $queue->on(Queue::EVENT_AFTER_PUSH, $record);
        try {
            $queue->serializer = new JsonSerializer();
            $queue->proxyQueue = $proxy;
            $id = (string)$queue->push(new GenerateCacheJob(['formId' => (int)$form->id]));
            $notices = [];
            $proxy->on(Queue::EVENT_BEFORE_PUSH, static function(PushEvent $event) use (&$notices, $queue): void {
                self::assertInstanceOf(Proxy::class, $event->job);
                self::assertNull($queue->db->getTransaction());
                $notices[] = (string)$event->job->jobId;
                if (count($notices) === 1) {
                    throw new \RuntimeException('Lost proxy acknowledgement.');
                }
            });
            self::assertTrue($queue->executeJob($id));
            self::assertTrue($queue->isFailed($id));
            self::assertSame([$id, $notices[0]], $ids);
            $queue->retry($id);
            $this->runJob($queue, $id);
            self::assertCount(5, $ids);
            self::assertSame([$ids[1], $id, ...array_slice($ids, 1)], $notices);
        } finally {
            $queue->off(Queue::EVENT_AFTER_PUSH, $record);
            $queue->proxyQueue = $originalProxy;
            $queue->serializer = $serializer;
            foreach ($ids as $row) {
                $queue->release($row);
            }
        }
    }

    /** @param list<Form> $forms */
    private function batchMatrix(array $forms, bool $grouped): array
    {
        $expected = [];
        $files = [];
        foreach ($forms as $index => $form) {
            $rating = $this->statistics->getRatingFieldByHandle($form, 'rating');
            self::assertInstanceOf(Rating::class, $rating);
            foreach (['last7days', 'last30days', 'last90days', 'all'] as $range) {
                foreach ($grouped && $index === 0 ? [null, 'team'] : [null] as $group) {
                    $expected[] = [(int)$form->id, 'rating', $range, $group];
                    $path = $this->statisticsCachePath() .
                        $this->statistics->getCacheFilename((int)$form->id, $rating, $range, $group);
                    $files[] = $path;
                    $this->trackFormieFixtureCacheFile($form, $path);
                }
            }
        }
        return [$expected, $files];
    }

    private function startWorker(Queue $queue, string $id, string $point): int
    {
        $queue->db->close();
        $pid = pcntl_fork();
        if ($pid === 0) {
            try {
                $this->interruptWorker($queue, $id, $point);
                pcntl_exec('/bin/true');
            } catch (\Throwable $error) {
                fwrite(STDERR, $error->getMessage() . PHP_EOL);
                pcntl_exec('/bin/false');
            } finally {
                posix_kill(posix_getpid(), SIGKILL);
            }
        }
        self::assertGreaterThan(0, $pid);
        return $pid;
    }

    private function runJob(Queue $queue, string $id): void
    {
        self::assertTrue($queue->executeJob($id));
        self::assertTrue($queue->isDone($id), $queue->isFailed($id) ? (string)$queue->getJobDetails($id)['error'] : $id);
    }

    private function interruptWorker(Queue $queue, string $id, string $point): void
    {
        $stop = static fn() => posix_kill(posix_getpid(), $point === 'overlap' ? SIGSTOP : SIGKILL);
        if ($point === 'ack') {
            $queue->on(Queue::EVENT_AFTER_EXEC, $stop);
        } elseif ($point === 'before') {
            $queue->on(Queue::EVENT_BEFORE_PUSH, $stop);
        } elseif ($point === 'insert') {
            $queue->on(Queue::EVENT_AFTER_PUSH, $stop);
        } else {
            $listener = static function(PushEvent $event) use ($queue, $stop, &$listener): void {
                $queue->off(Queue::EVENT_AFTER_PUSH, $listener);
                if ($queue->db->getTransaction() === null) {
                    $stop();
                    return;
                }
                $committed = static function() use ($queue, $stop, &$committed): void {
                    $queue->db->off(Connection::EVENT_COMMIT_TRANSACTION, $committed);
                    $stop();
                };
                $queue->db->on(Connection::EVENT_COMMIT_TRANSACTION, $committed);
            };
            $queue->on(Queue::EVENT_AFTER_PUSH, $listener);
        }
        $this->runJob($queue, $id);
    }

    private function waiting(Queue $queue): array
    {
        $ids = (new Query())->select('id')->from($queue->tableName)->where([
            'channel' => $queue->channel, 'timeUpdated' => null, 'fail' => false,
        ])->orderBy('id')->column($queue->db);
        $children = [];
        $scheduled = [];
        foreach ($ids as $id) {
            $job = $queue->getJobDetails((string)$id)['job'];
            if (!$job instanceof GenerateCacheJob) {
                continue;
            }
            if ($job->scheduledMaster) {
                $scheduled[] = (string)$id;
            } else {
                $children[$id] = [$job->formId, $job->fieldHandle, $job->dateRange, $job->groupBy];
            }
        }
        return [$children, $scheduled];
    }

    private function ratingForm(bool $grouped): Form
    {
        $form = new Form();
        $form->title = $this->nextTestMarker('Cache replay ', 'form');
        $form->handle = $this->nextTestMarker('cacheReplay', 'form');
        $fields = [['type' => Rating::class, 'handle' => 'rating', 'label' => 'Rating']];
        if ($grouped) {
            $fields[] = ['type' => SingleLineText::class, 'handle' => 'team', 'label' => 'Team'];
        }
        $layout = new FieldLayout();
        $layout->setPages([['label' => 'Page', 'rows' => [['fields' => $fields]]]]);
        $form->setFormLayout($layout);
        return $this->saveTestForm($form);
    }
}
