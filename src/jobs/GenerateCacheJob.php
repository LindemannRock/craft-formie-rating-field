<?php
/**
 * Formie Rating Field plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2025-2026 LindemannRock
 */

namespace lindemannrock\formieratingfield\jobs;

use Craft;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Queue as QueueHelper;
use craft\queue\BaseJob;
use craft\queue\jobs\Proxy;
use craft\queue\Queue;
use DateTime;
use lindemannrock\base\helpers\DateFormatHelper;
use lindemannrock\base\helpers\ScheduleHelper;
use lindemannrock\base\traits\QueueTtrTrait;
use lindemannrock\formieratingfield\FormieRatingField;
use lindemannrock\formieratingfield\services\StatisticsCacheScheduler;
use lindemannrock\formieratingfield\services\StatisticsService;
use verbb\formie\elements\Form;
use yii\queue\ExecEvent;
use yii\queue\PushEvent;
use yii\queue\RetryableJobInterface;

/**
 * Generate Cache Job
 *
 * Automatically generates statistics cache for all forms with rating fields.
 *
 * Site dimension: only the cross-site aggregate (siteId='all') is pre-warmed.
 * Per-site queries compute live on first load (no cache hit) and are then stored
 * on save, but are not iterated here. Pre-warming every (form × field × dateRange × site)
 * combination would multiply queue size by the number of editable sites with no
 * meaningful benefit for the typical single-site or cross-site view.
 *
 * @author LindemannRock
 * @since 3.10.0
 */
class GenerateCacheJob extends BaseJob implements RetryableJobInterface
{
    use QueueTtrTrait;

    private const DATE_RANGES = ['last7days', 'last30days', 'last90days', 'all'];

    // Only populated by a real queue reservation. Direct executions have no row to resume.
    private ?string $reservationId = null;

    /**
     * @var list<array{formId: int, fieldHandle: string, dateRange: string, groupBy: ?string}>|null
     * Remaining batches in reverse order. Public for Yii's JSON queue serializer.
     * @internal
     * @since 4.0.1
     */
    public ?array $remainingBatches = null;

    /**
     * @var list<string> Committed Craft rows awaiting proxy notification.
     * @internal
     * @since 4.0.1
     */
    public array $pendingNotifications = [];

    /**
     * @internal
     * @since 4.0.1
     */
    public static function onReservation(ExecEvent $event): void
    {
        if ($event->job instanceof self) {
            $event->job->reservationId = (string)$event->id;
        }
    }

    /**
     * @var bool Whether to reschedule after completion
     */
    public bool $reschedule = false;

    /**
     * @var bool Whether this row is the recurring scheduler master job
     *
     * @since 3.20.0
     */
    public bool $scheduledMaster = false;

    /**
     * @var string Stable ownership token for the portable recurring chain
     *
     * @since 3.22.0
     */
    public string $recurringOwner = '';

    /**
     * @var string|null Next run time display string
     */
    public ?string $nextRunTime = null;

    /**
     * @var int|null Specific form ID to generate (null = all forms)
     */
    public ?int $formId = null;

    /**
     * @var string|null Specific field handle to process
     */
    public ?string $fieldHandle = null;

    /**
     * @var string|null Specific date range to process
     */
    public ?string $dateRange = null;

    /**
     * @var string|null Specific groupBy field to process
     */
    public ?string $groupBy = null;

    /**
     * @var int Current batch number
     */
    public int $currentBatch = 1;

    /**
     * @var int Total batches
     */
    public int $totalBatches = 1;

    /**
     * @inheritdoc
     */
    public function canRetry($attempt, $error): bool
    {
        return false;
    }

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();

        if ($this->reschedule && !$this->nextRunTime) {
            $this->nextRunTime = $this->formatNextRunTime($this->calculateNextRun());
        }
    }

    /**
     * @inheritdoc
     */
    public function execute($queue): void
    {
        $statisticsService = FormieRatingField::$plugin->statistics;

        // A job with no field handle is a master job. It expands into concrete
        // per-field batches for either all forms or one requested form.
        if ($this->currentBatch === 1 && $this->fieldHandle === null) {
            if ($queue instanceof Queue && $this->reservationId !== null) {
                $this->resumeMaster($queue, $this->reservationId);
            } else {
                $this->planBatches($statisticsService);
                while ($this->remainingBatches !== []) {
                    $this->pushNextBatch(Craft::$app->getQueue());
                }
                if ($this->reschedule) {
                    $this->scheduleNext();
                }
            }

            return;
        }

        // Process this specific batch
        $this->processBatch($statisticsService, $queue);
    }

    private function planBatches(StatisticsService $statistics): void
    {
        $batches = [];
        if ($this->formId === null) {
            $statistics->clearAllCache();
            foreach ($statistics->getFormsWithRatingFields() as $item) {
                if ($item['form'] instanceof Form) {
                    array_push($batches, ...$this->buildBatchesForForm($statistics, $item['form']));
                }
            }
        } else {
            $form = Form::find()->id($this->formId)->one();
            if ($form instanceof Form) {
                $statistics->clearCacheForForm($this->formId);
                $batches = $this->buildBatchesForForm($statistics, $form);
            } else {
                Craft::warning("Skipping cache generation for missing form ID {$this->formId}", __METHOD__);
            }
        }

        $this->totalBatches = count($batches);
        $this->remainingBatches = array_reverse($batches);
    }

    private function pushNextBatch(\yii\queue\Queue $queue): void
    {
        $batch = array_pop($this->remainingBatches);
        $id = $queue->push(new self($batch + [
            'currentBatch' => $this->totalBatches - count($this->remainingBatches),
            'totalBatches' => $this->totalBatches,
        ]));
        if ($id === null) {
            throw new \RuntimeException('Statistics cache batch admission was declined.');
        }
    }

    private function resumeMaster(Queue $queue, string $id): void
    {
        $component = $queue === Craft::$app->getQueue()
            ? 'queue'
            : array_search($queue, Craft::$app->getComponents(false), true);
        if (!is_string($component) || $queue->db->getTransaction() !== null) {
            throw new \RuntimeException('Cache generation requires a registered queue and an independent transaction.');
        }

        $notified = null;
        do {
            $step = $this->advance($queue, $id, $component, $notified);
            if ($step === 'schedule') {
                // Keep the scheduler mutex through commit so bootstrap and settings changes see the successor.
                $result = (new StatisticsCacheScheduler())->withPendingAdmission(
                    FormieRatingField::$plugin->getSettings(),
                    function(callable $ensure) use ($queue, $id, $component): void {
                        $this->advance($queue, $id, $component, null, $ensure);
                    },
                );
                if ($result->missedLock()) {
                    throw new \RuntimeException('Unable to acquire the recurring statistics cache schedule lock.');
                }
            } elseif ($step !== null && $step !== 'continue') {
                $this->notifyProxy($queue, $component, $step);
                $notified = $step;
            }
        } while ($step !== null);
    }

    /** Return the next proxy row ID, schedule/continue, or null when the master is finished. */
    private function advance(Queue $queue, string $id, string $component, ?string $notified, ?callable $ensure = null): ?string
    {
        $db = $queue->db;
        return $db->transaction(function() use ($queue, $db, $id, $component, $notified, $ensure): ?string {
            $exists = $db->createCommand('SELECT [[id]] FROM ' . $db->quoteTableName($queue->tableName) .
                ' WHERE [[id]] = :id FOR UPDATE', [':id' => $id])->queryScalar();
            if ($exists === false) {
                return null;
            }
            $stored = $queue->getJobDetails($id)['job'];
            if (!$stored instanceof self) {
                throw new \RuntimeException('The statistics cache master row changed.');
            }
            $pending = $stored->pendingNotifications[0] ?? null;
            if ($pending !== null) {
                if ($pending !== $notified) {
                    return $pending;
                }
                array_shift($stored->pendingNotifications);
            } elseif ($stored->remainingBatches === null) {
                // No child can commit until invalidation and the original matrix are checkpointed.
                $stored->planBatches(FormieRatingField::$plugin->statistics);
            } elseif ($stored->remainingBatches !== []) {
                $stored->deferNotifications($queue, $component, fn() => $stored->pushNextBatch($queue));
            } elseif ($stored->reschedule) {
                if ($ensure === null) {
                    return 'schedule';
                }
                $stored->deferNotifications($queue, $component, $ensure);
                $stored->reschedule = false;
            } else {
                return null;
            }
            $db->createCommand()->update($queue->tableName, [
                'job' => $queue->serializer->serialize($stored),
                'timeUpdated' => DateTimeHelper::currentTimeStamp(),
            ], ['id' => $id])->execute();
            return 'continue';
        });
    }

    /** Craft publishes its proxy envelope during push, before the enclosing DB transaction commits. */
    private function deferNotifications(Queue $queue, string $component, callable $push): void
    {
        $proxy = $queue->proxyQueue;
        if ($proxy === null) {
            $push();
            return;
        }
        $capture = function(PushEvent $event) use ($component): void {
            if ($event->job instanceof Proxy && $event->job->queue === $component) {
                $this->pendingNotifications[] = (string)$event->job->jobId;
                $event->handled = true;
            }
        };
        $proxy->on(Queue::EVENT_BEFORE_PUSH, $capture, null, false);
        try {
            $push();
        } finally {
            $proxy->off(Queue::EVENT_BEFORE_PUSH, $capture);
        }
    }

    private function notifyProxy(Queue $queue, string $component, string $id): void
    {
        $child = $queue->db->usePrimary(fn() => (new Query())->from($queue->tableName)
            ->select(['timePushed', 'delay', 'priority', 'ttr'])
            ->where(['id' => $id, 'timeUpdated' => null, 'fail' => false])->one($queue->db));
        if ($child === false || $queue->proxyQueue === null) {
            return;
        }
        $delay = max(0, $child['timePushed'] + $child['delay'] - DateTimeHelper::currentTimeStamp());
        $priority = (int)$child['priority'];
        $proxy = new Proxy(['queue' => $component, 'jobId' => $id]);
        if (QueueHelper::push($proxy, $priority === 1024 ? null : $priority, $delay, (int)$child['ttr'], $queue->proxyQueue) === null) {
            throw new \RuntimeException('Statistics cache proxy notification was declined.');
        }
    }

    /**
     * Build the pre-warm batch matrix for one form.
     *
     * @return list<array{formId: int, fieldHandle: string, dateRange: string, groupBy: string|null}>
     */
    private function buildBatchesForForm(StatisticsService $statisticsService, Form $form): array
    {
        $ratingFields = $statisticsService->getRatingFieldsForForm($form);
        $groupableFields = $statisticsService->getGroupableFieldsForForm($form);
        $batches = [];

        foreach ($ratingFields as $field) {
            foreach (self::DATE_RANGES as $range) {
                $batches[] = [
                    'formId' => (int)$form->id,
                    'fieldHandle' => $field->handle,
                    'dateRange' => $range,
                    'groupBy' => null,
                ];

                foreach ($groupableFields as $groupField) {
                    $batches[] = [
                        'formId' => (int)$form->id,
                        'fieldHandle' => $field->handle,
                        'dateRange' => $range,
                        'groupBy' => $groupField['handle'],
                    ];
                }
            }
        }

        return $batches;
    }

    /**
     * Process a single batch
     */
    private function processBatch(StatisticsService $statisticsService, $queue): void
    {
        // Get the specific form and field
        $form = \verbb\formie\elements\Form::find()->id($this->formId)->one();

        if (!$form instanceof Form) {
            return;
        }

        $ratingFields = $statisticsService->getRatingFieldsForForm($form);
        $field = null;

        foreach ($ratingFields as $ratingField) {
            if ($ratingField->handle === $this->fieldHandle) {
                $field = $ratingField;
                break;
            }
        }

        if (!$field) {
            return;
        }

        if ($this->groupBy !== null) {
            $groupableHandles = array_column($statisticsService->getGroupableFieldsForForm($form), 'handle');
            if (!in_array($this->groupBy, $groupableHandles, true)) {
                Craft::warning(
                    "Skipping grouped cache batch for form '{$form->handle}' (id {$form->id}) because groupBy '{$this->groupBy}' is no longer groupable.",
                    __METHOD__
                );

                return;
            }
        }

        // Update progress
        $this->setProgress($queue, $this->currentBatch / $this->totalBatches,
            Craft::t('formie-rating-field', 'Batch {current} of {total}: {form} - {field}', [
                'current' => $this->currentBatch,
                'total' => $this->totalBatches,
                'form' => $form->title,
                'field' => $field->label,
            ])
        );

        // Resolve the cache filename for generation logging (always siteId='all' for pre-warming)
        $cacheFilename = $statisticsService->getCacheFilename($form->id, $field, $this->dateRange, $this->groupBy, 'all');
        Craft::info("Generating cache for: {$cacheFilename}", __METHOD__);

        // Generate cache for this specific combination (will save it).
        // siteId='all' is explicitly passed — the job only pre-warms cross-site aggregates.
        $statisticsService->getFieldStatistics($form, $field, $this->dateRange, $this->groupBy, 'all');

        Craft::info("Completed batch {$this->currentBatch}/{$this->totalBatches}", __METHOD__);
    }

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): ?string
    {
        $settings = FormieRatingField::$plugin->getSettings();

        // Show batch info if this is a specific batch
        if ($this->fieldHandle !== null && $this->totalBatches > 1) {
            return Craft::t('formie-rating-field', '{pluginName}: Generating cache (batch {current} of {total})', [
                'pluginName' => $settings->getDisplayName(),
                'current' => $this->currentBatch,
                'total' => $this->totalBatches,
            ]);
        }

        $description = Craft::t('formie-rating-field', '{pluginName}: Generating statistics cache', [
            'pluginName' => $settings->getDisplayName(),
        ]);

        if ($this->nextRunTime) {
            $description .= " ({$this->nextRunTime})";
        }

        return $description;
    }

    /**
     * Calculate delay until next run based on schedule
     */
    public function calculateNextRunDelay(): int
    {
        $settings = FormieRatingField::$plugin->getSettings();
        $schedule = $settings->getEffectiveCacheGenerationSchedule();

        return ScheduleHelper::calculateDelaySeconds($schedule);
    }

    /**
     * Calculate the next scheduled run.
     */
    private function calculateNextRun(): ?DateTime
    {
        $settings = FormieRatingField::$plugin->getSettings();

        return ScheduleHelper::calculateNext($settings->getEffectiveCacheGenerationSchedule());
    }

    /**
     * Format the next run for the serialized queue description.
     */
    private function formatNextRunTime(?DateTime $nextRun): ?string
    {
        if ($nextRun === null) {
            return null;
        }

        return DateFormatHelper::formatCompactDatetimeFromSettings(
            $nextRun,
            FormieRatingField::$plugin->getSettings(),
            null,
            false,
            pluginHandle: 'formie-rating-field',
        );
    }

    /**
     * Schedule next run
     */
    private function scheduleNext(): void
    {
        $result = (new StatisticsCacheScheduler())->ensurePending(FormieRatingField::$plugin->getSettings());

        if ($result->wasCreated()) {
            Craft::info('Scheduled next cache generation', __METHOD__);
        }
    }
}
