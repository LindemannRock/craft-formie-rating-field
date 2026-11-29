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

/**
 * Covers submission-value rendering and Form Builder preview output.
 *
 * @since 3.22.0
 */
final class RatingFieldDisplayTest extends TestCase
{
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
