<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Editor\EditorFormProjection;

it('exposes only the documented summary properties and keeps the UUID as a string', function(): void {
    $record = editorProjectionRecord();
    $summary = (new EditorFormProjection())->summary($record, 'en_US');

    expect($summary)->toBe([
        'id' => $record->id,
        'key' => 'contact',
        'revision' => 1,
        'state' => 'draft',
        'name' => 'Contact',
        'description' => '',
        'locale' => 'en_US',
        'default_locale' => 'en_US'
    ]);
});

it('allows current draft active and disabled records to be inspected without claiming they can submit', function(string $state): void {
    $data = (new EditorFormProjection())->detail(editorProjectionRecord(state: $state), 'en_US');

    expect($data['state'])->toBe($state);

    foreach (['can_submit', 'source_id', 'definition_json', 'messages'] as $key) {
        expect($data)->not->toHaveKey($key);
    }
})->with(['draft', 'active', 'disabled']);

it('does not project a retired record', function(): void {
    expect(fn() => (new EditorFormProjection())->detail(editorProjectionRecord(present: false), 'en_US'))->toThrow(ContractViolation::class, 'EDITOR_FORM_UNAVAILABLE');
});

it('resolves exact regional language and default translations deterministically', function(string $locale, string $expected): void {
    $definition = sourceImportDefinition();
    $definition->name = (object) ['en_US' => 'Default', 'fr_FR' => 'France', 'fr' => 'French', 'de_DE' => 'German'];
    $data = (new EditorFormProjection())->summary(editorProjectionRecord($definition), $locale);

    expect($data['name'])->toBe($expected);
    expect($data['locale'])->toBe($locale);
})->with([
    ['fr_FR', 'France'],
    ['fr_CH', 'French'],
    ['de_DE_formal', 'German'],
    ['uk', 'Default'],
    ['he_IL', 'Default']
]);

it('falls back separately for every translated property while preserving field and option identities', function(): void {
    $definition = sourceImportDefinition();
    $definition->description = (object) ['en_US' => 'Description'];
    $definition->fields = [(object) [
        'key' => 'country',
        'type' => 'select',
        'label' => (object) ['en_US' => 'Country', 'fr_FR' => 'Pays'],
        'help' => (object) ['en_US' => 'Choose a country'],
        'options' => [
            (object) [
                'value' => 'CH',
                'label' => (object) [
                    'en_US' => 'Switzerland',
                    'fr_FR' => 'Suisse'
                ],
            ],
            (object) [
                'value' => 'UA',
                'label' => (object) ['en_US' => 'Ukraine']
            ]
        ],
        'default' => 'CH'
    ]];

    $projection = new EditorFormProjection();
    $record = editorProjectionRecord($definition);
    $french = $projection->detail($record, 'fr_FR');
    $english = $projection->detail($record, 'en_US');

    expect($french['description'])->toBe('Description');
    expect($french['fields'][0])->toBe([
        'key' => 'country',
        'type' => 'select',
        'label' => 'Pays',
        'required' => false,
        'help' => 'Choose a country',
        'options' => [
            ['value' => 'CH', 'label' => 'Suisse'],
            ['value' => 'UA', 'label' => 'Ukraine']
        ],
        'default' => 'CH'
    ]);

    expect(array_column($french['fields'][0]['options'], 'value'))->toBe(array_column($english['fields'][0]['options'], 'value'));
    expect($french['fields'][0]['key'])->toBe($english['fields'][0]['key']);
});

it('omits server-resolved hidden fields entirely', function(): void {
    $definition = sourceImportDefinition();
    $definition->fields[] = (object) [
        'key' => 'campaign',
        'type' => 'hidden',
        'label' => (object) ['en_US' => 'Server campaign'],
        'default' => 'internal-campaign-marker'
    ];

    $data = (new EditorFormProjection())->detail(editorProjectionRecord($definition), 'en_US');

    expect(array_column($data['fields'], 'key'))->toBe(['email']);
    expect(json_encode($data, JSON_THROW_ON_ERROR))->not->toContain('campaign', 'internal-campaign-marker');
});

it('preserves visible field order native number values and exact currency strings', function(): void {
    $definition = sourceImportDefinition();
    $definition->fields = [
        (object) [
            'key' => 'amount',
            'type' => 'currency',
            'label' => (object) ['en_US' => 'Amount'],
            'default' => '10.00',
            'validation' => (object) ['min' => '0.00', 'step' => '0.01']
        ],
        (object) [
            'key' => 'quantity',
            'type' => 'number',
            'label' => (object) ['en_US' => 'Quantity'],
            'default' => 2,
            'validation' => (object) ['min' => 0, 'step' => 1]
        ],
        (object) [
            'key' => 'password',
            'type' => 'password',
            'label' => (object) ['en_US' => 'Password']
        ]
    ];

    $data = (new EditorFormProjection())->detail(editorProjectionRecord($definition), 'en_US');

    expect(array_column($data['fields'], 'key'))->toBe(['amount', 'quantity', 'password']);
    expect($data['fields'][0]['default'])->toBe('10.00');
    expect($data['fields'][0]['validation'])->toBe(['min' => '0.00', 'step' => '0.01']);
    expect($data['fields'][1]['default'])->toBe(2);
    expect($data['fields'][2])->not->toHaveKey('default');
});

it('returns independent checkbox arrays without changing stored definitions', function(): void {
    $definition = sourceImportDefinition();
    $definition->fields = [(object) [
        'key' => 'topics',
        'type' => 'checkbox',
        'label' => (object) ['en_US' => 'Topics'],
        'options' => [(object) [
            'value' => 'news',
            'label' => (object) ['en_US' => 'News']
        ]],
        'default' => ['news']
    ]];

    $record = editorProjectionRecord($definition);
    $original = $record->definitionJson;
    $projection = new EditorFormProjection();
    $first = $projection->detail($record, 'en_US');
    $first['fields'][0]['default'][] = 'changed';

    expect($projection->detail($record, 'en_US')['fields'][0]['default'])->toBe(['news']);
    expect($record->definitionJson)->toBe($original);
});

it('keeps authored text as data for the rendering layer to escape', function(): void {
    $definition = sourceImportDefinition(name: '</textarea><script>alert("x")</script>');
    $data = (new EditorFormProjection())->detail(editorProjectionRecord($definition), 'en_US');

    expect($data['name'])->toBe($definition->name->en_US);
});

it('rejects stored identity mismatches', function(string $property): void {
    $record = editorProjectionRecord();
    $bad = new CanonicalFormRecord($record->id, $record->sourceId, $property === 'key' ? 'other' : $record->key, $property === 'revision' ? 2 : $record->revision, $record->definitionJson);

    expect(fn() => (new EditorFormProjection())->detail($bad, 'en_US'))->toThrow(ContractViolation::class, 'FORM_DEFINITION_INVALID');
})->with(['key', 'revision']);

it('revalidates stored JSON before projecting it', function(string $json): void {
    $record = editorProjectionRecord();
    $bad = new CanonicalFormRecord($record->id, $record->sourceId, $record->key, $record->revision, $json);

    expect(fn() => (new EditorFormProjection())->detail($bad, 'en_US'))->toThrow(ContractViolation::class);
})->with(['{ invalid', '{}', 'null', '[]']);

it('rejects malformed requested locales', function(string $locale): void {
    expect(fn () => (new EditorFormProjection())->detail(editorProjectionRecord(), $locale))->toThrow(ContractViolation::class, 'EDITOR_LOCALE_INVALID');
})->with(['', 'fr-FR', '../en_US', '<script>', str_repeat('a', 65)]);

it('rejects unknown configuration properties in a stored definition', function(): void {
    $definition = sourceImportDefinition();
    $definition->connection = (object) ['password' => 'must-not-be-exposed'];
    $record = editorProjectionRecord();
    $bad = new CanonicalFormRecord($record->id, $record->sourceId, $record->key, $record->revision, json_encode($definition, JSON_THROW_ON_ERROR));

    expect(fn() => (new EditorFormProjection())->detail($bad, 'en_US'))->toThrow(ContractViolation::class);
});

it('rejects oversized stored definitions before building a validation document', function(): void {
    $record = editorProjectionRecord();
    $bad = new CanonicalFormRecord($record->id, $record->sourceId, $record->key, $record->revision, str_repeat('x', 1048576));

    expect(fn() => (new EditorFormProjection())->detail($bad, 'en_US'))->toThrow(ContractViolation::class, 'FORM_DEFINITION_INVALID');
});