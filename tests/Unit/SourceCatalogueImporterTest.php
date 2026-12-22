<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\SourceCatalogueImporter;
use FileMakerForms\Contracts\ContractViolation;

beforeEach(function(): void {
    $this->sourceA = '11111111-1111-4111-8111-111111111111';
    $this->sourceB = '22222222-2222-4222-8222-222222222222';
    $this->oldId = 'a0000000-0000-4000-8000-000000000001';
    $this->store = new TestCanonicalCatalogueStore([$this->sourceA => 0, $this->sourceB => 0]);
    $this->importer = sourceTestImporter($this->store);
});

it('keeps equal keys in different sources distinct and replaces only one source', function(): void {
    $json = sourceImportJson([sourceImportDefinition()]);

    $this->importer->import($this->sourceA, 0, $json);
    $this->importer->import($this->sourceB, 0, $json);

    $a = $this->store->records[$this->sourceA]['contact'];
    $b = $this->store->records[$this->sourceB]['contact'];

    expect($a->id)->not->toBe($b->id);

    $result = $this->importer->import($this->sourceA, 1, sourceImportJson([sourceImportDefinition('enquiry')]));

    expect($result)->toBe([
        'added' => 1,
        'updated' => 0,
        'unchanged' => 0,
        'retired' => 1,
        'restored' => 0,
        'generation' => 2
    ]);

    expect($this->store->records[$this->sourceA]['contact']->present)->toBeFalse();
    expect($this->store->records[$this->sourceA]['enquiry']->state)->toBe('draft');
    expect($this->store->records[$this->sourceB]['contact'])->toBe($b);
    expect($this->store->generations[$this->sourceB])->toBe(1);
});

it('retains the UUID and disabled state when a revision advances', function(): void {
    $this->store->records[$this->sourceA]['contact'] = sourceImportRecord($this->oldId, $this->sourceA, sourceImportDefinition(), 'disabled');

    $result = $this->importer->import($this->sourceA, 0, sourceImportJson([sourceImportDefinition('contact', 2, 'Updated')]));
    $record = $this->store->records[$this->sourceA]['contact'];

    expect($result['updated'])->toBe(1);
    expect($record->id)->toBe($this->oldId);
    expect($record->revision)->toBe(2);
    expect($record->state)->toBe('disabled');
});

it('does not treat object property order as a content change', function(): void {
    $definition = sourceImportDefinition();

    $this->store->records[$this->sourceA]['contact'] = sourceImportRecord($this->oldId, $this->sourceA, $definition);

    $reordered = (object) array_reverse(get_object_vars($definition), true);
    $reordered->fields[0] = (object) array_reverse(get_object_vars($definition->fields[0]), true);

    $result = $this->importer->import($this->sourceA, 0, sourceImportJson([$reordered]));

    expect($result['unchanged'])->toBe(1);
    expect($this->store->saveCalls)->toBe(0);
});

it('rejects invalid revisions before writing any planned record', function(int $revision, string $name, string $reason): void {
    $this->store->records[$this->sourceA]['contact'] = sourceImportRecord($this->oldId, $this->sourceA, sourceImportDefinition('contact', 2));

    $forms = [
        sourceImportDefinition('new_form'),
        sourceImportDefinition('contact', $revision, $name)
    ];

    expect(fn() => $this->importer->import($this->sourceA, 0, sourceImportJson($forms)))->toThrow(ContractViolation::class, $reason);
    expect($this->store->saveCalls)->toBe(0);
    expect($this->store->generations[$this->sourceA])->toBe(0);
})->with([
    [1, 'Contact', 'FORM_REVISION_ROLLBACK'],
    [2, 'Changed', 'FORM_REVISION_REQUIRED']
]);

it('rejects invalid input before opening storage', function(string $json): void {
    expect(fn() => $this->importer->import($this->sourceA, 0, $json))->toThrow(ContractViolation::class);
    expect($this->store->events)->toBe([]);
})->with(['invalid', '{"kind":"fm_forms.catalogue","schema_version":1,"forms":[]}']);

it('rejects a stale source generation before reading or writing forms', function(): void {
    $this->store->generations[$this->sourceA] = 1;

    expect(fn() => $this->importer->import($this->sourceA, 0, sourceImportJson([sourceImportDefinition()])))->toThrow(ContractViolation::class, 'SOURCE_CHANGED');
    expect($this->store->events)->toBe(['begin', 'lock', 'rollback']);
    expect($this->store->generations[$this->sourceA])->toBe(1);
});

it('does not create an unknown source implicitly', function(): void {
    unset($this->store->generations[$this->sourceA]);

    expect(fn() => $this->importer->import($this->sourceA, 0, sourceImportJson([sourceImportDefinition()])))->toThrow(RuntimeException::class, 'Unknown or unlocked form source.');
    expect(array_key_exists($this->sourceA, $this->store->generations))->toBeFalse();
    expect($this->store->saveCalls)->toBe(0);
});

it('restores all records and generation when a later write fails', function(): void {
    $this->store->failOnSave = 2;

    expect(fn() => $this->importer->import($this->sourceA, 0, sourceImportJson([sourceImportDefinition('one'), sourceImportDefinition('two')])))->toThrow(RuntimeException::class, 'Simulated write failure.');

    expect($this->store->saveCalls)->toBe(2);
    expect($this->store->records)->toBe([]);
    expect($this->store->generations[$this->sourceA])->toBe(0);
    expect(end($this->store->events))->toBe('rollback');
});

it('does not report success when commit fails', function(): void {
    $this->store->failOnCommit = true;

    expect(fn() => $this->importer->import($this->sourceA, 0, sourceImportJson([sourceImportDefinition()])))->toThrow(RuntimeException::class, 'Simulated commit failure.');

    expect($this->store->records)->toBe([]);
    expect($this->store->generations[$this->sourceA])->toBe(0);
});

it('restores a retired key with its original UUID and disabled state', function(): void {
    $this->store->records[$this->sourceA]['contact'] = sourceImportRecord($this->oldId, $this->sourceA, sourceImportDefinition(), 'disabled');

    $this->importer->import($this->sourceA, 0, sourceImportJson([sourceImportDefinition('replacement')]));

    $result = $this->importer->import($this->sourceA, 1, sourceImportJson([sourceImportDefinition()]));
    $record = $this->store->records[$this->sourceA]['contact'];

    expect($result['restored'])->toBe(1);
    expect($record->id)->toBe($this->oldId);
    expect($record->present)->toBeTrue();
    expect($record->state)->toBe('disabled');
});

it('requires review before changing or removing an active form', function(bool $remove, string $reason): void {
    $old = sourceImportRecord($this->oldId, $this->sourceA, sourceImportDefinition(), 'active');

    $this->store->records[$this->sourceA]['contact'] = $old;
    $forms = [sourceImportDefinition('new_form')];

    if (!$remove) {
        $forms[] = sourceImportDefinition('contact', 2, 'Changed');
    }

    expect(fn() => $this->importer->import($this->sourceA, 0, sourceImportJson($forms)))->toThrow(ContractViolation::class, $reason);
    expect($this->store->saveCalls)->toBe(0);
    expect($this->store->records[$this->sourceA]['contact'])->toBe($old);
})->with([
    [false, 'ACTIVE_FORM_CHANGE_REQUIRES_REVIEW'],
    [true, 'ACTIVE_FORM_REMOVAL_REQUIRES_REVIEW']
]);

it('accepts an unchanged active form without changing its state', function(): void {
    $this->store->records[$this->sourceA]['contact'] = sourceImportRecord($this->oldId, $this->sourceA, sourceImportDefinition(), 'active');

    $result = $this->importer->import($this->sourceA, 0, sourceImportJson([sourceImportDefinition()]));

    expect($result['unchanged'])->toBe(1);
    expect($this->store->saveCalls)->toBe(0);
    expect($this->store->records[$this->sourceA]['contact']->state)->toBe('active');
});

it('rejects duplicate generated UUIDs before writing', function(): void {
    $importer = new SourceCatalogueImporter($this->store, fn(): string => $this->oldId);

    expect(fn() => $importer->import($this->sourceA, 0, sourceImportJson([sourceImportDefinition('one'), sourceImportDefinition('two')])))->toThrow(RuntimeException::class, 'Invalid generated form identity.');
    expect($this->store->saveCalls)->toBe(0);
});

it('rejects a storage response belonging to another source', function(): void {
    $this->store->records[$this->sourceA]['contact'] = sourceImportRecord($this->oldId, $this->sourceB, sourceImportDefinition());

    expect(fn() => $this->importer->import($this->sourceA, 0, sourceImportJson([sourceImportDefinition()])))->toThrow(RuntimeException::class, 'Invalid catalogue storage result.');
    expect($this->store->saveCalls)->toBe(0);
});

it('rejects invalid trusted source arguments without opening storage', function(string $sourceId, int $generation, string $reason): void {
    expect(fn() => $this->importer->import($sourceId, $generation, sourceImportJson([sourceImportDefinition()])))->toThrow(ContractViolation::class, $reason);
    expect($this->store->events)->toBe([]);
})->with([
    ['arbitrary-source', 0, 'SOURCE_ID_INVALID'],
    ['11111111-1111-4111-8111-111111111111', -1, 'SOURCE_GENERATION_INVALID']
]);

it('updates returned active forms without retiring omitted forms', function(): void {
    $active = sourceImportRecord($this->oldId, $this->sourceA, sourceImportDefinition(), 'active');
    $omitted = sourceImportRecord('a0000000-0000-4000-8000-000000000002', $this->sourceA, sourceImportDefinition('omitted'), 'active');

    $this->store->records[$this->sourceA] = ['contact' => $active, 'omitted' => $omitted];

    $guard = static function(): void {};
    $result = $this->importer->syncReturnedForms($this->sourceA, 0, sourceImportJson([sourceImportDefinition('contact', 2, 'Updated')]), $guard);

    expect($result['updated'])->toBe(1);
    expect($result['retired'])->toBe(0);
    expect($this->store->records[$this->sourceA]['contact']->id)->toBe($active->id);
    expect($this->store->records[$this->sourceA]['contact']->state)->toBe('active');
    expect($this->store->records[$this->sourceA]['omitted'])->toBe($omitted);

    $empty = $this->importer->syncReturnedForms($this->sourceA, 1, sourceImportJson([]), $guard);

    expect($empty['generation'])->toBe(1);
    expect($this->store->saveCalls)->toBe(1);
    expect($this->store->records[$this->sourceA]['omitted'])->toBe($omitted);
});