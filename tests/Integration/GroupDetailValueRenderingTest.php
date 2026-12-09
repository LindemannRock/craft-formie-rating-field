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
use lindemannrock\formieratingfield\tests\TestCase;
use verbb\formie\base\Field;
use verbb\formie\elements\Form;
use verbb\formie\elements\Submission;
use verbb\formie\fields\Password;
use verbb\formie\fields\Phone;
use verbb\formie\fields\SingleLineText;
use verbb\formie\models\FieldLayout;

/**
 * Covers native Formie presentation of group-detail field values.
 *
 * @since 3.22.0
 */
final class GroupDetailValueRenderingTest extends TestCase
{
    public function testCountryPhoneUsesInternationalPresentation(): void
    {
        $field = new Phone(['countryEnabled' => true]);
        $submission = new Submission();
        $value = $field->normalizeValue([
            'number' => '503369256',
            'country' => 'SA',
        ], $submission);

        $rendered = $this->renderTableValue($field, $value, $submission);

        self::assertSame('+966503369256', $rendered);
        self::assertStringNotContainsString('503369256, SA, 1', $rendered);
    }

    public function testSimplePhoneKeepsPlainNumberPresentation(): void
    {
        $field = new Phone(['countryEnabled' => false]);
        $submission = new Submission();
        $value = $field->normalizeValue('503369256', $submission);

        self::assertSame('503369256', $this->renderTableValue($field, $value, $submission));
    }

    public function testEmptyNativePresentationUsesEmDash(): void
    {
        $field = new Phone(['countryEnabled' => true]);
        $submission = new Submission();
        $value = $field->normalizeValue(null, $submission);

        self::assertSame('—', $this->renderTableValue($field, $value, $submission));
    }

    public function testNativePresentationIsTruncatedAfterConversion(): void
    {
        $field = new SingleLineText();
        $submission = new Submission();

        self::assertSame(
            str_repeat('a', 100) . '...',
            $this->renderTableValue($field, str_repeat('a', 101), $submission),
        );
    }

    public function testPopulatedPasswordIsMaskedInTheDetailCell(): void
    {
        $hash = password_hash('synthetic detail fixture', PASSWORD_DEFAULT);
        $field = new Password();
        $submission = new Submission();
        $rendered = $this->renderTableValue($field, $hash, $submission);

        self::assertMatchesRegularExpression('/^•+$/u', $rendered);
        self::assertStringNotContainsString($hash, $rendered);
    }

    private function renderTableValue(Field $field, mixed $value, Submission $submission): string
    {
        $field->handle = 'answer';
        $layout = new FieldLayout();
        $layout->setPages([['rows' => [['fields' => [$field]]]]]);
        $form = new Form();
        $form->setFormLayout($layout);
        $submission->setForm($form);
        $submission->setFieldValue('answer', $value);

        $template = file_get_contents(dirname(__DIR__, 2) . '/src/templates/statistics/group-detail.twig');
        self::assertIsString($template);
        self::assertSame(1, preg_match('/{% block tableRow %}.*?({% for formField .*?{% endfor %})/s', $template, $match));
        $html = Craft::$app->getView()->renderString($match[1], ['form' => $form, 'item' => $submission, 'groupBy' => 'branch']);

        return trim(strip_tags($html));
    }
}
