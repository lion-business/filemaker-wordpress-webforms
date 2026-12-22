<?php

declare(strict_types=1);

use FileMakerForms\Contracts\CanonicalCatalogueValidator;
use FileMakerForms\Contracts\ContractViolation;

it('validates both B01 catalogue examples', function(string $name): void {
    $examples = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/Contracts/examples.json'), false, 64, JSON_THROW_ON_ERROR);

    $result = (new CanonicalCatalogueValidator())->validate(semanticTestJson($examples->{$name}));

    expect($result->forms)->toHaveCount(count($examples->{$name}->forms));
    expect($result->forms[0]->fields[0]->required)->toBeTrue();
})->with(['catalogue', 'multiform_catalogue']);

it('accepts valid typed defaults and constraints', function(array $properties): void {
    $document = semanticTestCatalogue();
    $field = semanticTestField($properties);
    $document->forms[0]->fields = [$field];

    $result = (new CanonicalCatalogueValidator())->validate(semanticTestJson($document));

    $normalized = $result->forms[0]->fields[0];

    expect($normalized->default)->toBe($field->default);
    expect($normalized->required)->toBeFalse();
})->with([
    [['type' => 'email', 'default' => 'person@example.com']],
    [['type' => 'url', 'default' => 'https://example.com/path?q=value']],
    [['type' => 'date', 'default' => '2024-02-29']],
    [['type' => 'time', 'default' => '23:59:59']],
    [['type' => 'datetime', 'default' => '2024-02-29T09:30']],
    [['type' => 'date', 'default' => '']],
    [['type' => 'hidden', 'default' => ' website ']],
    [['type' => 'text', 'default' => 'é🙂', 'validation' => ['min_length' => 2, 'max_length' => 2]]],
    [['type' => 'number', 'default' => 0.3, 'validation' => ['min' => 0, 'step' => 0.1]]],
    [['type' => 'number', 'default' => 5e-7, 'validation' => ['step' => 1e-7]]],
    [['type' => 'currency', 'default' => '10.00', 'validation' => ['min' => '0.00', 'max' => '10.00', 'step' => '0.01']]],
    [['type' => 'currency', 'default' => '0.15', 'validation' => ['min' => '0.05', 'step' => '0.10']]],
    [['type' => 'currency', 'default' => '999999999999999999999999999999.04', 'validation' => ['step' => '0.02']]],
    [['type' => 'checkbox', 'default' => ['news'], 'options' => [['value' => 'news', 'label' => ['en_US' => 'News']]]]]
]);

it('rejects invalid catalogue identities or missing default translations', function(Closure $change, string $reason): void {
    $document = semanticTestCatalogue();
    $change($document);

    expect(fn() => (new CanonicalCatalogueValidator())->validate(semanticTestJson($document)))->toThrow(ContractViolation::class, $reason);
})->with([
    'duplicate form' => [function($d) { $d->forms[] = clone $d->forms[0]; }, 'CATALOGUE_DUPLICATE_FORM_KEY'],
    'duplicate field' => [function($d) { $d->forms[0]->fields[] = clone $d->forms[0]->fields[0]; }, 'FORM_DUPLICATE_FIELD_KEY'],
    'form name' => [function($d) { $d->forms[0]->name = (object) ['fr_FR' => 'Contact']; }, 'TEXT_DEFAULT_LOCALE_MISSING'],
    'form description' => [function($d) { $d->forms[0]->description = (object) ['fr_FR' => 'Description']; }, 'TEXT_DEFAULT_LOCALE_MISSING'],
    'form message' => [function($d) { $d->forms[0]->messages = (object) ['success' => (object) ['fr_FR' => 'Merci']]; }, 'TEXT_DEFAULT_LOCALE_MISSING'],
    'field label' => [function($d) { $d->forms[0]->fields[0]->label = (object) ['fr_FR' => 'Email']; }, 'TEXT_DEFAULT_LOCALE_MISSING'],
    'field help' => [function($d) { $d->forms[0]->fields[0]->help = (object) ['fr_FR' => 'Aide']; }, 'TEXT_DEFAULT_LOCALE_MISSING'],
    'field placeholder' => [function($d) { $d->forms[0]->fields[0]->placeholder = (object) ['fr_FR' => 'Texte']; }, 'TEXT_DEFAULT_LOCALE_MISSING'],
    'option label' => [function($d) { $d->forms[0]->fields = [semanticTestField(['type' => 'select', 'options' => [['value' => 'a', 'label' => ['fr_FR' => 'A']]]])]; }, 'TEXT_DEFAULT_LOCALE_MISSING'],
    'unsafe revision' => [function($d) { $d->forms[0]->revision = 9007199254740992; }, 'NUMBER_OUT_OF_RANGE']
]);

it('rejects invalid field semantics', function(array $properties, string $reason): void {
    $document = semanticTestCatalogue();
    $document->forms[0]->fields = [semanticTestField($properties)];

    expect(fn() => (new CanonicalCatalogueValidator())->validate(semanticTestJson($document)))->toThrow(ContractViolation::class, $reason);
})->with([
    [['default' => 'a', 'validation' => ['min_length' => 3, 'max_length' => 2]], 'CONSTRAINT_RANGE_INVALID'],
    [['default' => 'é', 'validation' => ['min_length' => 2]], 'DEFAULT_LENGTH_INVALID'],
    [['default' => 'é🙂', 'validation' => ['max_length' => 1]], 'DEFAULT_LENGTH_INVALID'],
    [['type' => 'email', 'default' => ' person@example.com '], 'DEFAULT_FORMAT_INVALID'],
    [['type' => 'email', 'default' => 'person@localhost'], 'DEFAULT_FORMAT_INVALID'],
    [['type' => 'url', 'default' => 'javascript:alert(1)'], 'DEFAULT_FORMAT_INVALID'],
    [['type' => 'url', 'default' => 'https://user:password@example.com'], 'DEFAULT_FORMAT_INVALID'],
    [['type' => 'date', 'default' => '2023-02-29'], 'DEFAULT_FORMAT_INVALID'],
    [['type' => 'date', 'default' => '2024-13-01'], 'DEFAULT_FORMAT_INVALID'],
    [['type' => 'time', 'default' => '24:00'], 'DEFAULT_FORMAT_INVALID'],
    [['type' => 'time', 'default' => '12:30:60'], 'DEFAULT_FORMAT_INVALID'],
    [['type' => 'datetime', 'default' => '2024-02-29T09:30Z'], 'DEFAULT_FORMAT_INVALID'],
    [['type' => 'number', 'default' => 0.31, 'validation' => ['step' => 0.1]], 'DEFAULT_STEP_MISMATCH'],
    [['type' => 'number', 'validation' => ['min' => 2, 'max' => 1]], 'CONSTRAINT_RANGE_INVALID'],
    [['type' => 'number', 'default' => 9007199254740992], 'NUMBER_OUT_OF_RANGE'],
    [['type' => 'number', 'validation' => ['max' => 1e30]], 'NUMBER_OUT_OF_RANGE'],
    [['type' => 'currency', 'validation' => ['min' => '2', 'max' => '1']], 'CONSTRAINT_RANGE_INVALID'],
    [['type' => 'currency', 'validation' => ['step' => '0.00']], 'CONSTRAINT_STEP_INVALID'],
    [['type' => 'currency', 'validation' => ['step' => '-0.01']], 'CONSTRAINT_STEP_INVALID'],
    [['type' => 'currency', 'default' => '0.99', 'validation' => ['min' => '1.00']], 'DEFAULT_OUT_OF_RANGE'],
    [['type' => 'currency', 'default' => '1.01', 'validation' => ['max' => '1.00']], 'DEFAULT_OUT_OF_RANGE'],
    [['type' => 'currency', 'default' => '999999999999999999999999999999.03', 'validation' => ['step' => '0.02']], 'DEFAULT_STEP_MISMATCH'],
    [['type' => 'select', 'default' => 'missing', 'options' => [['value' => 'a', 'label' => ['en_US' => 'A']]]], 'DEFAULT_OPTION_INVALID'],
    [['type' => 'checkbox', 'default' => ['missing'], 'options' => [['value' => 'a', 'label' => ['en_US' => 'A']]]], 'DEFAULT_OPTION_INVALID'],
    [['type' => 'select', 'options' => [['value' => 'a', 'label' => ['en_US' => 'A']], ['value' => 'a', 'label' => ['en_US' => 'Again']]]], 'FIELD_DUPLICATE_OPTION_VALUE']
]);

it('does not coerce a numeric string into a number default', function(): void {
    $document = semanticTestCatalogue();
    $document->forms[0]->fields = [semanticTestField(['type' => 'number', 'default' => '1'])];

    expect(fn() => (new CanonicalCatalogueValidator())->validate(semanticTestJson($document)))->toThrow(ContractViolation::class, 'CONTRACT_SCHEMA_INVALID');
});

it('normalizes omitted required without inventing a default', function(): void {
    $result = (new CanonicalCatalogueValidator())->validate(semanticTestJson(semanticTestCatalogue()));

    expect($result->forms[0]->fields[1]->required)->toBeFalse();

    expect(property_exists($result->forms[0]->fields[1], 'default'))->toBeFalse();
});

it('keeps identity uniqueness local to each validation call', function(): void {
    $json = semanticTestJson(semanticTestCatalogue());
    $validator = new CanonicalCatalogueValidator();

    expect($validator->validate($json)->forms[0]->key)->toBe('contact');
    expect($validator->validate($json)->forms[0]->key)->toBe('contact');
});

it('rejects empty replacement catalogues', function(): void {
    expect(fn() => (new CanonicalCatalogueValidator())->validate('{"kind":"fm_forms.catalogue","schema_version":1,"forms":[]}'))->toThrow(ContractViolation::class, 'CATALOGUE_EMPTY');
});

it('reports a value-free location for a bad default', function(): void {
    $document = semanticTestCatalogue();
    $document->forms[0]->fields[0]->default = 'private invalid email';

    try {
        (new CanonicalCatalogueValidator())->validate(semanticTestJson($document));

        test()->fail('Expected rejection.');
    } catch (ContractViolation $e) {
        expect($e->details())->toBe([
            'code' => 'DEFAULT_FORMAT_INVALID',
            'path' => '/forms/0/fields/0/default',
            'offset' => null
        ]);

        expect($e->getMessage())->not->toContain('private');
    }
});