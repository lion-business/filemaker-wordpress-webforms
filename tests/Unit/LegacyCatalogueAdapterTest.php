<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\LegacyCatalogueAdapter;
use FileMakerForms\Contracts\ContractViolation;

it('converts a cached legacy definition with an explicit locale and private mapping', function(): void {
    $plan = (new LegacyCatalogueAdapter())->convert(legacyTestRows(), 'fr_FR');
$form = json_decode($plan['json'])->forms[0];

    expect($form->key)->toBe('form_76');
    expect($form->name->fr_FR)->toBe('Budget');
    expect($form->fields[0]->key)->toBe('field_399');
    expect(property_exists($form->fields[0], 'default'))->toBeFalse();

    expect($plan['bindings'][0]['legacy_id'])->toBe(42);
    expect($plan['bindings'][0]['mapping']->fields[0]->legacy_key)->toBe('399');

    expect(property_exists($form, 'filemaker_id'))->toBeFalse();
});

it('converts legacy number strings but preserves exact currency strings', function(): void {
    $adapter = new LegacyCatalogueAdapter();

    $number = $adapter->convert(changeLegacyField([
        'type' => 'number',
        'default' => '0.3',
        'min' => '0.1',
        'step' => '0.1',
    ]), 'en_US');

    expect(json_decode($number['json'])->forms[0]->fields[0]->default)->toBe(0.3);

    $money = $adapter->convert(changeLegacyField([
        'type' => 'currency',
        'default' => '10.00',
        'step' => '0.01',
    ]), 'en_US');

    expect(json_decode($money['json'])->forms[0]->fields[0]->default)->toBe('10.00');
});

it('rejects ambiguous money or unsupported legacy fields', function(array $properties, string $reason): void {
    expect(fn() => (new LegacyCatalogueAdapter())->convert(changeLegacyField($properties), 'en_US'))->toThrow(ContractViolation::class, $reason);
})->with([
    [['type' => 'currency', 'default' => 12.5], 'LEGACY_CURRENCY_REVIEW_REQUIRED'],
    [['type' => 'file'], 'CONTRACT_SCHEMA_INVALID'],
    [['unexpected_rule' => 'private'], 'LEGACY_FIELD_REVIEW_REQUIRED']
]);

it('rejects collisions introduced by legacy key conversion', function(): void {
    $rows = legacyTestRows();
    $form = json_decode($rows[0]['schema_json']);

    $other = clone $form->inputs[0];
    $other->key = 'field_399';
    $form->inputs[] = $other;

    $rows[0]['schema_json'] = json_encode($form, JSON_THROW_ON_ERROR);

    expect(fn() => (new LegacyCatalogueAdapter())->convert($rows, 'en_US'))->toThrow(ContractViolation::class, 'FORM_DUPLICATE_FIELD_KEY');
});

it('refuses an empty cache or an unspecified locale', function(): void {
    expect(fn() => (new LegacyCatalogueAdapter())->convert([], 'en_US'))->toThrow(ContractViolation::class, 'CATALOGUE_EMPTY');
    expect(fn() => (new LegacyCatalogueAdapter())->convert(legacyTestRows(), ''))->toThrow(ContractViolation::class, 'LEGACY_CONFIGURATION_INVALID');
});

it('rejects duplicate raw legacy members', function(): void {
    $rows = legacyTestRows();
    $rows[0]['schema_json'] = str_replace('"version":1', '"version":1,"version":1', $rows[0]['schema_json']);

    expect(fn() => (new LegacyCatalogueAdapter())->convert($rows, 'en_US'))->toThrow(ContractViolation::class, 'JSON_DUPLICATE_MEMBER');
});