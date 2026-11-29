<?php
/**
 * Formie Rating Field plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2025-2026 LindemannRock
 */

namespace lindemannrock\formieratingfield\fields;

use Craft;
use craft\base\ElementInterface;
use craft\helpers\Json;
use GraphQL\Type\Definition\Type;
use lindemannrock\formieratingfield\FormieRatingField;
use lindemannrock\formieratingfield\web\assets\field\RatingFieldAsset;
use verbb\formie\base\Field;
use verbb\formie\base\FieldInterface;
use verbb\formie\elements\Form;
use verbb\formie\fields\definitions\FieldValueType;
use verbb\formie\helpers\SchemaHelper;
use yii\db\Schema;

/**
 * Rating field
 *
 * @author LindemannRock
 * @since 1.0.0
 */
class Rating extends Field implements FieldInterface
{
    // Constants
    // =========================================================================

    public const RATING_TYPE_STAR = 'star';
    public const RATING_TYPE_EMOJI = 'emoji';
    public const RATING_TYPE_NPS = 'nps';

    // Properties
    // =========================================================================

    /**
     * @var string|null The rating type (star, emoji, nps)
     */
    public ?string $ratingType = null;

    /**
     * @var string|null The rating size (small, medium, large, xlarge)
     */
    public ?string $ratingSize = null;

    /**
     * @var int|null The minimum rating value
     */
    public ?int $minValue = null;

    /**
     * @var int|null The maximum rating value
     */
    public ?int $maxValue = null;

    /**
     * @var bool|null Whether to allow half ratings (star type only)
     */
    public ?bool $allowHalfRatings = null;

    /**
     * @var string|null Emoji render mode (system, noto-color, noto-simple)
     */
    public ?string $emojiRenderMode = null;

    /**
     * @var bool|null Whether to show the selected value label
     */
    public ?bool $showSelectedLabel = null;

    /**
     * @var bool|null Whether to show endpoint labels
     */
    public ?bool $showEndpointLabels = null;

    /**
     * @var array|mixed Custom labels for each rating value.
     *
     * Deliberately untyped — Formie's table-field input and project-config sync
     * round-trips can deliver this as null, '' or other non-array shapes in edge
     * cases. Always normalize via getNormalizedCustomLabels() before use; that
     * method's is_array() guard is the consumer-side defence and must stay.
     */
    public $customLabels = [];

    /**
     * @var string|null The start label (for endpoint labels)
     */
    public ?string $startLabel = null;

    /**
     * @var string|null The end label (for endpoint labels)
     */
    public ?string $endLabel = null;

    /**
     * @var bool|null Whether to use single emoji selection mode (emoji type only)
     */
    public ?bool $singleEmojiSelection = null;

    /**
     * @var bool|null Enable Google Review prompt for high ratings
     */
    public ?bool $enableGoogleReview = null;

    /**
     * @var int|null Minimum rating threshold to trigger Google Review prompt
     */
    public ?int $googleReviewThreshold = null;

    /**
     * @var string|null Field handle containing the Google Place ID
     */
    public ?string $googlePlaceIdField = null;

    /**
     * @var string|null Custom message for high ratings
     */
    public ?string $googleReviewMessageHigh = null;

    /**
     * @var string|null Custom message for medium ratings
     */
    public ?string $googleReviewMessageMedium = null;

    /**
     * @var string|null Custom message for low ratings
     */
    public ?string $googleReviewMessageLow = null;

    /**
     * @var string|null Google Review button label
     */
    public ?string $googleReviewButtonLabel = null;

    /**
     * @var string|null Retired Google Review button CSS classes
     * @deprecated Retained only to hydrate field settings saved before 3.22.0.
     */
    public ?string $googleReviewButtonClass = null;

    /**
     * @var string|null Google Review URL template
     */
    public ?string $googleReviewUrl = null;

    /**
     * @var string|null Button alignment (start, center, end)
     */
    public ?string $googleReviewButtonAlign = null;

    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();

        // Get plugin settings and apply defaults if properties are not set
        $plugin = FormieRatingField::$plugin;
        if ($plugin !== null) {
            $settings = $plugin->getSettings();
            // Apply defaults from plugin settings only if not already set
            if ($this->ratingType === null) {
                $this->ratingType = $settings->defaultRatingType;
            }
            if ($this->ratingSize === null) {
                $this->ratingSize = $settings->defaultRatingSize;
            }
            if ($this->minValue === null) {
                $this->minValue = $settings->defaultMinRating;
            }
            if ($this->maxValue === null) {
                $this->maxValue = $settings->defaultMaxRating;
            }
            if ($this->allowHalfRatings === null) {
                $this->allowHalfRatings = $settings->defaultAllowHalfRatings;
            }
            if ($this->emojiRenderMode === null) {
                $this->emojiRenderMode = $settings->defaultEmojiRenderMode;
            }
            if ($this->showSelectedLabel === null) {
                $this->showSelectedLabel = $settings->defaultShowSelectedLabel;
            }
            if ($this->showEndpointLabels === null) {
                $this->showEndpointLabels = $settings->defaultShowEndpointLabels;
            }
            if ($this->startLabel === null) {
                $this->startLabel = $settings->defaultStartLabel;
            }
            if ($this->endLabel === null) {
                $this->endLabel = $settings->defaultEndLabel;
            }
            if ($this->singleEmojiSelection === null) {
                $this->singleEmojiSelection = $settings->defaultSingleEmojiSelection;
            }
        }

        // Final fallbacks if plugin is not available
        if ($this->ratingType === null) {
            $this->ratingType = self::RATING_TYPE_STAR;
        }
        if ($this->ratingSize === null) {
            $this->ratingSize = 'medium';
        }
        if ($this->enableGoogleReview === null) {
            $this->enableGoogleReview = false;
        }
        if ($this->googlePlaceIdField === null) {
            $this->googlePlaceIdField = '';
        }
        if ($this->googleReviewMessageHigh === null) {
            $this->googleReviewMessageHigh = '';
        }
        if ($this->googleReviewMessageMedium === null) {
            $this->googleReviewMessageMedium = '';
        }
        if ($this->googleReviewMessageLow === null) {
            $this->googleReviewMessageLow = '';
        }
        if ($this->googleReviewButtonLabel === null) {
            $this->googleReviewButtonLabel = '';
        }
        if ($this->googleReviewUrl === null) {
            $this->googleReviewUrl = '';
        }
        if ($this->googleReviewButtonAlign === null) {
            $this->googleReviewButtonAlign = 'start';
        }

        // Apply min/max defaults first; NPS then unconditionally overrides.
        // Order matters for robustness: any future refactor that makes the NPS
        // branch conditional won't accidentally leave min/max null.
        if ($this->minValue === null) {
            $this->minValue = 1;
        }
        if ($this->maxValue === null) {
            $this->maxValue = 5;
        }

        // NPS always uses the 0-10 scale
        if ($this->ratingType === self::RATING_TYPE_NPS) {
            $this->minValue = 0;
            $this->maxValue = 10;
        }
        if ($this->allowHalfRatings === null) {
            $this->allowHalfRatings = false;
        }
        if ($this->emojiRenderMode === null) {
            $this->emojiRenderMode = 'system';
        }
        if ($this->showSelectedLabel === null) {
            $this->showSelectedLabel = false;
        }
        if ($this->showEndpointLabels === null) {
            $this->showEndpointLabels = false;
        }
        if ($this->startLabel === null) {
            $this->startLabel = '';
        }
        if ($this->endLabel === null) {
            $this->endLabel = '';
        }
        if ($this->singleEmojiSelection === null) {
            $this->singleEmojiSelection = false;
        }
    }

    // Static Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public static function displayName(): string
    {
        return Craft::t('formie', 'Rating');
    }

    /**
     * @inheritdoc
     */
    public static function getSvgIcon(): string
    {
        return '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
    <path d="M12 2L15.09 8.26L22 9.27L17 14.14L18.18 21.02L12 17.77L5.82 21.02L7 14.14L2 9.27L8.91 8.26L12 2Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
</svg>';
    }

    /**
     * @inheritdoc
     */
    public static function getSvgIconPath(): string
    {
        return '@formie-rating-templates/icon.svg';
    }

    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function getContentColumnType(): string
    {
        return Schema::TYPE_DECIMAL . '(3,1)';
    }

    /**
     * @inheritdoc
     */
    protected function defineValueType(): FieldValueType
    {
        // Formie 4.1 uses storageSafe for scalar types without a dedicated numeric kind.
        return FieldValueType::storageSafe();
    }

    /**
     * @inheritdoc
     */
    public function normalizeValue(mixed $value, ?ElementInterface $element = null): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return (float)$value;
        }

        return $value;
    }

    /**
     * @inheritdoc
     */
    public function getElementValidationRules(): array
    {
        $rules = parent::getElementValidationRules();
        $rules[] = [$this->handle, 'number', 'min' => $this->minValue, 'max' => $this->maxValue];
        $rules[] = [$this->handle, 'in', 'range' => array_column($this->getRatingOptions(), 'value')];

        return $rules;
    }

    /**
     * @inheritdoc
     */
    public function getDefaultValue(): mixed
    {
        // Always return null to ensure no value is pre-selected
        return null;
    }

    /**
     * @inheritdoc
     */
    protected function defineSubmissionHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        // Preserve unanswered values instead of selecting the first numeric option.
        $options = [['label' => '', 'value' => '']];

        foreach ($this->getRatingOptions() as $option) {
            $options[] = [
                'label' => $option['label'],
                'value' => (string)$option['value'], // Ensure value is string for comparison
            ];
        }

        // Use Craft's built-in select template
        return Craft::$app->getView()->renderTemplate('_includes/forms/select', [
            'name' => $this->handle,
            'value' => (string)$value, // Ensure value is string for comparison
            'options' => $options,
        ]);
    }

    /**
     * @inheritdoc
     */
    protected function defineValueAsString(mixed $value, ?ElementInterface $element = null): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        // Format the value based on rating type
        switch ($this->ratingType) {
            case self::RATING_TYPE_STAR:
                $stars = '';
                $fullStars = floor($value);
                $hasHalf = ($value - $fullStars) >= 0.5;

                // Add full stars
                for ($i = 0; $i < $fullStars; $i++) {
                    $stars .= '★';
                }

                // Add half star if needed
                if ($hasHalf) {
                    $stars .= '½';
                }

                // Add empty stars to show the scale
                $emptyStars = $this->maxValue - ceil($value);
                for ($i = 0; $i < $emptyStars; $i++) {
                    $stars .= '☆';
                }

                return $stars . ' (' . $value . '/' . $this->maxValue . ')';

            case self::RATING_TYPE_EMOJI:
                // Smart emoji selection based on range size
                $count = $this->maxValue - $this->minValue + 1;
                $emojis = self::emojiPalette($count);
                $index = round(($value - $this->minValue) / ($this->maxValue - $this->minValue) * (count($emojis) - 1));
                $emoji = $emojis[$index] ?? '😐';
                return $emoji . ' (' . $value . '/' . $this->maxValue . ')';

            case self::RATING_TYPE_NPS:
                return $value . '/' . $this->maxValue;

            default:
                return (string)$value;
        }
    }

    /**
     * @inheritdoc
     */
    public function getValueAsHtml($value, ElementInterface $element = null): string
    {
        if ($value === null || $value === '') {
            return '<span style="color: #9ca3af;">—</span>';
        }

        return Craft::$app->getView()->renderTemplate('formie-rating-field/fields/rating/value', [
            'field' => $this,
            'value' => $value,
        ]);
    }

    /**
     * @inheritdoc
     */
    protected function defineValueForSummary($value, ElementInterface $element = null): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        // Return HTML string for rich display in submissions
        return $this->getValueAsHtml($value, $element);
    }

    /**
     * @inheritdoc
     */
    public static function getInputTemplatePath(): string
    {
        return 'formie-rating-field/fields/rating/input';
    }

    /**
     * @inheritdoc
     */
    public function defineFormBuilderPreviewSchema(): array
    {
        $nodes = [];
        // Formie caches the preview schema by field type. Conditions must read the
        // edited field so the builder updates when the author changes the range.
        for ($count = 3; $count <= 11; $count++) {
            $lastIndex = $count - 1;
            $range = "((field.minValue == 1 && field.maxValue == $count) || (field.minValue == 0 && field.maxValue == $lastIndex))";
            $nodes[] = SchemaHelper::previewMessage(str_repeat('★', $count), [
                'if' => '(field.ratingType == "star") && ' . $range,
            ]);
            $nodes[] = SchemaHelper::previewMessage(implode('　', array_slice(self::emojiPalette($count), 0, $count)), [
                'if' => '(field.ratingType == "emoji") && ' . $range,
            ]);
        }

        $nodes[] = SchemaHelper::previewMessage(Craft::t('formie', 'Single selection mode'), [
            'if' => '(field.ratingType == "emoji") && field.singleEmojiSelection',
        ]);
        $nodes[] = SchemaHelper::previewMessage(implode('　', range(0, 10)), [
            'if' => '(field.ratingType == "nps")',
        ]);

        return $nodes;
    }

    private static function emojiPalette(int $count): array
    {
        return match (true) {
            $count <= 5 => ['😢', '😕', '😐', '😊', '😍'],
            $count <= 8 => ['😢', '😕', '😐', '😊', '😍', '🤩', '🥰', '😎'],
            default => ['😭', '😢', '😕', '😐', '😊', '😍', '🤩', '🥰', '😎', '🤗', '🥳'],
        };
    }

    /**
     * @inheritdoc
     */
    public function getFieldDefaults(): array
    {
        // Get defaults from plugin settings
        $defaults = [
            'ratingType' => self::RATING_TYPE_STAR,
            'ratingSize' => 'medium',
            'minValue' => 1,
            'maxValue' => 5,
            'allowHalfRatings' => false,
            'emojiRenderMode' => 'system',
            'showSelectedLabel' => false,
            'showEndpointLabels' => false,
            'customLabels' => [],
            'startLabel' => '',
            'endLabel' => '',
            'singleEmojiSelection' => false,
        ];

        $plugin = FormieRatingField::$plugin;
        if ($plugin !== null) {
            $settings = $plugin->getSettings();
            $defaults = [
                'ratingType' => $settings->defaultRatingType,
                'ratingSize' => $settings->defaultRatingSize,
                'minValue' => $settings->defaultMinRating,
                'maxValue' => $settings->defaultMaxRating,
                'allowHalfRatings' => $settings->defaultAllowHalfRatings,
                'emojiRenderMode' => $settings->defaultEmojiRenderMode,
                'showSelectedLabel' => $settings->defaultShowSelectedLabel,
                'showEndpointLabels' => $settings->defaultShowEndpointLabels,
                'customLabels' => [],
                'startLabel' => $settings->defaultStartLabel,
                'endLabel' => $settings->defaultEndLabel,
                'singleEmojiSelection' => $settings->defaultSingleEmojiSelection,
            ];
        }

        return $defaults;
    }

    /**
     * @inheritdoc
     */
    public function getConfigJson(): string
    {
        return Json::encode([
            'ratingType' => $this->ratingType,
            'ratingSize' => $this->ratingSize,
            'minValue' => $this->minValue,
            'maxValue' => $this->maxValue,
            'allowHalfRatings' => $this->allowHalfRatings,
            'showSelectedLabel' => $this->showSelectedLabel,
            'showEndpointLabels' => $this->showEndpointLabels,
            'singleEmojiSelection' => $this->singleEmojiSelection,
        ]);
    }

    /**
     * @inheritdoc
     */
    public function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['minValue', 'maxValue'], 'required'];
        $rules[] = [['minValue', 'maxValue'], 'integer'];
        $rules[] = [['minValue'], 'compare', 'compareAttribute' => 'maxValue', 'operator' => '<'];
        $rules[] = [['ratingType'], 'in', 'range' => [self::RATING_TYPE_STAR, self::RATING_TYPE_EMOJI, self::RATING_TYPE_NPS]];
        $rules[] = [['ratingSize'], 'in', 'range' => ['small', 'medium', 'large', 'xlarge']];

        return $rules;
    }


    /**
     * Get the rating options based on min/max values and custom labels
     */
    public function getRatingOptions(): array
    {
        $options = [];

        // Normalize custom labels to associative array format
        $normalizedLabels = $this->getNormalizedCustomLabels();

        // Only allow half ratings for star type, not for emoji or NPS
        $step = ($this->allowHalfRatings && $this->ratingType === self::RATING_TYPE_STAR) ? 0.5 : 1;

        for ($i = $this->minValue; $i <= $this->maxValue; $i += $step) {
            // For NPS, always use the numeric value as the label
            if ($this->ratingType === self::RATING_TYPE_NPS) {
                $label = (string)$i;
            } else {
                $label = $normalizedLabels[$i] ?? (string)$i;
            }

            $options[] = [
                'value' => $i,
                'label' => $label,
            ];
        }

        return $options;
    }

    /**
     * Normalize custom labels to associative array format
     * Handles both table format from Formie and associative format
     */
    private function getNormalizedCustomLabels(): array
    {
        if (!is_array($this->customLabels) || empty($this->customLabels)) {
            return [];
        }

        // Check if it's table format (array of rows with 'value' and 'label' keys)
        if (isset($this->customLabels[0]) && is_array($this->customLabels[0])) {
            $normalized = [];
            foreach ($this->customLabels as $row) {
                $value = $row['value'] ?? null;
                $label = $row['label'] ?? null;

                if ($value !== null && $value !== '' && $label !== null && $label !== '') {
                    $normalized[(int)$value] = $label;
                }
            }
            return $normalized;
        }

        // Already in associative format
        return $this->customLabels;
    }

    /**
     * @inheritdoc
     */
    public function getContentGqlType(): Type|array
    {
        return Type::float();
    }

    /**
     * @inheritdoc
     */
    public static function getReferenceBlockTemplatePath(): string
    {
        return 'formie-rating-field/fields/rating/email';
    }

    /**
     * @inheritdoc
     */
    public function defineFormBuilderGeneralSchema(): array
    {
        return [
            SchemaHelper::labelField(),
            SchemaHelper::selectField([
                'label' => Craft::t('formie-rating-field', 'Rating Type'),
                'instructions' => Craft::t('formie-rating-field', 'Choose the type of rating display. For NPS, set range to 0-10.'),
                'name' => 'ratingType',
                'options' => [
                    ['label' => Craft::t('formie-rating-field', 'Star Rating'), 'value' => self::RATING_TYPE_STAR],
                    ['label' => Craft::t('formie-rating-field', 'Emoji Rating'), 'value' => self::RATING_TYPE_EMOJI],
                    ['label' => Craft::t('formie-rating-field', 'NPS (Number) Rating'), 'value' => self::RATING_TYPE_NPS],
                ],
            ]),
            SchemaHelper::selectField([
                'label' => Craft::t('formie-rating-field', 'Emoji Render Mode'),
                'instructions' => Craft::t('formie-rating-field', 'Choose how emoji ratings are rendered. "System Emojis" uses the visitor\'s native platform emoji and stays fully local. The two "Noto" modes load fonts from Google Fonts CDN on every form render, which contacts Google\'s servers — may require user consent under GDPR in EU jurisdictions.'),
                'name' => 'emojiRenderMode',
                'options' => [
                    ['label' => Craft::t('formie-rating-field', 'System Emojis (Native platform emojis)'), 'value' => 'system'],
                    ['label' => Craft::t('formie-rating-field', 'Noto Color Emoji (Detailed, colorful style)'), 'value' => 'noto-color'],
                    ['label' => Craft::t('formie-rating-field', 'Noto Emoji (Simple, clean style)'), 'value' => 'noto-simple'],
                ],
                'if' => 'ratingType == "emoji"',
            ]),
            SchemaHelper::variableTextField([
                'label' => Craft::t('formie', 'Placeholder'),
                'instructions' => Craft::t('formie', 'The text to show as a placeholder.'),
                'name' => 'placeholder',
                'variables' => 'plainTextVariables',
            ]),
        ];
    }

    /**
     * @inheritdoc
     */
    public function defineFormBuilderSettingsSchema(): array
    {
        return [
            SchemaHelper::selectField([
                'label' => Craft::t('formie-rating-field', 'Size'),
                'instructions' => Craft::t('formie-rating-field', 'Choose the size of the rating elements.'),
                'name' => 'ratingSize',
                'options' => [
                    ['label' => Craft::t('formie-rating-field', 'Small'), 'value' => 'small'],
                    ['label' => Craft::t('formie-rating-field', 'Medium'), 'value' => 'medium'],
                    ['label' => Craft::t('formie-rating-field', 'Large'), 'value' => 'large'],
                    ['label' => Craft::t('formie-rating-field', 'Extra Large'), 'value' => 'xlarge'],
                ],
            ]),
            SchemaHelper::selectField([
                'label' => Craft::t('formie-rating-field', 'Minimum Value'),
                'instructions' => Craft::t('formie-rating-field', 'Set the minimum rating value. NPS is always 0-10.'),
                'name' => 'minValue',
                'options' => [
                    ['label' => '0', 'value' => 0],
                    ['label' => '1', 'value' => 1],
                ],
                'if' => 'ratingType != "nps"',
            ]),
            SchemaHelper::selectField([
                'label' => Craft::t('formie-rating-field', 'Maximum Value'),
                'instructions' => Craft::t('formie-rating-field', 'Set the maximum rating value. NPS is always 0-10.'),
                'name' => 'maxValue',
                'options' => [
                    ['label' => '3', 'value' => 3],
                    ['label' => '4', 'value' => 4],
                    ['label' => '5', 'value' => 5],
                    ['label' => '6', 'value' => 6],
                    ['label' => '7', 'value' => 7],
                    ['label' => '8', 'value' => 8],
                    ['label' => '9', 'value' => 9],
                    ['label' => '10', 'value' => 10],
                ],
                'if' => 'ratingType != "nps"',
            ]),
            SchemaHelper::lightswitchField([
                'label' => Craft::t('formie-rating-field', 'Allow Half Ratings'),
                'instructions' => Craft::t('formie-rating-field', 'Allow users to select half-star ratings (star type only).'),
                'name' => 'allowHalfRatings',
                'if' => 'ratingType == "star"',
            ]),
            SchemaHelper::lightswitchField([
                'label' => Craft::t('formie-rating-field', 'Show Selected Label'),
                'instructions' => Craft::t('formie-rating-field', 'Display the selected rating value as a text label.'),
                'name' => 'showSelectedLabel',
            ]),
            SchemaHelper::lightswitchField([
                'label' => Craft::t('formie-rating-field', 'Show Endpoint Labels'),
                'instructions' => Craft::t('formie-rating-field', 'Display labels at the start and end of the rating scale.'),
                'name' => 'showEndpointLabels',
            ]),
            SchemaHelper::variableTextField([
                'label' => Craft::t('formie-rating-field', 'Start Label'),
                'instructions' => Craft::t('formie-rating-field', 'Label for the lowest rating value.'),
                'name' => 'startLabel',
                'if' => 'showEndpointLabels',
            ]),
            SchemaHelper::variableTextField([
                'label' => Craft::t('formie-rating-field', 'End Label'),
                'instructions' => Craft::t('formie-rating-field', 'Label for the highest rating value.'),
                'name' => 'endLabel',
                'if' => 'showEndpointLabels',
            ]),
            SchemaHelper::lightswitchField([
                'label' => Craft::t('formie-rating-field', 'Single Emoji Selection'),
                'instructions' => Craft::t('formie-rating-field', 'Highlight only the selected emoji instead of cumulative selection.'),
                'name' => 'singleEmojiSelection',
                'if' => 'ratingType == "emoji"',
            ]),
            SchemaHelper::tableField([
                'label' => Craft::t('formie-rating-field', 'Custom Labels'),
                'instructions' => Craft::t('formie-rating-field', 'Define custom labels for each rating value (e.g., Value: 1, Label: Terrible).'),
                'name' => 'customLabels',
                'validation' => 'optional',
                'generateValue' => false,
                'if' => 'ratingType == "emoji"',
                'newRowDefaults' => [
                    'value' => '',
                    'label' => '',
                ],
                'columns' => [
                    [
                        'type' => 'value',
                        'label' => Craft::t('formie', 'Value'),
                        'class' => 'code singleline-cell textual',
                    ],
                    [
                        'type' => 'label',
                        'label' => Craft::t('formie', 'Label'),
                        'class' => 'singleline-cell textual',
                    ],
                ],
            ]),
            SchemaHelper::lightswitchField([
                'label' => Craft::t('formie-rating-field', 'Enable Google Review Prompt'),
                'instructions' => Craft::t('formie-rating-field', 'Show a Google Review link when users give high ratings. This will override the form\'s success message. Only one rating field per form should have this enabled.'),
                'name' => 'enableGoogleReview',
            ]),
            SchemaHelper::numberField([
                'label' => Craft::t('formie-rating-field', 'Rating Threshold'),
                'instructions' => Craft::t('formie-rating-field', 'Leave blank to calculate the threshold automatically from the rating scale (90% of the maximum, rounded).'),
                'name' => 'googleReviewThreshold',
                'if' => 'enableGoogleReview',
            ]),
            SchemaHelper::textField([
                'label' => Craft::t('formie-rating-field', 'Google Place ID Field Handle'),
                'instructions' => Craft::t('formie-rating-field', 'Handle of the field containing the Google Place ID.'),
                'name' => 'googlePlaceIdField',
                'placeholder' => 'googlePlaceId',
                'required' => true,
                'if' => 'enableGoogleReview',
            ]),
            SchemaHelper::textareaField([
                'label' => Craft::t('formie-rating-field', 'High Rating Message'),
                'instructions' => Craft::t('formie-rating-field', 'Message shown when rating is above threshold.'),
                'name' => 'googleReviewMessageHigh',
                'placeholder' => 'Thank you for the excellent rating! Would you like to share your experience on Google?',
                'if' => 'enableGoogleReview',
            ]),
            SchemaHelper::textareaField([
                'label' => Craft::t('formie-rating-field', 'Medium Rating Message'),
                'instructions' => Craft::t('formie-rating-field', 'Message shown for medium ratings.'),
                'name' => 'googleReviewMessageMedium',
                'placeholder' => 'Thank you for your feedback!',
                'if' => 'enableGoogleReview',
            ]),
            SchemaHelper::textareaField([
                'label' => Craft::t('formie-rating-field', 'Low Rating Message'),
                'instructions' => Craft::t('formie-rating-field', 'Message shown for low ratings.'),
                'name' => 'googleReviewMessageLow',
                'placeholder' => 'Thank you for your feedback. We will use it to improve our service.',
                'if' => 'enableGoogleReview',
            ]),
            SchemaHelper::textField([
                'label' => Craft::t('formie-rating-field', 'Google Review URL Template'),
                'instructions' => Craft::t('formie-rating-field', 'URL template for Google Reviews. Use {googlePlaceId} as placeholder - it will be replaced with the actual value from that field.'),
                'name' => 'googleReviewUrl',
                'value' => 'https://search.google.com/local/writereview?placeid={googlePlaceId}',
                'placeholder' => 'https://search.google.com/local/writereview?placeid={googlePlaceId}',
                'if' => 'enableGoogleReview',
            ]),
            SchemaHelper::textField([
                'label' => Craft::t('formie-rating-field', 'Review Button Label'),
                'instructions' => Craft::t('formie-rating-field', 'Text displayed on the Google Review button.'),
                'name' => 'googleReviewButtonLabel',
                'placeholder' => 'Review on Google',
                'if' => 'enableGoogleReview',
            ]),
            SchemaHelper::selectField([
                'label' => Craft::t('formie-rating-field', 'Button Alignment'),
                'instructions' => Craft::t('formie-rating-field', 'How to align the review button.'),
                'name' => 'googleReviewButtonAlign',
                'options' => [
                    ['label' => Craft::t('formie-rating-field', 'Start'), 'value' => 'start'],
                    ['label' => Craft::t('formie-rating-field', 'Center'), 'value' => 'center'],
                    ['label' => Craft::t('formie-rating-field', 'End'), 'value' => 'end'],
                ],
                'value' => 'start',
                'if' => 'enableGoogleReview',
            ]),
            SchemaHelper::includeInEmailFieldSummariesField(),
        ];
    }

    /**
     * @inheritdoc
     */
    public function defineFormBuilderValidationSchema(): array
    {
        return [SchemaHelper::requiredField(), SchemaHelper::requiredValidationMessage()];
    }

    /**
     * @inheritdoc
     */
    public function defineFormBuilderAppearanceSchema(): array
    {
        return [
            SchemaHelper::visibility(),
            SchemaHelper::labelPosition($this),
            SchemaHelper::instructions(),
            SchemaHelper::instructionsPosition($this),
        ];
    }

    /**
     * @inheritdoc
     */
    public function defineFormBuilderAdvancedSchema(): array
    {
        return [
            SchemaHelper::handleField(),
            SchemaHelper::cssClasses(),
            SchemaHelper::containerAttributesField(),
            SchemaHelper::inputAttributesField(),
        ];
    }

    /**
     * @inheritdoc
     */
    public function defineFormBuilderConditionsSchema(): array
    {
        return [
            SchemaHelper::enableConditionsField(),
            SchemaHelper::conditionsField(),
        ];
    }

    /**
     * @inheritdoc
     */
    public function settingsAttributes(): array
    {
        // Public properties are included automatically. Keep accepting the
        // retired property during hydration, but stop serializing it again.
        $attributes = array_values(array_diff(
            parent::settingsAttributes(),
            ['googleReviewButtonClass'],
        ));
        $attributes[] = 'ratingType';
        $attributes[] = 'ratingSize';
        $attributes[] = 'minValue';
        $attributes[] = 'maxValue';
        $attributes[] = 'allowHalfRatings';
        $attributes[] = 'showSelectedLabel';
        $attributes[] = 'showEndpointLabels';
        $attributes[] = 'customLabels';
        $attributes[] = 'startLabel';
        $attributes[] = 'endLabel';
        $attributes[] = 'singleEmojiSelection';
        $attributes[] = 'enableGoogleReview';
        $attributes[] = 'googleReviewThreshold';
        $attributes[] = 'googlePlaceIdField';
        $attributes[] = 'googleReviewMessageHigh';
        $attributes[] = 'googleReviewMessageMedium';
        $attributes[] = 'googleReviewMessageLow';
        $attributes[] = 'googleReviewButtonLabel';
        $attributes[] = 'googleReviewUrl';
        $attributes[] = 'googleReviewButtonAlign';

        return $attributes;
    }

    /**
     * @inheritdoc
     */
    public function getInputTemplateVariables(Form $form, mixed $value): array
    {
        Craft::$app->getView()->registerAssetBundle(RatingFieldAsset::class);

        // Register front-end JS translation strings under our category. Consumed by
        // rating.js via Craft.t('formie-rating-field', '...'). Add new strings to
        // both this list and the JS to keep them in sync.
        Craft::$app->getView()->registerTranslations('formie-rating-field', [
            'Rating',
            '{value} stars',
        ]);

        return parent::getInputTemplateVariables($form, $value);
    }

    /**
     * Generate Google Review integration JavaScript
     */
    public function getGoogleReviewJs(): string
    {
        if (!$this->enableGoogleReview || !$this->googlePlaceIdField) {
            return '';
        }

        $threshold = $this->getEffectiveGoogleReviewThreshold();

        // Defaults are translatable via Formie's category — translation-manager scans
        // these literals and registers them as translation keys. User-entered values
        // are taken as-is (admin wrote what they want shown; live DB content isn't
        // scanned, so a runtime Craft::t() lookup on user input would be a no-op).
        $messageHigh = $this->googleReviewMessageHigh
            ?: Craft::t('formie-rating-field', 'Thank you for the excellent rating! We would love if you could share your experience with others.');
        $messageMedium = $this->googleReviewMessageMedium
            ?: Craft::t('formie-rating-field', 'Thank you for your feedback!');
        $messageLow = $this->googleReviewMessageLow
            ?: Craft::t('formie-rating-field', 'Thank you for your feedback. We will use it to improve our service.');
        $buttonLabel = $this->googleReviewButtonLabel
            ?: Craft::t('formie-rating-field', 'Review on Google');
        $reviewUrlTemplate = $this->googleReviewUrl ?: 'https://search.google.com/local/writereview?placeid={googlePlaceId}';
        $buttonAlign = $this->googleReviewButtonAlign ?: 'start';

        // Validate URL template — only allow http(s) schemes (reject javascript:, data:, etc.)
        if (!preg_match('#^https?://#i', $reviewUrlTemplate)) {
            $reviewUrlTemplate = 'https://search.google.com/local/writereview?placeid={googlePlaceId}';
        }

        // Map alignment to a CSS-class allow-list (defence in depth even though Json::encode would also escape)
        $alignClass = match ($buttonAlign) {
            'center' => 'justify-center',
            'end' => 'justify-end',
            default => 'justify-start',
        };

        // JSON-encode every PHP→JS string. Output is a fully-quoted JS literal with all
        // escapes handled (backslashes, U+2028/U+2029, </script>, backticks). Replaces
        // the prior addslashes() approach which was unsafe inside template literals.
        $jsFieldUid = Json::encode($this->uid);
        $jsPlaceIdField = Json::encode($this->googlePlaceIdField);
        $jsMessageHigh = Json::encode($messageHigh);
        $jsMessageMedium = Json::encode($messageMedium);
        $jsMessageLow = Json::encode($messageLow);
        $jsButtonLabel = Json::encode($buttonLabel);
        $jsReviewUrlTemplate = Json::encode($reviewUrlTemplate);
        $jsAlignClass = Json::encode($alignClass);

        return <<<JS
(function() {
    const selections = new WeakMap();
    document.addEventListener('formie:submit:before', function(event) {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        const select = Array.from(form.querySelectorAll('select[data-formie-rating-google-review]'))
            .find((input) => input.dataset.formieRatingGoogleReview === {$jsFieldUid});
        if (select) {
            const place = form.elements.namedItem('fields[' + {$jsPlaceIdField} + ']');
            selections.set(form, { rating: parseFloat(select.value), placeId: place ? place.value : '' });
        }
    });
    document.addEventListener('formie:submit:result', function(event) {
        const \$form = event.target;
        const selection = selections.get(\$form);
        if (!selection || !event.detail?.ok) {
            return;
        }
        selections.delete(\$form);
        const { rating: capturedRating, placeId: capturedPlaceId } = selection;
        requestAnimationFrame(function() {
                const successMessage = \$form.querySelector('[data-formie-message-success]');

                if (!successMessage) {
                    return;
                }

                // Rebuild via DOM construction — never innerHTML
                while (successMessage.firstChild) {
                    successMessage.removeChild(successMessage.firstChild);
                }

                const p = document.createElement('p');

                if (capturedRating >= {$threshold} && capturedPlaceId) {
                    p.textContent = {$jsMessageHigh};
                    successMessage.appendChild(p);

                    // Percent-encode the submitter-supplied Place ID before substitution
                    const safePlaceId = encodeURIComponent(capturedPlaceId);
                    const candidateUrl = ({$jsReviewUrlTemplate})
                        .replace('{googlePlaceId}', safePlaceId)
                        .replace('{placeId}', safePlaceId);

                    // Defence-in-depth: validate the resulting URL is still http(s)
                    let safeUrl = '';
                    try {
                        const parsed = new URL(candidateUrl);
                        if (parsed.protocol === 'https:' || parsed.protocol === 'http:') {
                            safeUrl = parsed.toString();
                        }
                    } catch (e) {
                        // Invalid URL — skip the button entirely
                    }

                    if (safeUrl) {
                        const submitBtn = \$form.querySelector('button[type=submit]');
                        const btnClasses = submitBtn ? submitBtn.className : 'fui-btn';

                        const wrap = document.createElement('div');
                        wrap.className = 'flex ' + {$jsAlignClass};
                        wrap.style.marginTop = '16px';

                        const link = document.createElement('a');
                        link.href = safeUrl;
                        link.target = '_blank';
                        link.rel = 'noopener noreferrer';
                        link.className = btnClasses;
                        link.textContent = {$jsButtonLabel};

                        wrap.appendChild(link);
                        successMessage.appendChild(wrap);
                    }
                } else if (capturedRating >= ({$threshold} - 2)) {
                    p.textContent = {$jsMessageMedium};
                    successMessage.appendChild(p);
                } else if (capturedRating >= 0) {
                    p.textContent = {$jsMessageLow};
                    successMessage.appendChild(p);
                }
        });
    });
})();
JS;
    }

    /**
     * Resolve the configured or automatic Google Review threshold.
     */
    private function getEffectiveGoogleReviewThreshold(): int
    {
        $minValue = $this->ratingType === self::RATING_TYPE_NPS ? 0 : ($this->minValue ?? 1);
        $maxValue = $this->ratingType === self::RATING_TYPE_NPS ? 10 : ($this->maxValue ?? 5);
        $automaticThreshold = (int) round($maxValue * 0.9);
        $automaticThreshold = max($minValue, min($maxValue, $automaticThreshold));

        if (
            $this->googleReviewThreshold !== null &&
            $this->googleReviewThreshold >= $minValue &&
            $this->googleReviewThreshold <= $maxValue
        ) {
            return $this->googleReviewThreshold;
        }

        return $automaticThreshold;
    }
}
