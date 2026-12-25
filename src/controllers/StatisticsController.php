<?php
/**
 * Formie Rating Field plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2025-2026 LindemannRock
 */

namespace lindemannrock\formieratingfield\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use lindemannrock\base\helpers\CpNavHelper;
use lindemannrock\base\helpers\DateRangeHelper;
use lindemannrock\base\helpers\ExportHelper;
use lindemannrock\formieratingfield\fields\Rating;
use lindemannrock\formieratingfield\FormieRatingField;
use lindemannrock\formieratingfield\traits\FormieSubmissionPermissionTrait;
use verbb\formie\elements\Form;
use verbb\formie\elements\Submission;
use verbb\formie\fields\Password;
use verbb\formie\helpers\FieldTraversal;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Statistics Controller
 *
 * Handles analytics and statistics pages for rating field data
 *
 * @author LindemannRock
 * @since 3.3.0
 */
class StatisticsController extends Controller
{
    use FormieSubmissionPermissionTrait;

    /**
     * Resolve raw site input to an editable site ID or the all-sites sentinel.
     *
     * - null / empty / 'all' / non-string → 'all' (cross-site)
     * - numeric string → cast to int and verify it is an editable site; throws ForbiddenHttpException if not
     *
     * @param mixed $rawSiteId Raw request value
     * @return int|string int for a specific site, 'all' for cross-site
     * @throws ForbiddenHttpException If the requested site is not editable
     */
    private function _resolveSiteId(mixed $rawSiteId): int|string
    {
        if (!is_string($rawSiteId) || $rawSiteId === '' || $rawSiteId === 'all') {
            return 'all';
        }

        $siteId = (int)$rawSiteId;
        $editableIds = Craft::$app->getSites()->getEditableSiteIds();

        if (!in_array($siteId, $editableIds, true)) {
            throw new ForbiddenHttpException(Craft::t('formie-rating-field', 'User does not have permission to access that site.'));
        }

        return $siteId;
    }

    /**
     * Resolve the request sentinel to the current user's live editable-site scope.
     *
     * @param int|string $siteId Resolved request site ID or the `all` UI sentinel
     * @return int|array<int> Specific site ID or sorted editable-site IDs
     */
    private function _effectiveSiteScope(int|string $siteId): int|array
    {
        if (is_int($siteId)) {
            return $siteId;
        }

        $editableSiteIds = array_map('intval', Craft::$app->getSites()->getEditableSiteIds());
        $editableSiteIds = array_values(array_unique($editableSiteIds));
        sort($editableSiteIds, SORT_NUMERIC);

        return $editableSiteIds;
    }

    /**
     * Normalize a group-by handle against the form's current groupable fields.
     *
     * @param mixed $rawGroupBy Raw request value
     * @param array $groupableFields Current groupable field metadata
     * @return string|null Valid groupable field handle, or null
     */
    private function _normalizeGroupByHandle(mixed $rawGroupBy, array $groupableFields): ?string
    {
        if (!is_string($rawGroupBy) || $rawGroupBy === '') {
            return null;
        }

        foreach ($groupableFields as $field) {
            if (($field['handle'] ?? null) === $rawGroupBy) {
                return $rawGroupBy;
            }
        }

        return null;
    }

    /**
     * Normalize a rating field handle against the form's current Rating fields.
     *
     * @param mixed $rawFieldHandle Raw request value
     * @param array $ratingFields Current form fields
     * @return string|null Valid Rating field handle, or null
     */
    private function _normalizeRatingFieldHandle(mixed $rawFieldHandle, array $ratingFields): ?string
    {
        if (!is_string($rawFieldHandle) || $rawFieldHandle === '') {
            return null;
        }

        foreach ($ratingFields as $field) {
            if ($field instanceof Rating && $field->handle === $rawFieldHandle) {
                return $rawFieldHandle;
            }
        }

        return null;
    }

    /**
     * Normalize a grouped value to a safe request string.
     *
     * @param mixed $rawGroupValue Raw request value
     * @return string Group value, or an empty string for invalid input
     */
    private function _normalizeGroupValue(mixed $rawGroupValue): string
    {
        return is_string($rawGroupValue) ? $rawGroupValue : '';
    }

    /**
     * Normalize a date-range value against the supported range allowlist.
     *
     * @param mixed $rawDateRange Raw request value
     * @param mixed $fallback Preferred fallback range
     * @return string Canonical supported date range
     */
    private function _normalizeDateRange(mixed $rawDateRange, mixed $fallback = 'all'): string
    {
        $validDateRanges = array_keys(DateRangeHelper::getOptions('assoc', false));
        $normalizedFallback = $fallback === 'alltime' ? 'all' : $fallback;

        if (!is_string($normalizedFallback) || !in_array($normalizedFallback, $validDateRanges, true)) {
            $normalizedFallback = 'all';
        }

        if (!is_string($rawDateRange) || $rawDateRange === '') {
            return $normalizedFallback;
        }

        if ($rawDateRange === 'alltime') {
            return 'all';
        }

        return in_array($rawDateRange, $validDateRanges, true) ? $rawDateRange : $normalizedFallback;
    }

    /**
     * Normalize mixed export-format input to a string for ExportHelper.
     *
     * @param mixed $rawFormat Raw request value
     * @return string Request format, or an empty string for invalid input
     */
    private function _normalizeFormat(mixed $rawFormat): string
    {
        return is_string($rawFormat) ? $rawFormat : '';
    }

    protected function setStatisticsError(string $message): void
    {
        Craft::$app->getSession()->setError($message);
    }

    /**
     * Display statistics index - list of all forms with rating fields
     */
    public function actionIndex(): Response
    {
        $this->requireCpRequest();

        $plugin = FormieRatingField::$plugin;
        if (!$plugin) {
            throw new \yii\web\ServerErrorHttpException(Craft::t('formie-rating-field', 'Plugin not found'));
        }

        $user = Craft::$app->getUser();
        $settings = $plugin->getSettings();

        // If user doesn't have viewStatistics permission, redirect to first accessible section
        if (!$user->checkPermission('formieRatingField:viewStatistics')) {
            $sections = $plugin->getCpSections($settings);
            $route = CpNavHelper::firstAccessibleRoute($user, $settings, $sections);
            if ($route) {
                return $this->redirect($route);
            }
            // No permissions at all - throw forbidden
            $this->requirePermission('formieRatingField:viewStatistics');
        }

        $statisticsService = $plugin->statistics;
        $request = Craft::$app->getRequest();

        // ---- Param parsing + allowlist validation -------------------------
        // Every parameter that controls filtering or sorting goes through an
        // explicit allowlist. Off-list values snap back to the default.

        // 64-char defensive clamp on free-text search. Keeps a runaway payload
        // (URL of any length) from reaching the filter loop.
        $rawSearch = $request->getQueryParam('search', '');
        $search = is_string($rawSearch) ? trim($rawSearch) : '';
        if (mb_strlen($search) > 64) {
            $search = mb_substr($search, 0, 64);
        }

        $validSortFields = ['title', 'handle', 'ratingFieldCount', 'totalSubmissions'];
        $rawSort = $request->getQueryParam('sort', 'totalSubmissions');
        if (!is_string($rawSort) || !in_array($rawSort, $validSortFields, true)) {
            $sort = 'totalSubmissions';
        } else {
            $sort = $rawSort;
        }
        $rawDir = $request->getQueryParam('dir', 'desc');
        $dir = is_string($rawDir) && strtolower($rawDir) === 'asc' ? 'asc' : 'desc';

        $page = max(1, (int) $request->getQueryParam('page', 1));
        $limit = max(1, (int) $settings->itemsPerPage);

        // _resolveSiteId() throws ForbiddenHttpException for non-editable site
        // IDs and otherwise returns int|'all'. That's the per-request site
        // allowlist (driven by the user's editable-sites permission set), so
        // no second guard is needed here.
        $siteId = $this->_resolveSiteId($request->getQueryParam('siteId'));
        $siteScope = $this->_effectiveSiteScope($siteId);

        try {
            // ---- Load + filter --------------------------------------------
            // Get all forms that have rating fields (totalSubmissions count respects site filter).
            $formsWithRatings = $statisticsService->getFormsWithRatingFields($siteScope);
            $formsWithRatings = $this->filterFormsByFormieSubmissionAccess($formsWithRatings);

            if ($search !== '') {
                $needle = mb_strtolower($search);
                $formsWithRatings = array_values(array_filter($formsWithRatings, fn($item): bool =>
                    stripos((string) $item['form']->title, $needle) !== false ||
                    stripos((string) $item['form']->handle, $needle) !== false
                ));
            }

            // ---- Sort -----------------------------------------------------
            $multiplier = $dir === 'desc' ? -1 : 1;
            usort($formsWithRatings, function($a, $b) use ($sort, $multiplier): int {
                $cmp = match ($sort) {
                    'title' => strcasecmp((string) $a['form']->title, (string) $b['form']->title),
                    'handle' => strcasecmp((string) $a['form']->handle, (string) $b['form']->handle),
                    'ratingFieldCount' => $a['ratingFieldCount'] <=> $b['ratingFieldCount'],
                    default => $a['totalSubmissions'] <=> $b['totalSubmissions'],
                };

                // Stable tie-break by form title so equal primary keys don't
                // shuffle between requests — keeps pagination predictable.
                if ($cmp === 0 && $sort !== 'title') {
                    $cmp = strcasecmp((string) $a['form']->title, (string) $b['form']->title);
                }

                return $cmp * $multiplier;
            });

            // Calculate pagination
            $totalItems = count($formsWithRatings);
            $totalPages = ceil($totalItems / $limit);
            $offset = ($page - 1) * $limit;

            // Get paginated results
            $paginatedForms = array_slice($formsWithRatings, $offset, $limit);

            return $this->renderTemplate('formie-rating-field/statistics/index', [
                'forms' => $paginatedForms,
                'search' => $search,
                'sort' => $sort,
                'dir' => $dir,
                'page' => $page,
                'limit' => $limit,
                'offset' => $offset,
                'totalPages' => $totalPages,
                'totalItems' => $totalItems,
                'siteId' => $siteId,
                'editableSites' => Craft::$app->getSites()->getEditableSites(),
            ]);
        } catch (\Exception $exception) {
            Craft::error('Failed to render statistics index: ' . (string) $exception, __METHOD__);
            $this->setStatisticsError(
                Craft::$app->getConfig()->getGeneral()->devMode
                    ? $exception->getMessage()
                    : Craft::t('formie-rating-field', 'An error occurred. Please check the logs for details.'),
            );

            return $this->redirect('dashboard');
        }
    }

    /**
     * Display detailed statistics for a specific form
     */
    public function actionForm(?int $formId = null): Response
    {
        $this->requireCpRequest();
        $this->requirePermission('formieRatingField:viewStatistics');

        if (!$formId) {
            throw new \yii\web\BadRequestHttpException(Craft::t('formie-rating-field', 'Form ID is required'));
        }

        $form = Form::find()->id($formId)->one();

        if (!$form instanceof Form) {
            throw new \yii\web\NotFoundHttpException(Craft::t('formie-rating-field', 'Form not found'));
        }

        $this->requireFormieSubmissionAccess($form);

        $siteId = $this->_resolveSiteId(Craft::$app->getRequest()->getQueryParam('siteId'));
        $siteScope = $this->_effectiveSiteScope($siteId);

        try {
            $statisticsService = FormieRatingField::$plugin->statistics;

            // Get date range from query params, fall back to base helper which respects
            // config/formie-rating-field.php → config/lindemannrock-base.php → 'last30days'.
            $configuredDateRange = DateRangeHelper::getDefaultDateRange('formie-rating-field');
            $dateRange = $this->_normalizeDateRange(Craft::$app->getRequest()->getQueryParam('dateRange'), $configuredDateRange);
            $groupBy = Craft::$app->getRequest()->getQueryParam('groupBy', null);
            $fieldFilter = Craft::$app->getRequest()->getQueryParam('field', null);

            // Get rating fields for this form
            $ratingFields = $statisticsService->getRatingFieldsForForm($form);

            if (empty($ratingFields)) {
                Craft::$app->getSession()->setError(Craft::t('formie-rating-field', 'This form does not contain any rating fields.'));
                return $this->redirect('formie-rating-field/statistics');
            }

            // Get groupable fields for this form
            $groupableFields = $statisticsService->getGroupableFieldsForForm($form);
            $groupBy = $this->_normalizeGroupByHandle($groupBy, $groupableFields);

            // Filter rating fields if specified
            $fieldsToDisplay = $ratingFields;
            if ($fieldFilter) {
                $fieldsToDisplay = array_filter($ratingFields, fn($field) => $field->handle === $fieldFilter);
            }

            // Get statistics for each rating field to display
            $fieldStats = [];
            foreach ($fieldsToDisplay as $field) {
                $fieldStats[$field->handle] = $statisticsService->getFieldStatistics($form, $field, $dateRange, $groupBy, $siteScope);
            }

            return $this->renderTemplate('formie-rating-field/statistics/form', [
                'form' => $form,
                'allRatingFields' => $ratingFields,
                'ratingFields' => $fieldsToDisplay,
                'groupableFields' => $groupableFields,
                'fieldStats' => $fieldStats,
                'dateRange' => $dateRange,
                'groupBy' => $groupBy,
                'fieldFilter' => $fieldFilter,
                'siteId' => $siteId,
                'editableSites' => Craft::$app->getSites()->getEditableSites(),
            ]);
        } catch (\Exception $exception) {
            Craft::error('Failed to render form statistics: ' . (string) $exception, __METHOD__);
            $this->setStatisticsError(
                Craft::$app->getConfig()->getGeneral()->devMode
                    ? $exception->getMessage()
                    : Craft::t('formie-rating-field', 'An error occurred. Please check the logs for details.'),
            );

            return $this->redirect('formie-rating-field/statistics');
        }
    }

    /**
     * Display individual submissions for a specific group
     */
    public function actionGroupDetail(?int $formId = null, ?string $groupValue = null): Response
    {
        $this->requireCpRequest();
        $this->requirePermission('formieRatingField:viewStatistics');

        if (!$formId || $groupValue === null || $groupValue === '') {
            throw new \yii\web\BadRequestHttpException(Craft::t('formie-rating-field', 'Form ID and group value are required'));
        }

        $form = Form::find()->id($formId)->one();

        if (!$form instanceof Form) {
            throw new \yii\web\NotFoundHttpException(Craft::t('formie-rating-field', 'Form not found'));
        }

        $this->requireFormieSubmissionAccess($form);

        $request = Craft::$app->getRequest();
        $dateRange = $this->_normalizeDateRange($request->getQueryParam('dateRange'));
        $groupBy = $request->getQueryParam('groupBy');
        $fieldHandle = $request->getQueryParam('fieldHandle');
        $siteId = $this->_resolveSiteId($request->getQueryParam('siteId'));
        $siteScope = $this->_effectiveSiteScope($siteId);
        $page = max(1, (int)$request->getQueryParam('page', 1));

        if (!is_string($groupBy) || $groupBy === '') {
            Craft::$app->getSession()->setError(Craft::t('formie-rating-field', 'Group by parameter is required'));
            return $this->redirect('formie-rating-field/statistics/form/' . $formId);
        }

        try {
            $statisticsService = FormieRatingField::$plugin->statistics;
            $groupableFields = $statisticsService->getGroupableFieldsForForm($form);
            $groupBy = $this->_normalizeGroupByHandle($groupBy, $groupableFields);

            if ($groupBy === null) {
                Craft::$app->getSession()->setError(Craft::t('formie-rating-field', 'Group by parameter is required'));
                return $this->redirect('formie-rating-field/statistics/form/' . $formId);
            }

            $limit = max(1, (int)FormieRatingField::$plugin->getSettings()->itemsPerPage);
            $offset = ($page - 1) * $limit;
            $pageResult = $statisticsService->getPaginatedGroupSubmissions(
                $form,
                $groupBy,
                $groupValue,
                $dateRange,
                $siteScope,
                $limit,
                $offset,
            );
            $submissions = $pageResult['submissions'];
            $ratingFields = $statisticsService->getRatingFieldsForForm($form);
            $fieldHandle = $this->_normalizeRatingFieldHandle($fieldHandle, $ratingFields);

            // Get the groupBy field label
            $groupByLabel = $groupBy;
            foreach ($form->getFields() as $field) {
                if ($field->handle === $groupBy) {
                    $groupByLabel = $field->label;
                    break;
                }
            }

            return $this->renderTemplate('formie-rating-field/statistics/group-detail', [
                'form' => $form,
                'groupBy' => $groupBy,
                'groupByLabel' => $groupByLabel,
                'groupValue' => $groupValue,
                'submissions' => $submissions,
                'ratingFields' => $ratingFields,
                'fieldHandle' => $fieldHandle,
                'dateRange' => $dateRange,
                'siteId' => $siteId,
                'page' => $page,
                'limit' => $limit,
                'totalSubmissions' => $pageResult['totalCount'],
            ]);
        } catch (\Exception $exception) {
            Craft::error('Failed to render grouped statistics detail: ' . (string) $exception, __METHOD__);
            $this->setStatisticsError(
                Craft::$app->getConfig()->getGeneral()->devMode
                    ? $exception->getMessage()
                    : Craft::t('formie-rating-field', 'An error occurred. Please check the logs for details.'),
            );

            $redirectParams = [
                'dateRange' => $dateRange,
                'siteId' => $siteId,
            ];
            if (is_string($groupBy) && $groupBy !== '') {
                $redirectParams['groupBy'] = $groupBy;
            }
            if (is_string($fieldHandle) && $fieldHandle !== '') {
                $redirectParams['field'] = $fieldHandle;
            }

            return $this->redirect(UrlHelper::cpUrl(
                'formie-rating-field/statistics/form/' . $formId,
                $redirectParams,
            ));
        }
    }

    /**
     * AJAX endpoint to get statistics data for dynamic updates
     */
    public function actionGetData(): Response
    {
        $this->requireCpRequest();
        $this->requireAcceptsJson();
        $this->requirePermission('formieRatingField:viewStatistics');

        $request = Craft::$app->getRequest();
        $formId = (int) $request->getBodyParam('formId');
        $rawFieldHandle = $request->getBodyParam('fieldHandle');
        $fieldHandle = is_string($rawFieldHandle) ? $rawFieldHandle : '';
        $dateRange = $this->_normalizeDateRange($request->getBodyParam('dateRange'));
        $type = $request->getBodyParam('type', 'summary');
        $siteId = $this->_resolveSiteId($request->getBodyParam('siteId'));
        $siteScope = $this->_effectiveSiteScope($siteId);

        if ($formId <= 0) {
            return $this->asJson([
                'success' => false,
                'error' => Craft::t('formie-rating-field', 'Form ID is required'),
            ]);
        }

        $form = Form::find()->id($formId)->one();

        if (!$form instanceof Form) {
            return $this->asJson([
                'success' => false,
                'error' => Craft::t('formie-rating-field', 'Form not found'),
            ]);
        }

        $this->requireFormieSubmissionAccess($form);

        $statisticsService = FormieRatingField::$plugin->statistics;

        try {
            $data = null;

            switch ($type) {
                case 'summary':
                    // Get summary stats for all rating fields
                    $ratingFields = $statisticsService->getRatingFieldsForForm($form);
                    $fieldStats = [];

                    foreach ($ratingFields as $field) {
                        $fieldStats[$field->handle] = $statisticsService->getFieldStatistics($form, $field, $dateRange, null, $siteScope);
                    }

                    $data = [
                        'fieldStats' => $fieldStats,
                        'totalSubmissions' => $statisticsService->getTotalSubmissions($form, $dateRange, $siteScope),
                    ];
                    break;

                case 'trend':
                    // Get trend data for a specific field
                    if ($fieldHandle === '') {
                        return $this->asJson(['success' => false, 'error' => Craft::t('formie-rating-field', 'Field handle is required')]);
                    }

                    $fieldHandle = $this->_normalizeRatingFieldHandle(
                        $fieldHandle,
                        $statisticsService->getRatingFieldsForForm($form),
                    );
                    $field = null;
                    if ($fieldHandle !== null) {
                        $field = $statisticsService->getRatingFieldByHandle($form, $fieldHandle);
                    }

                    if (!$field) {
                        return $this->asJson(['success' => false, 'error' => Craft::t('formie-rating-field', 'Field not found')]);
                    }

                    $data = $statisticsService->getTrendData($form, $field, $dateRange, $siteScope);
                    break;

                case 'distribution':
                    // Get distribution data for a specific field
                    if ($fieldHandle === '') {
                        return $this->asJson(['success' => false, 'error' => Craft::t('formie-rating-field', 'Field handle is required')]);
                    }

                    $fieldHandle = $this->_normalizeRatingFieldHandle(
                        $fieldHandle,
                        $statisticsService->getRatingFieldsForForm($form),
                    );
                    $field = null;
                    if ($fieldHandle !== null) {
                        $field = $statisticsService->getRatingFieldByHandle($form, $fieldHandle);
                    }

                    if (!$field) {
                        return $this->asJson(['success' => false, 'error' => Craft::t('formie-rating-field', 'Field not found')]);
                    }

                    $data = $statisticsService->getDistributionData($form, $field, $dateRange, $siteScope);
                    break;
            }

            return $this->asJson([
                'success' => true,
                'data' => $data,
            ]);
        } catch (\Exception $e) {
            Craft::error('Error getting statistics data: ' . $e->getMessage(), __METHOD__);

            return $this->asJson([
                'success' => false,
                'error' => Craft::$app->getConfig()->getGeneral()->devMode
                    ? $e->getMessage()
                    : Craft::t('formie-rating-field', 'An error occurred. Please check the logs for details.'),
            ]);
        }
    }

    /**
     * Clear statistics cache for a form
     */
    public function actionClearCache(): Response
    {
        $this->requireCpRequest();
        $this->requireAcceptsJson();
        $this->requirePermission('formieRatingField:refreshStatistics');

        $formId = (int) Craft::$app->getRequest()->getBodyParam('formId');
        $form = $formId > 0 ? Form::find()->id($formId)->one() : null;

        if (!$form instanceof Form) {
            return $this->asJson([
                'success' => false,
                'error' => Craft::t('formie-rating-field', 'Form ID is required'),
            ]);
        }

        $this->requireFormieSubmissionAccess($form);

        try {
            $statisticsService = FormieRatingField::$plugin->statistics;
            $statisticsService->clearCacheForForm($formId);

            return $this->asJson([
                'success' => true,
                'message' => Craft::t('formie-rating-field', 'Statistics cache cleared'),
            ]);
        } catch (\Exception $e) {
            Craft::error('Error clearing statistics cache: ' . $e->getMessage(), __METHOD__);

            return $this->asJson([
                'success' => false,
                'error' => Craft::$app->getConfig()->getGeneral()->devMode
                    ? $e->getMessage()
                    : Craft::t('formie-rating-field', 'An error occurred. Please check the logs for details.'),
            ]);
        }
    }

    /**
     * Export group detail submissions to CSV or JSON
     */
    public function actionExportGroup(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('formieRatingField:exportStatistics');

        $request = Craft::$app->getRequest();
        $formId = (int) $request->getBodyParam('formId');
        $groupBy = $request->getBodyParam('groupBy');
        $rawGroupValue = $request->getBodyParam('groupValue', '');
        $groupValue = $this->_normalizeGroupValue($rawGroupValue);
        $dateRange = $this->_normalizeDateRange($request->getBodyParam('dateRange'));
        $format = $this->_normalizeFormat($request->getBodyParam('format', 'csv'));
        $siteId = $this->_resolveSiteId($request->getBodyParam('siteId'));
        $siteScope = $this->_effectiveSiteScope($siteId);

        if ($formId <= 0 || $groupValue === '') {
            throw new BadRequestHttpException(Craft::t('formie-rating-field', 'Missing required parameters'));
        }

        if (!$groupBy) {
            throw new BadRequestHttpException(Craft::t('formie-rating-field', 'Group by parameter is required'));
        }

        // Gate by enabled export formats from config/formie-rating-field.php (or base default)
        if (!ExportHelper::isFormatEnabled($format, 'formie-rating-field')) {
            throw new BadRequestHttpException(Craft::t('formie-rating-field', "Export format '{format}' is not enabled.", ['format' => $format]));
        }

        $form = Form::find()->id($formId)->one();

        if (!$form instanceof Form) {
            throw new \yii\web\NotFoundHttpException(Craft::t('formie-rating-field', 'Form not found'));
        }

        $this->requireFormieSubmissionAccess($form);

        $statisticsService = FormieRatingField::$plugin->statistics;
        $settings = FormieRatingField::$plugin->getSettings();
        $groupBy = $this->_normalizeGroupByHandle($groupBy, $statisticsService->getGroupableFieldsForForm($form));

        if ($groupBy === null) {
            throw new BadRequestHttpException(Craft::t('formie-rating-field', 'Group by parameter is required'));
        }

        try {
            // Apply the maxExportRows cap (default 50k, 0 = unlimited) after
            // the group predicate so unrelated submissions cannot consume it.
            $maxRows = (int)$settings->maxExportRows;
            $limit = $maxRows > 0 ? $maxRows : null;
            $submissions = $statisticsService->getGroupSubmissions($form, $groupBy, $groupValue, $dateRange, $siteScope, $limit);

            if ($limit !== null && count($submissions) >= $limit) {
                Craft::warning(
                    "Group export for form '{$form->handle}' (id {$form->id}, group '{$groupValue}') " .
                    "matched at least {$limit} submissions and was capped by the maxExportRows setting. " .
                    'Increase maxExportRows or set it to 0 for an unlimited export.',
                    __METHOD__
                );
            }

            $dateRangeLabel = $dateRange === 'all' ? 'alltime' : $dateRange;
            $extension = ExportHelper::extensionForFormat($format);
            $siteSlug = is_int($siteId)
                ? Craft::$app->getSites()->getSiteById($siteId)?->handle
                : null;

            $filename = ExportHelper::filename($settings, array_values(array_filter([
                'statistics',
                $form->handle,
                $siteSlug,
                $groupValue,
                $dateRangeLabel,
            ])), $extension);

            if (ExportHelper::normalizeFormat($format) === 'json') {
                return ExportHelper::toJson([
                    'form' => [
                        'id' => $form->id,
                        'title' => $form->title,
                        'handle' => $form->handle,
                    ],
                    'groupBy' => $groupBy,
                    'groupValue' => $groupValue,
                    'dateRange' => $dateRange,
                    'exportedAt' => date('Y-m-d H:i:s'),
                    'totalSubmissions' => count($submissions),
                    'submissions' => $this->groupJsonSubmissions($form, $submissions),
                ], $filename);
            }

            $fields = $form->getFields();
            $headers = [
                Craft::t('formie-rating-field', 'Date'),
                Craft::t('formie-rating-field', 'Submission ID'),
            ];
            foreach ($fields as $field) {
                $headers[] = $field->label;
            }

            $rows = [];
            foreach ($submissions as $submission) {
                $row = [
                    $submission->dateCreated->format('Y-m-d H:i:s'),
                    $submission->id,
                ];

                foreach ($fields as $field) {
                    $value = $submission->getFieldValueForReport($field->handle);
                    $row[] = $value ?? '';
                }

                $rows[] = $row;
            }

            return ExportHelper::dispatchTable(
                rows: $rows,
                headers: $headers,
                format: $format,
                filename: $filename,
                excelOptions: [
                    'literalStrings' => true,
                    'sheetTitle' => Craft::t('formie-rating-field', 'Statistics'),
                ],
            );
        } catch (\Throwable $e) {
            Craft::error('Group statistics export failed: ' . (string)$e, __METHOD__);

            Craft::$app->getSession()->setError(
                Craft::$app->getConfig()->getGeneral()->devMode
                    ? $e->getMessage()
                    : Craft::t('formie-rating-field', 'Export failed. Please check the logs for details.')
            );

            return $this->redirect($request->getReferrer() ?? 'formie-rating-field/statistics');
        }
    }

    /**
     * @param Submission[] $submissions
     */
    private function groupJsonSubmissions(Form $form, array $submissions): array
    {
        $rows = [];
        $fields = $form->getFields();
        $protected = [];
        foreach ($fields as $field) {
            foreach (FieldTraversal::recursively([$field]) as $descendant) {
                if ($descendant instanceof Password) {
                    $protected[$field->handle] = true;
                    break;
                }
            }
        }

        foreach ($submissions as $submission) {
            $locked = $submission->getLockedContent();
            $submissionData = [
                'id' => $submission->id,
                'dateCreated' => $submission->dateCreated->format('Y-m-d H:i:s'),
                'fields' => [],
            ];

            foreach ($fields as $field) {
                // Formie's submission-wide data projection rejects even readable siblings of a locked field.
                // Use the field's data projection for ordinary JSON values and its safe export for protected content.
                $value = isset($locked[$field->uid]) || isset($protected[$field->handle])
                    ? $submission->getFieldValueForExport($field->handle)
                    : $field->getValueAsData($submission->getFieldValue($field->handle), $submission);

                $submissionData['fields'][$field->handle] = [
                    'label' => $field->label,
                    'value' => $value,
                ];
            }

            $rows[] = $submissionData;
        }

        return $rows;
    }

    /**
     * Export statistics to Excel (multi-sheet), CSV (ZIP of CSVs), or JSON (nested payload).
     *
     * Always includes Summary and Raw Responses sections. The By Group section is included
     * only when a groupBy field handle is provided.
     */
    public function actionExport(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('formieRatingField:exportStatistics');

        $request = Craft::$app->getRequest();
        $formId = (int) $request->getBodyParam('formId');

        if ($formId <= 0) {
            throw new BadRequestHttpException(Craft::t('formie-rating-field', 'Form ID is required'));
        }

        $form = Form::find()->id($formId)->one();

        if (!$form instanceof Form) {
            throw new \yii\web\NotFoundHttpException(Craft::t('formie-rating-field', 'Form not found'));
        }

        $this->requireFormieSubmissionAccess($form);

        $dateRange = $this->_normalizeDateRange($request->getBodyParam('dateRange'));
        $groupBy = $request->getBodyParam('groupBy', null);
        $format = $this->_normalizeFormat($request->getBodyParam('format', 'csv'));
        $siteId = $this->_resolveSiteId($request->getBodyParam('siteId'));
        $siteScope = $this->_effectiveSiteScope($siteId);

        // Gate by enabled export formats from config/formie-rating-field.php (or base default)
        if (!ExportHelper::isFormatEnabled($format, 'formie-rating-field')) {
            throw new BadRequestHttpException(Craft::t('formie-rating-field', "Export format '{format}' is not enabled.", ['format' => $format]));
        }

        $statisticsService = FormieRatingField::$plugin->statistics;
        $settings = FormieRatingField::$plugin->getSettings();
        $dateRangeLabel = $dateRange === 'all' ? 'alltime' : $dateRange;

        $siteSlug = is_int($siteId)
            ? Craft::$app->getSites()->getSiteById($siteId)?->handle
            : null;

        try {
            $groupBy = $this->_normalizeGroupByHandle($groupBy, $statisticsService->getGroupableFieldsForForm($form));

            // Build all sections
            $summary = $statisticsService->buildSummaryExportRows($form, $dateRange, $siteScope);
            $raw = $statisticsService->buildRawResponsesExportRows($form, $dateRange, $siteScope);
            $byGroup = $groupBy ? $statisticsService->buildGroupedExportRows($form, $dateRange, $groupBy, $siteScope) : null;

            $extension = ExportHelper::normalizeFormat($format) === 'csv'
                ? 'zip'
                : ExportHelper::extensionForFormat($format);
            $filenameParts = [
                'statistics',
                $form->handle,
                $siteSlug,
                $dateRangeLabel,
            ];
            if (ExportHelper::normalizeFormat($format) === 'csv') {
                $filenameParts[] = 'csv';
            }
            $filename = ExportHelper::filename($settings, array_values(array_filter($filenameParts)), $extension);

            $suffix = $form->handle . ($siteSlug ? '-' . $siteSlug : '') . '-' . $dateRangeLabel;
            $sections = [
                [
                    'key' => 'summary',
                    'title' => Craft::t('formie-rating-field', 'Summary'),
                    'options' => ['literalStrings' => true],
                    'filename' => "summary-{$suffix}.csv",
                    'headers' => $summary['headers'],
                    'rows' => $summary['rows'],
                ],
                [
                    'key' => 'rawResponses',
                    'title' => Craft::t('formie-rating-field', 'Raw Responses'),
                    'options' => ['literalStrings' => true],
                    'filename' => "raw-responses-{$suffix}.csv",
                    'headers' => $raw['headers'],
                    'rows' => $raw['rows'],
                ],
            ];

            $payload = [
                'exported' => date('c'),
                'form' => [
                    'id' => $form->id,
                    'title' => $form->title,
                    'handle' => $form->handle,
                ],
                'dateRange' => $dateRange,
                'summary' => [
                    'columns' => $summary['headers'],
                    'rows' => $summary['rows'],
                ],
                'rawResponses' => [
                    'columns' => $raw['headers'],
                    'rows' => $raw['rows'],
                ],
            ];

            if ($byGroup) {
                $sections[] = [
                    'key' => 'byGroup',
                    'title' => Craft::t('formie-rating-field', 'By Group'),
                    'options' => ['literalStrings' => true],
                    'filename' => "by-group-{$groupBy}-{$suffix}.csv",
                    'headers' => $byGroup['headers'],
                    'rows' => $byGroup['rows'],
                ];
                $payload['byGroup'] = [
                    'groupBy' => $groupBy,
                    'columns' => $byGroup['headers'],
                    'rows' => $byGroup['rows'],
                ];
            }

            return ExportHelper::dispatchSections($sections, $format, $filename, $payload);
        } catch (\Exception $e) {
            Craft::error('Statistics export failed: ' . $e->getMessage(), __METHOD__);

            Craft::$app->getSession()->setError(
                Craft::$app->getConfig()->getGeneral()->devMode
                    ? $e->getMessage()
                    : Craft::t('formie-rating-field', 'Export failed. Please check the logs for details.')
            );

            return $this->redirect($request->getReferrer() ?? 'formie-rating-field/statistics');
        }
    }
}
