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
use craft\web\View;
use lindemannrock\formieratingfield\fields\Rating;
use lindemannrock\formieratingfield\tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use verbb\formie\content\FieldValueProjectionContext;
use verbb\formie\content\SubmissionContentProjector;
use verbb\formie\elements\Submission;

/**
 * Covers submission-value rendering and Form Builder preview output.
 *
 * @since 3.22.0
 */
final class RatingFieldDisplayTest extends TestCase
{
    #[DataProvider('displayValueProvider')]
    public function testHtmlAndSummaryWithAndWithoutSubmission(
        string $type,
        int $max,
        int|string|null $value,
        ?string $expectedText,
    ): void {
        $field = new Rating([
            'ratingType' => $type,
            'minValue' => 0,
            'maxValue' => $max,
        ]);
        $submission = new Submission();
        $view = Craft::$app->getView();
        $originalTemplateMode = $view->getTemplateMode();

        try {
            $view->setTemplateMode(View::TEMPLATE_MODE_CP);
            $html = $field->getValueAsHtml($value);
            if ($expectedText === null) {
                self::assertSame('<span style="color: #9ca3af;">—</span>', $html);
                $summary = '';
            } else {
                self::assertStringContainsString('class="fui-rating-value"', $html);
                self::assertSame($expectedText, preg_replace('/\s+/u', '', strip_tags($html)));
                $summary = $html;
            }

            self::assertSame($html, $field->getValueAsHtml($value, null));
            self::assertSame($html, $field->getValueAsHtml($value, $submission));
            self::assertSame($summary, $field->getValueForSummary($value));
            self::assertSame($summary, $field->getValueForSummary($value, null));
            self::assertSame($summary, $field->getValueForSummary($value, $submission));
            self::assertSame($summary, (new SubmissionContentProjector())->projectValue(
                $submission,
                $field,
                $value,
                FieldValueProjectionContext::summary(),
            ));
        } finally {
            $view->setTemplateMode($originalTemplateMode);
        }
    }

    public static function displayValueProvider(): array
    {
        return [
            'null rating' => [Rating::RATING_TYPE_STAR, 5, null, null],
            'empty rating' => [Rating::RATING_TYPE_NPS, 10, '', null],
            'zero stars' => [Rating::RATING_TYPE_STAR, 5, 0, '☆☆☆☆☆(0/5)'],
            'three stars' => [Rating::RATING_TYPE_STAR, 5, 3, '★★★☆☆(3/5)'],
            'zero emoji' => [Rating::RATING_TYPE_EMOJI, 10, 0, '😭(0/10)'],
            'midpoint emoji' => [Rating::RATING_TYPE_EMOJI, 10, 5, '😍(5/10)'],
            'zero NPS' => [Rating::RATING_TYPE_NPS, 10, 0, '0/10'],
            'maximum NPS' => [Rating::RATING_TYPE_NPS, 10, 10, '10/10'],
        ];
    }

    #[DataProvider('emojiRangeProvider')]
    public function testTwigEmojiRenderingMatchesValueAsString(
        int $minValue,
        int $maxValue,
        int $value,
        string $expectedEmoji,
    ): void {
        $field = new Rating([
            'ratingType' => Rating::RATING_TYPE_EMOJI,
            'minValue' => $minValue,
            'maxValue' => $maxValue,
        ]);

        $view = Craft::$app->getView();
        $originalTemplateMode = $view->getTemplateMode();

        try {
            $view->setTemplateMode(View::TEMPLATE_MODE_CP);
            $html = $field->getValueAsHtml($value);
        } finally {
            $view->setTemplateMode($originalTemplateMode);
        }

        $renderedText = preg_replace('/\s+/u', ' ', trim(strip_tags($html)));

        self::assertSame($field->getValueAsString($value), $renderedText);
        self::assertStringStartsWith($expectedEmoji . ' ', $renderedText);
    }

    public static function emojiRangeProvider(): array
    {
        return [
            'five-point set' => [1, 5, 3, '😐'],
            'eight-point set' => [1, 8, 8, '😎'],
            'eleven-point midpoint' => [0, 10, 5, '😍'],
        ];
    }

    public function testBuilderOffersPreviewsForEveryConfigurableScale(): void
    {
        $nodes = array_column((new Rating())->defineFormBuilderPreviewSchema(), 'message', 'if');
        foreach ([0, 1] as $min) {
            foreach (range(3, 10) as $max) {
                $count = $max - $min + 1;
                $matches = array_filter($nodes, static fn($condition) => str_contains($condition, "field.minValue == $min && field.maxValue == $max)"), ARRAY_FILTER_USE_KEY);
                self::assertCount(2, $matches);
                self::assertContains(str_repeat('★', $count), $matches);
                $emoji = array_values(array_filter($matches, static fn($message) => !str_contains($message, '★')))[0];
                self::assertCount($count, explode('　', $emoji));
            }
        }
        self::assertSame(implode('　', range(0, 10)), $nodes['(field.ratingType == "nps")']);
    }
}
