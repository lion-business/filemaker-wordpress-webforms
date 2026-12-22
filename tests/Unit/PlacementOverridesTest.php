<?php

declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\FieldDefaultValue;
use FileMakerForms\Presentation\ResolvedCanonicalPlacement;
use FileMakerForms\Submission\CanonicalSubmittedValues;
use FileMakerForms\Submission\ParsedSubmission;

it('converts numeric and checkbox defaults without changing their meaning', function(): void {
    expect(FieldDefaultValue::fromText('number', '0'))->toBe(0);
    expect(FieldDefaultValue::fromText('number', '12.5'))->toBe(12.5);
    expect(FieldDefaultValue::fromText('checkbox', "a\r\nb"))->toBe(['a', 'b']);
    expect(FieldDefaultValue::fromText('textarea', " first\nsecond "))->toBe(" first\nsecond ");

    expect(fn() => FieldDefaultValue::fromText('number', ''))->toThrow(ContractViolation::class, 'DEFAULT_FORMAT_INVALID');
});

it('uses the effective list control for server validation without changing the synced form', function(): void {
    $definition = sourceImportDefinition();
    $definition->fields[] = (object) [
        'key' => 'choice',
        'type' => 'select',
        'label' => (object) ['en_US' => 'Choice'],
        'default' => 'a',
        'options' => [
            (object) ['value' => 'a', 'label' => (object) ['en_US' => 'A']],
            (object) ['value' => 'b', 'label' => (object) ['en_US' => 'B']]
        ]
    ];

    $form = editorProjectionRecord($definition, state: 'active');
    $original = $form->definitionJson;
    $block = placementTestBlock([
        placementTestInput('email'),
        placementTestInput('choice', ['inputType' => 'checkbox', 'defaultMode' => 'replace', 'defaultValue' => "a\nb"])
    ]);

    $placement = new ResolvedCanonicalPlacement($form, $block, 1, 28, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', str_repeat('a', 64));
    $effective = json_decode($placement->form->definitionJson, false, 64, JSON_THROW_ON_ERROR);

    expect($effective->fields[1]->type)->toBe('checkbox');
    expect($effective->fields[1]->default)->toBe(['a', 'b']);
    expect($form->definitionJson)->toBe($original);

    $request = new ParsedSubmission('json', 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', '', '', (object) ['email' => 'test@example.com', 'choice' => ['a', 'b']]);
    $values = (new CanonicalSubmittedValues())->validate($effective, $request, $placement->plan['keys']);

    expect($values->choice)->toBe(['a', 'b']);

    $request->values->choice = 'a';

    expect(fn() => (new CanonicalSubmittedValues())->validate($effective, $request, $placement->plan['keys']))->toThrow(ContractViolation::class, 'FIELD_TYPE_INVALID');
});

it('clears obsolete defaults and changes the placement context when settings change', function(): void {
    $definition = sourceImportDefinition();
    $definition->fields[0]->default = 'original@example.com';
    $form = editorProjectionRecord($definition, state: 'active');

    $resolve = static fn(array $settings): ResolvedCanonicalPlacement => new ResolvedCanonicalPlacement($form, placementTestBlock([placementTestInput('email', $settings)]), 1, 28, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', str_repeat('a', 64));
    $inherited = $resolve([]);
    $replaced = $resolve(['defaultMode' => 'replace', 'defaultValue' => 'replacement@example.com']);
    $cleared = $resolve(['defaultMode' => 'clear']);
    $obsolete = $resolve(['defaultMode' => 'replace', 'defaultValue' => 'invalid email']);

    $replacement = json_decode($replaced->form->definitionJson, false, 64, JSON_THROW_ON_ERROR);
    $clear = json_decode($cleared->form->definitionJson, false, 64, JSON_THROW_ON_ERROR);
    $invalid = json_decode($obsolete->form->definitionJson, false, 64, JSON_THROW_ON_ERROR);

    expect($replacement->fields[0]->default)->toBe('replacement@example.com');
    expect(property_exists($clear->fields[0], 'default'))->toBeFalse();
    expect(property_exists($invalid->fields[0], 'default'))->toBeFalse();
    expect($inherited->context->claims())->not->toBe($replaced->context->claims());
});

it('does not permit changing a scalar field into a list control', function(): void {
    expect(fn() => new ResolvedCanonicalPlacement(editorProjectionRecord(state: 'active'), placementTestBlock([placementTestInput('email', ['inputType' => 'checkbox'])]), 1, 28,
        'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', str_repeat('a', 64)))->toThrow(ContractViolation::class, 'PLACEMENT_INPUT_TYPE_INVALID');
});