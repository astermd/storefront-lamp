<?php

declare(strict_types=1);

namespace AsterMD\Storefront\Tests\Forms;

use AsterMD\Storefront\Forms\Definition;
use AsterMD\Storefront\Forms\FieldTypes;
use AsterMD\Storefront\Forms\FieldViewModel;
use AsterMD\Storefront\Forms\RuleEvaluator;
use PHPUnit\Framework\TestCase;

final class FieldViewModelTest extends TestCase
{
    /** @param array<string, mixed> $raw */
    private static function viewModel(array $raw, mixed $answer = null, ?string $error = null): array
    {
        $definition = Definition::fromArray(['pages' => [['pageId' => 'p1', 'order' => 0, 'fields' => [$raw]]]]);
        $field = $definition->field($raw['name']);

        return FieldViewModel::for($field, (new RuleEvaluator())->state($field, [], $definition), $answer, $error);
    }

    public function testMapsEachTypeToItsPartial(): void
    {
        self::assertSame('field-text.twig', self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'text', 'label' => 'A'])['template']);
        self::assertSame('field-text.twig', self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'email', 'label' => 'A'])['template']);
        self::assertSame('field-text.twig', self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'phone', 'label' => 'A'])['template']);
        self::assertSame('field-date.twig', self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'picker-date', 'label' => 'A'])['template']);
        self::assertSame('field-choice-multi.twig', self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'choice-multi', 'label' => 'A'])['template']);
        self::assertSame('field-boolean.twig', self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'terms', 'label' => 'A'])['template']);
        self::assertSame('field-alert.twig', self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'alert', 'label' => 'A'])['template']);
    }

    /**
     * The EMR authors every choice question as `choice-multi` and puts the
     * real distinction in `properties`: `choiceInputType` says radio or
     * checkbox and `multiSelect` says whether more than one answer is
     * allowed. Dispatching on the type alone drew every radio question --
     * "sex assigned at birth", "are you 18 or older", every yes/no
     * contraindication -- as a checkbox group that let a visitor tick both.
     */
    public function testASingleSelectChoiceFieldIsDrawnAsRadiosRatherThanCheckboxes(): void
    {
        $model = self::viewModel([
            'fieldId' => 'sex_at_birth', 'name' => 'sex_at_birth', 'type' => 'choice-multi', 'label' => 'Sex',
            'properties' => [
                'options' => [['value' => 'male', 'label' => 'Male'], ['value' => 'female', 'label' => 'Female']],
                'choiceInputType' => 'radio',
                'multiSelect' => false,
            ],
        ]);

        self::assertSame('field-choice-single.twig', $model['template']);
    }

    /** The other side of the same switch: a genuine multi-select is untouched. */
    public function testAMultiSelectChoiceFieldIsStillDrawnAsCheckboxes(): void
    {
        $model = self::viewModel([
            'fieldId' => 'conditions', 'name' => 'conditions', 'type' => 'choice-multi', 'label' => 'Conditions',
            'properties' => [
                'options' => [['value' => 'a', 'label' => 'A']],
                'choiceInputType' => 'checkbox',
                'multiSelect' => true,
            ],
        ]);

        self::assertSame('field-choice-multi.twig', $model['template']);
    }

    /**
     * A single-select answer is a scalar, not a one-element list. The
     * template switch is only half the fix: the stored answer has to change
     * shape with it, or the option a visitor picked comes back unselected.
     */
    public function testASingleSelectChoiceMarksItsOptionFromAScalarAnswer(): void
    {
        $model = self::viewModel([
            'fieldId' => 'sex_at_birth', 'name' => 'sex_at_birth', 'type' => 'choice-multi', 'label' => 'Sex',
            'properties' => [
                'options' => [['value' => 'male', 'label' => 'Male'], ['value' => 'female', 'label' => 'Female']],
                'choiceInputType' => 'radio',
                'multiSelect' => false,
            ],
        ], 'female');

        self::assertFalse($model['options'][0]['selected']);
        self::assertTrue($model['options'][1]['selected'], 'the picked option came back unselected');
    }

    /**
     * `multiSelect` is absent on plenty of authored fields, so the default
     * decides what those render as. It stays multi: `choice-multi` meant a
     * checkbox group before this switch existed, and a field that says
     * nothing must keep meaning what it already meant.
     */
    public function testAChoiceFieldThatDeclaresNeitherPropertyStaysMulti(): void
    {
        $model = self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'choice-multi', 'label' => 'A']);

        self::assertSame('field-choice-multi.twig', $model['template']);
    }

    /**
     * A composite owns the row it is given, so its parts are laid out against
     * *its* grid and not the page's. Height and weight both declare `cols: 1`
     * — full width, correct for a field sitting on the page — and honouring
     * that inside the composite stacks two short numeric boxes down the page
     * where they belong side by side.
     */
    public function testACompositesPartsAreLaidOutAgainstTheCompositeRatherThanThePage(): void
    {
        $model = self::viewModel([
            'fieldId' => 'bmi_measurement', 'name' => 'bmi_measurement', 'type' => 'bmi', 'label' => 'Height & Weight',
            'subfields' => [
                ['subfieldId' => 'bmi_height', 'name' => 'bmi_height', 'type' => 'number', 'label' => 'Height', 'properties' => ['cols' => 1]],
                ['subfieldId' => 'bmi_weight', 'name' => 'bmi_weight', 'type' => 'number', 'label' => 'Weight', 'properties' => ['cols' => 1]],
            ],
        ]);

        self::assertSame([2, 2], array_column($model['subfields'], 'cols'), 'both parts share the composite row');
    }

    /**
     * `runtimeClassName` and `runtimeId` are the form builder's hooks for an
     * author's own CSS — the same author who writes `settings.injectCss`.
     * They were read by nothing, so a class set in the builder reached the
     * page as neither markup nor an error.
     */
    public function testAFieldCarriesTheAuthorsOwnClassAndId(): void
    {
        $model = self::viewModel([
            'fieldId' => 'first_name', 'name' => 'first_name', 'type' => 'text', 'label' => 'First Name',
            'properties' => ['runtimeClassName' => 'my-class', 'runtimeId' => 'my-id'],
        ]);

        self::assertSame('my-class', $model['runtime_class']);
        self::assertSame('my-id', $model['runtime_id']);
    }

    /** A field that declares neither carries neither, rather than an empty attribute. */
    public function testAFieldWithNoAuthoredClassOrIdCarriesNeither(): void
    {
        $model = self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'text', 'label' => 'A']);

        self::assertNull($model['runtime_class']);
        self::assertNull($model['runtime_id']);
    }

    /**
     * Whitespace is not a value. The builder writes an empty string for a
     * field whose class was typed and then cleared, and rendering that gives
     * every such field `class="… "` or, worse, `id=""` — which is invalid and
     * which `document.getElementById('')` will never match.
     */
    public function testABlankAuthoredClassOrIdIsTreatedAsAbsent(): void
    {
        $model = self::viewModel([
            'fieldId' => 'a', 'name' => 'a', 'type' => 'text', 'label' => 'A',
            'properties' => ['runtimeClassName' => '   ', 'runtimeId' => ''],
        ]);

        self::assertNull($model['runtime_class']);
        self::assertNull($model['runtime_id']);
    }

    public function testAnUnsupportedTypeGetsTheUnsupportedPartialRatherThanBeingOmitted(): void
    {
        $model = self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'captcha', 'label' => 'Prove it']);

        self::assertSame('field-unsupported.twig', $model['template'], '[10.13]: fail loudly, never drop the question');
        self::assertSame('captcha', $model['type']);
    }

    public function testCarriesTheInputTypeForTextLikeFieldsSoTheKeyboardMatches(): void
    {
        self::assertSame('email', self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'email', 'label' => 'A'])['input_type']);
        self::assertSame('tel', self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'phone', 'label' => 'A'])['input_type']);
        self::assertSame('text', self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'text', 'label' => 'A'])['input_type']);
    }

    /**
     * `properties.hidden` asks for a value that travels with the submission
     * without ever being drawn as a control — the answer comes from
     * elsewhere (a default, a prefilled value), not from a visitor looking at
     * a box.
     */
    public function testAFieldMarkedHiddenInPropertiesRendersAsANativeHiddenInput(): void
    {
        $model = self::viewModel([
            'fieldId' => 'last_name', 'name' => 'last_name', 'type' => 'text', 'label' => 'Last Name',
            'properties' => ['hidden' => true],
        ]);

        self::assertSame('hidden', $model['input_type']);
        self::assertSame('field-text.twig', $model['template'], 'the field type still decides which partial renders it');
    }

    public function testAFieldWithNoHiddenPropertyKeepsItsOrdinaryInputType(): void
    {
        self::assertSame('text', self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'text', 'label' => 'A'])['input_type']);
    }

    /** `hasDefaultValue` fills in an otherwise-unanswered field with the form author's authored default. */
    public function testAnUnansweredFieldWithADeclaredDefaultValueUsesIt(): void
    {
        $model = self::viewModel([
            'fieldId' => 'bmi_height_unit', 'name' => 'bmi_height_unit', 'type' => 'text', 'label' => 'height_unit',
            'properties' => ['hidden' => true, 'hasDefaultValue' => true, 'defaultValue' => 'in'],
        ]);

        self::assertSame('in', $model['value']);
    }

    /** A visitor's own answer, even an empty one, is never overwritten by the authored default. */
    public function testAnAnsweredFieldKeepsItsOwnAnswerOverTheDeclaredDefault(): void
    {
        $model = self::viewModel([
            'fieldId' => 'a', 'name' => 'a', 'type' => 'text', 'label' => 'A',
            'properties' => ['hasDefaultValue' => true, 'defaultValue' => 'in'],
        ], 'cm');

        self::assertSame('cm', $model['value']);
    }

    public function testAFieldWithNoDeclaredDefaultIsUnaffected(): void
    {
        self::assertSame('', self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'text', 'label' => 'A'])['value']);
    }

    /** The default also has to reach a choice field's selection, not only a text field's value. */
    public function testADeclaredDefaultMarksAChoiceFieldsOptionSelected(): void
    {
        $model = self::viewModel([
            'fieldId' => 'age_confirmation', 'name' => 'age_confirmation', 'type' => 'choice-multi', 'label' => 'Age',
            'properties' => [
                'options' => [['value' => 'yes', 'label' => 'Yes'], ['value' => 'no', 'label' => 'No']],
                'choiceInputType' => 'radio',
                'multiSelect' => false,
                'hasDefaultValue' => true,
                'defaultValue' => 'yes',
            ],
        ]);

        self::assertTrue($model['options'][0]['selected']);
        self::assertFalse($model['options'][1]['selected']);
    }

    public function testBuildsAStableErrorIdSoTheInputCanPointAtItsMessage(): void
    {
        $model = self::viewModel(['fieldId' => 'first_name', 'name' => 'first_name', 'type' => 'text', 'label' => 'A'], null, 'Required.');

        self::assertSame('Required.', $model['error']);
        self::assertSame('intake-error-first_name', $model['error_id'], '[25.4]: errors are programmatically associated with their field');
    }

    public function testHasNoErrorIdWhenThereIsNoError(): void
    {
        self::assertNull(self::viewModel(['fieldId' => 'a', 'name' => 'a', 'type' => 'text', 'label' => 'A'])['error_id']);
    }

    public function testMarksTheSelectedOptionsOfAMultiSelect(): void
    {
        $model = self::viewModel([
            'fieldId' => 'c', 'name' => 'c', 'type' => 'choice-multi', 'label' => 'C',
            'properties' => ['options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]],
        ], ['b']);

        self::assertFalse($model['options'][0]['selected']);
        self::assertTrue($model['options'][1]['selected']);
    }

    public function testMarksTheSelectedOptionOfASingleChoiceGivenAScalarAnswer(): void
    {
        $model = self::viewModel([
            'fieldId' => 'c', 'name' => 'c', 'type' => 'choice-single', 'label' => 'C',
            'properties' => ['options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]],
        ], 'a');

        self::assertTrue($model['options'][0]['selected']);
        self::assertFalse($model['options'][1]['selected']);
    }

    public function testAHiddenStateIsCarriedSoTheMarkupCanBeRenderedAndConcealed(): void
    {
        $model = self::viewModel([
            'fieldId' => 'd', 'name' => 'd', 'type' => 'text', 'label' => 'D',
            'conditions' => [['conditionId' => 'c1', 'action' => 'show', 'logic' => 'and', 'rules' => [['field' => 'x', 'operator' => 'equals', 'value' => 'yes']]]],
        ]);

        self::assertTrue($model['hidden'], 'the field is rendered and concealed, never omitted [10.6a]');
        self::assertFalse($model['required'], '[10.19]');
    }

    public function testExposesTheBmiSubfieldsInAuthoredOrder(): void
    {
        $model = self::viewModel([
            'fieldId' => 'bmi', 'name' => 'bmi_measurement', 'type' => 'bmi', 'label' => 'Height & Weight',
            'subfields' => [
                ['subfieldId' => 'bmi_unit_system', 'name' => 'bmi_unit_system', 'type' => 'dropdown', 'label' => 'Unit', 'hidden' => true, 'order' => 12],
                ['subfieldId' => 'bmi_height', 'name' => 'bmi_height', 'type' => 'number', 'label' => 'Height', 'order' => 13],
                ['subfieldId' => 'bmi_weight', 'name' => 'bmi_weight', 'type' => 'number', 'label' => 'Weight', 'order' => 14],
            ],
        ]);

        self::assertSame(['bmi_unit_system', 'bmi_height', 'bmi_weight'], array_column($model['subfields'], 'name'));
        self::assertTrue($model['subfields'][0]['hidden']);
    }

    public function testCarriesTheAlertTypeAndTextForANotice(): void
    {
        $model = self::viewModel([
            'fieldId' => 'n', 'name' => 'n', 'type' => 'alert', 'label' => 'Notice',
            'properties' => ['alertType' => 'danger', 'alertText' => 'Not eligible.'],
        ]);

        self::assertSame('danger', $model['alert_type']);
        self::assertSame('Not eligible.', $model['alert_text']);
    }

    public function testFallsBackToASafeAlertTypeWhenNoneIsAuthored(): void
    {
        $model = self::viewModel(['fieldId' => 'n', 'name' => 'n', 'type' => 'alert', 'label' => 'Notice']);

        self::assertSame('info', $model['alert_type']);
    }

    /**
     * A `template` naming a file that is not on disk is a fatal Twig error at
     * render time, on a page a visitor is part-way through, so the mapping is
     * checked against the filesystem for the whole vocabulary rather than for
     * the handful of types the cases above happen to name.
     */
    public function testEveryTypeInTheVocabularyNamesAPartialThatExists(): void
    {
        $directory = dirname(__DIR__, 2) . '/theme/templates/partials/intake/';
        $types = [...FieldTypes::VALUE_TYPES, ...FieldTypes::DISPLAY_TYPES, 'signature'];

        foreach ($types as $type) {
            $template = self::viewModel(['fieldId' => 'x', 'name' => 'x', 'type' => $type, 'label' => 'X'])['template'];

            self::assertFileIsReadable($directory . $template, "{$type} maps to a missing partial: {$template}");
        }
    }

    public function testAStoredIsoDateIsShownInThePickersOrder(): void
    {
        $raw = ['fieldId' => 'dob', 'name' => 'dob', 'type' => 'picker-date', 'label' => 'Date of birth'];

        self::assertSame('01 / 23 / 2001', self::viewModel($raw, '2001-01-23')['value']);
        self::assertSame('23/01/2001', self::viewModel($raw, '23/01/2001')['value'], 'not a date: shown back as typed');
    }
}
