<?php

declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Presentation\CanonicalPlacementValidator;

it('preserves saved field order label preferences and submit controls', function(): void {
    $definition = sourceImportDefinition();
    $definition->fields[] = (object) ['key' => 'phone', 'type' => 'phone', 'label' => (object) ['en_US' => 'Phone']];
    $block = placementTestBlock([placementTestInput('phone'),[
        'blockName' => 'core/group',
        'innerBlocks' => [placementTestInput('email', ['showLabel' => false])]
    ],[
        'blockName' => 'filemaker/submit',
        'attrs' => [],
        'innerBlocks' => []
    ]]);

    $original = $block;
    $plan = (new CanonicalPlacementValidator())->validate(editorProjectionRecord($definition, state: 'active'), $block);

    expect($plan)->toBe(['keys' => ['phone', 'email'], 'show_labels' => ['phone' => true, 'email' => false], 'submit_count' => 1]);
    expect($block)->toBe($original);
});

it('allows required hidden fields to remain entirely server-resolved', function(): void {
    $definition = sourceImportDefinition();
    $definition->fields[] = (object) ['key' => 'campaign', 'type' => 'hidden', 'required' => true, 'label' => (object) ['en_US' => 'Campaign'], 'default' => 'server-only-marker'];
    $plan = (new CanonicalPlacementValidator())->validate(editorProjectionRecord($definition, state: 'active'), placementTestBlock([placementTestInput()]));

    expect($plan['keys'])->toBe(['email']);
    expect(json_encode($plan, JSON_THROW_ON_ERROR))->not->toContain('campaign', 'server-only-marker');
});

it('rejects missing required fields regardless of browser supplied field lists', function(): void {
    $old = $_POST;

    try {
        $_POST = ['fm_fields' => '["email"]', 'values' => ['email' => 'person@example.com']];

        expect(fn() => (new CanonicalPlacementValidator())->validate(editorProjectionRecord(state: 'active'), placementTestBlock()))->toThrow(ContractViolation::class, 'PLACEMENT_REQUIRED_FIELD_MISSING');
    } finally {
        $_POST = $old;
    }
});

it('rejects unassigned unknown and repeated field mappings', function(array $children, string $code): void {
    expect(fn() => (new CanonicalPlacementValidator())->validate(editorProjectionRecord(state: 'active'), placementTestBlock($children)))->toThrow(ContractViolation::class, $code);
})->with([
    [[placementTestInput('')], 'PLACEMENT_FIELD_UNASSIGNED'],
    [[placementTestInput(null)], 'PLACEMENT_FIELD_UNASSIGNED'],
    [[placementTestInput(['email'])], 'PLACEMENT_FIELD_UNASSIGNED'],
    [[placementTestInput('removed')], 'PLACEMENT_FIELD_UNKNOWN'],
    [[placementTestInput(' email ')], 'PLACEMENT_FIELD_UNKNOWN'],
    [[placementTestInput(), placementTestInput()], 'PLACEMENT_FIELD_DUPLICATE']
]);

it('rejects a hidden field explicitly placed as an input', function(): void {
    $definition = sourceImportDefinition();
    $definition->fields[] = (object) ['key' => 'campaign', 'type' => 'hidden', 'label' => (object) ['en_US' => 'Campaign'], 'default' => 'server'];

    expect(fn() => (new CanonicalPlacementValidator())->validate(editorProjectionRecord($definition, state: 'active'), placementTestBlock([placementTestInput(), placementTestInput('campaign')])
        ))->toThrow(ContractViolation::class, 'PLACEMENT_FIELD_UNKNOWN');
});

it('rejects another form identity or an ambiguous legacy reference', function(array $attributes, string $code): void {
    expect(fn() => (new CanonicalPlacementValidator())->validate(editorProjectionRecord(state: 'active'), placementTestBlock([placementTestInput()], $attributes)))->toThrow(ContractViolation::class, $code);
})->with([
    [['canonicalFormId' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'], 'PLACEMENT_FORM_INVALID'],
    [['canonicalFormId' => ['invalid']], 'PLACEMENT_FORM_INVALID'],
    [['formId' => 42], 'PLACEMENT_FORM_AMBIGUOUS'],
    [['formId' => '0'], 'PLACEMENT_FORM_AMBIGUOUS']
]);

it('requires a present Active definition', function(string $state, bool $present): void {
    expect(fn() => (new CanonicalPlacementValidator())->validate(editorProjectionRecord(state: $state, present: $present), placementTestBlock([placementTestInput()])))->toThrow(ContractViolation::class, 'FORM_UNAVAILABLE');
})->with([
    ['draft', true],
    ['disabled', true],
    ['disabled', false]
]);

it('rejects nested forms and unresolved dynamic providers', function(string $name, string $code): void {
    $block = placementTestBlock([placementTestInput(), [
        'blockName' => 'core/group',
        'innerBlocks' => [['blockName' => $name, 'innerBlocks' => []]]
    ]]);

    expect(fn() => (new CanonicalPlacementValidator())->validate(editorProjectionRecord(state: 'active'), $block))->toThrow(ContractViolation::class, $code);
})->with([
    ['filemaker/form', 'PLACEMENT_FORM_NESTED'],
    ['core/block', 'PLACEMENT_DYNAMIC_UNSUPPORTED'],
    ['core/template-part', 'PLACEMENT_DYNAMIC_UNSUPPORTED'],
    ['core/post-content', 'PLACEMENT_DYNAMIC_UNSUPPORTED'],
    ['core/query', 'PLACEMENT_DYNAMIC_UNSUPPORTED']
]);

it('does not coerce raw label preferences or accept children inside an input', function(bool $child): void {
    $input = placementTestInput('email', ['showLabel' => $child ? false : 'false']);

    if ($child) {
        $input['innerBlocks'] = [['blockName' => 'core/paragraph', 'innerBlocks' => []]];
    }

    expect(fn() => (new CanonicalPlacementValidator())->validate(editorProjectionRecord(state: 'active'), placementTestBlock([$input])))->toThrow(ContractViolation::class, $child ? 'PLACEMENT_STRUCTURE_INVALID' : 'PLACEMENT_ATTRIBUTES_INVALID');
})->with([false, true]);

it('bounds traversal while accepting the editor depth boundary', function(): void {
    $children = [placementTestInput()];

    for ($i = 0; $i < 32; $i++) {
        $children = [['blockName' => 'core/group', 'innerBlocks' => $children]];
    }

    $validator = new CanonicalPlacementValidator();
    $form = editorProjectionRecord(state: 'active');

    expect($validator->validate($form, placementTestBlock($children))['keys'])->toBe(['email']);

    $children = [['blockName' => 'core/group', 'innerBlocks' => $children]];

    expect(fn() => $validator->validate($form, placementTestBlock($children)))->toThrow(ContractViolation::class, 'PLACEMENT_STRUCTURE_TOO_LARGE');

    $many = array_fill(0, 2000, ['blockName' => 'core/paragraph', 'innerBlocks' => []]);
    $many[] = placementTestInput();

    expect(fn() => $validator->validate($form, placementTestBlock($many)))->toThrow(ContractViolation::class, 'PLACEMENT_STRUCTURE_TOO_LARGE');
});