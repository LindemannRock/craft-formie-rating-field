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
use craft\console\Request as ConsoleRequest;
use craft\web\Response;
use lindemannrock\base\helpers\ExportHelper;
use lindemannrock\formieratingfield\controllers\StatisticsController;
use lindemannrock\formieratingfield\fields\Rating;
use lindemannrock\formieratingfield\FormieRatingField;
use lindemannrock\formieratingfield\services\StatisticsService;
use lindemannrock\formieratingfield\tests\TestCase;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use verbb\formie\content\ContentEncryption;
use verbb\formie\elements\Form;
use verbb\formie\elements\Submission;
use verbb\formie\fields\Group;
use verbb\formie\fields\Password;
use verbb\formie\fields\SingleLineText;
use verbb\formie\Formie;
use verbb\formie\models\FieldLayout;
use verbb\formie\models\Settings as FormieSettings;
use yii\web\BadRequestHttpException;

/**
 * Covers the literal zero group value across detail and export actions.
 *
 * @since 3.22.0
 */
final class StatisticsControllerZeroGroupValueTest extends TestCase
{
    private ?object $originalRequest = null;
    private ?object $originalResponse = null;

    protected function tearDown(): void
    {
        if ($this->originalRequest !== null) {
            Craft::$app->set('request', $this->originalRequest);
        }
        if ($this->originalResponse !== null) {
            Craft::$app->set('response', $this->originalResponse);
        }

        try {
            parent::tearDown();
        } finally {
            Craft::$app->getSites()->refreshSites();
        }
    }

    public function testZeroReachesPaginatedDetailAndEveryEnabledExportRepresentation(): void
    {
        $form = $this->seedForm();
        $service = new ZeroGroupStatisticsService();
        $this->swapPluginComponent('formie-rating-field', 'statistics', $service);
        $controller = new ZeroGroupStatisticsController('statistics', FormieRatingField::$plugin);

        $this->installRequest(queryParams: ['groupBy' => 'branch']);
        $detailResponse = $controller->actionGroupDetail((int)$form->id, '0');

        self::assertSame(200, $detailResponse->getStatusCode());
        self::assertSame('0', $controller->renderVariables['groupValue'] ?? null);
        self::assertSame(['0'], $service->paginatedGroupValues);

        $hash = password_hash('synthetic export fixture', PASSWORD_DEFAULT);
        $key = ContentEncryption::generateKey();
        $privateValue = [
            '__formie_enc' => 2,
            'k' => $key->id,
            'c' => ContentEncryption::encryptV2('"private fixture"', $key),
        ];
        $uids = array_column($form->getFields(), 'uid', 'handle');
        foreach ([$privateValue, 'readable on second row'] as $i => $note) {
            $submission = new Submission();
            $submission->setForm($form);
            $submission->id = 101 + $i;
            $submission->dateCreated = new \DateTime('2026-12-09');
            $submission->setFieldContent([
                $uids['branch'] => '0',
                $uids['score'] => 2.5 + $i,
                $uids['passcode'] => $hash,
                $uids['note'] => $note,
                $uids['comment'] => "answer $i",
                $uids['details'] => ['nestedPass' => $hash],
            ]);
            self::assertSame($i === 0, $submission->hasLockedContent());
            $service->submissions[] = $submission;
        }

        $settings = FormieRatingField::$plugin->getSettings();
        $previousJson = $settings->exportsJson;
        try {
            $settings->exportsJson = true;
            ExportHelper::clearConfigCache();
            $enabledFormats = ExportHelper::getEnabledFormats('formie-rating-field');
            self::assertEqualsCanonicalizing(['csv', 'excel', 'json'], $enabledFormats);

            foreach ($enabledFormats as $format) {
                $this->installRequest(bodyParams: [
                    'formId' => $form->id,
                    'groupBy' => 'branch',
                    'groupValue' => '0',
                    'dateRange' => 'all',
                    'format' => $format,
                    'siteId' => 'all',
                ]);
                $response = $controller->actionExportGroup();
                $content = $response->content;

                self::assertSame(200, $response->getStatusCode());
                self::assertIsString($content);
                self::assertNotSame('', $content);
                self::assertStringContainsString('attachment;', (string)$response->getHeaders()->get('Content-Disposition'));

                if ($format === 'json') {
                    $payload = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
                    self::assertSame('0', $payload['groupValue'] ?? null);
                    self::assertSame(2, $payload['totalSubmissions']);
                    self::assertSame([101, 102], array_column($payload['submissions'], 'id'));
                    foreach ($payload['submissions'] as $i => $row) {
                        $fields = $row['fields'];
                        self::assertSame(2.5 + $i, $fields['score']['value']);
                        self::assertSame("answer $i", $fields['comment']['value']);
                        self::assertSame($i === 0 ? '[encrypted: unavailable]' : 'readable on second row', $fields['note']['value']);
                        self::assertMatchesRegularExpression('/^•+$/u', $fields['passcode']['value']);
                        self::assertStringContainsString('•', json_encode($fields['details']['value'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                    }
                    self::assertStringNotContainsString($hash, $content);
                } else {
                    $rows = $this->readTable($format, $content);
                    self::assertCount(3, $rows);
                    foreach (array_slice($rows, 1) as $i => $row) {
                        self::assertSame((string)(101 + $i), (string)$row[1]);
                        self::assertSame('0', $row[2]);
                        self::assertMatchesRegularExpression('/^•+$/u', $row[3]);
                        self::assertSame($i === 0 ? '[encrypted: unavailable]' : 'readable on second row', $row[4]);
                        self::assertSame("answer $i", $row[5]);
                        self::assertStringContainsString('•', $row[6]);
                        self::assertStringNotContainsString($hash, implode(' ', $row));
                    }
                }
            }

            self::assertSame(
                array_fill(0, count($enabledFormats), '0'),
                $service->exportGroupValues,
            );
        } finally {
            $settings->exportsJson = $previousJson;
            ExportHelper::clearConfigCache();
        }
        foreach ($service->receivedSiteScopes as $scope) {
            self::assertIsArray($scope);
        }
    }

    public function testStatisticsWorkbookSeparatesGroupLabelsFromNumericScores(): void
    {
        $form = $this->seedForm();
        $this->actingAs(new \craft\elements\User(['admin' => true]));
        Craft::$app->getSites()->refreshSites();
        foreach ([2, 3] as $score) {
            $submission = new Submission();
            $submission->setForm($form);
            $submission->title = $this->nextTestMarker('rating', 'submission');
            $submission->siteId = Craft::$app->getSites()->getPrimarySite()->id;
            $submission->isIncomplete = false;
            $submission->isSpam = false;
            $submission->setFieldValue('branch', '0');
            $submission->setFieldValue('score', $score);
            $this->saveTestElement($submission, false, false, false);
        }

        $this->installRequest(bodyParams: [
            'formId' => $form->id,
            'groupBy' => 'branch',
            'dateRange' => 'all',
            'format' => 'excel',
        ]);
        $controller = new ZeroGroupStatisticsController('statistics', FormieRatingField::$plugin);
        $bytes = $controller->actionExport()->content;
        $path = $this->createTrackedTempDirectory('statistics-') . '/statistics.xlsx';
        self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        $book = (new Xlsx())->load($path);
        try {
            self::assertSame(3, $book->getSheetCount());
            self::assertSame(2.5, $book->getSheet(0)->getCell('K2')->getValue());
            self::assertSame(2.5, $book->getSheet(0)->getCell('L2')->getValue());
            self::assertEqualsCanonicalizing([2, 3], array_column(array_slice($book->getSheet(1)->toArray(null, false, false), 1), 3));
            self::assertSame('0', $book->getSheet(2)->getCell('A2')->getValue());
            self::assertSame(2, $book->getSheet(2)->getCell('B2')->getValue());
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function testEmptyAndArrayGroupValuesRemainRejected(): void
    {
        $form = $this->seedForm();
        $service = new ZeroGroupStatisticsService();
        $this->swapPluginComponent('formie-rating-field', 'statistics', $service);
        $controller = new ZeroGroupStatisticsController('statistics', FormieRatingField::$plugin);
        $rejected = 0;

        foreach (['', ['0']] as $groupValue) {
            $this->installRequest(bodyParams: [
                'formId' => $form->id,
                'groupBy' => 'branch',
                'groupValue' => $groupValue,
                'format' => 'csv',
            ]);

            try {
                $controller->actionExportGroup();
            } catch (BadRequestHttpException) {
                $rejected++;
            }
        }

        self::assertSame(2, $rejected);
        self::assertSame([], $service->exportGroupValues);

        foreach ([null, ''] as $groupValue) {
            try {
                $controller->actionGroupDetail((int)$form->id, $groupValue);
            } catch (BadRequestHttpException) {
                $rejected++;
            }
        }

        self::assertSame(4, $rejected);
        self::assertSame([], $service->paginatedGroupValues);
    }

    private function readTable(string $format, string $content): array
    {
        if ($format === 'csv') {
            return array_map(
                static fn(string $line): array => str_getcsv($line, escape: '\\'),
                explode("\n", trim($content)),
            );
        }

        $file = tempnam(sys_get_temp_dir(), 'group-export-');
        self::assertIsString($file);
        try {
            file_put_contents($file, $content);
            $book = (new Xlsx())->load($file);
            try {
                return $book->getActiveSheet()->toArray(null, false, false);
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            unlink($file);
        }
    }

    private function seedForm(): Form
    {
        $form = new Form();
        $form->title = $this->nextTestMarker('Zero group controller ', 'form');
        $form->handle = $this->nextTestMarker('zeroGroupController', 'form');
        $layout = new FieldLayout();
        $layout->setPages([[
            'label' => 'Page 1',
            'rows' => [[
                'fields' => [[
                    'type' => SingleLineText::class,
                    'handle' => 'branch',
                    'label' => 'Branch',
                ], [
                    'type' => Password::class, 'handle' => 'passcode', 'label' => 'Passcode',
                ], [
                    'type' => SingleLineText::class, 'handle' => 'note', 'label' => 'Note', 'enableContentEncryption' => true,
                ], [
                    'type' => SingleLineText::class, 'handle' => 'comment', 'label' => 'Comment',
                ], [
                    'type' => Group::class, 'handle' => 'details', 'label' => 'Details',
                    'rows' => [['fields' => [[
                        'type' => Password::class, 'handle' => 'nestedPass', 'label' => 'Nested password',
                    ]]]],
                ], [
                    'type' => Rating::class, 'handle' => 'score', 'label' => 'Score', 'allowHalfRatings' => true,
                ]],
            ]],
        ]]);
        $form->setFormLayout($layout);
        $settings = Formie::$plugin->getSettings();
        self::assertInstanceOf(FormieSettings::class, $settings);
        $previousKey = $settings->encryptionKey;
        try {
            $settings->encryptionKey = ContentEncryption::generateKey()->value;
            $this->saveTestForm($form);
        } finally {
            $settings->encryptionKey = $previousKey;
        }

        return $form;
    }

    /** @param array<string, mixed> $queryParams @param array<string, mixed> $bodyParams */
    private function installRequest(array $queryParams = [], array $bodyParams = []): void
    {
        $this->originalRequest ??= Craft::$app->get('request');
        $this->originalResponse ??= Craft::$app->get('response');
        Craft::$app->set('request', new ZeroGroupRequest($queryParams, $bodyParams));
        Craft::$app->set('response', new Response());
    }
}

final class ZeroGroupStatisticsController extends StatisticsController
{
    /** @var array<string, mixed> */
    public array $renderVariables = [];

    public function requireCpRequest(): void
    {
    }

    public function requirePostRequest(): void
    {
    }

    public function requirePermission(string $permissionName): void
    {
    }

    public function renderTemplate(string $template, array $variables = [], ?string $templateMode = null): Response
    {
        $this->renderVariables = $variables;

        return Craft::$app->getResponse();
    }

    protected function requireFormieSubmissionAccess(Form $form): void
    {
    }
}

final class ZeroGroupStatisticsService extends StatisticsService
{
    /** @var list<string> */
    public array $paginatedGroupValues = [];
    /** @var list<string> */
    public array $exportGroupValues = [];
    /** @var list<Submission> */
    public array $submissions = [];
    /** @var list<int|string|array<int>> */
    public array $receivedSiteScopes = [];

    public function getPaginatedGroupSubmissions(
        Form $form,
        string $groupByHandle,
        string $groupValue,
        string $dateRange = 'all',
        int|string|array $siteId = 'all',
        int $limit = 100,
        int $offset = 0,
    ): array {
        $this->paginatedGroupValues[] = $groupValue;
        $this->receivedSiteScopes[] = $siteId;

        return ['submissions' => [], 'totalCount' => 0];
    }

    public function getGroupSubmissions(
        Form $form,
        string $groupByHandle,
        string $groupValue,
        string $dateRange = 'all',
        int|string|array $siteId = 'all',
        ?int $limit = null,
    ): array {
        $this->exportGroupValues[] = $groupValue;
        $this->receivedSiteScopes[] = $siteId;

        return $this->submissions;
    }
}

final class ZeroGroupRequest extends ConsoleRequest
{
    /** @param array<string, mixed> $queryParams @param array<string, mixed> $bodyParams */
    public function __construct(
        private readonly array $queryParams,
        private readonly array $bodyParams,
        array $config = [],
    ) {
        parent::__construct($config);
    }

    public function getQueryParam($name, $defaultValue = null): mixed
    {
        return array_key_exists($name, $this->queryParams) ? $this->queryParams[$name] : $defaultValue;
    }

    public function getBodyParam($name, $defaultValue = null): mixed
    {
        return array_key_exists($name, $this->bodyParams) ? $this->bodyParams[$name] : $defaultValue;
    }
}
