<?php
declare(strict_types=1);

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\SourceCatalogueImporter;
use FileMakerForms\Contracts\ContractViolation;

it('previews additions and retirements without allocating IDs or writing records', function(): void {
    $source = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $store = new TestCanonicalCatalogueStore([$source => 0]);
    $store->records[$source]['old'] = sourceImportRecord('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', $source, sourceImportDefinition('old'));
    $calls = 0;
    $importer = new SourceCatalogueImporter($store, function() use(&$calls): string {
        $calls++;

        return 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    });

    $json = sourceImportJson([sourceImportDefinition('new')]);
    $preview = $importer->preview($source, 0, $json);

    expect($calls)->toBe(0);
    expect($store->saveCalls)->toBe(0);
    expect($store->generations[$source])->toBe(0);
    expect($store->records[$source]['old']->present)->toBeTrue();

    expect(array_column($preview['changes'], 'action'))->toBe(['added', 'retired']);

    $result = $importer->applyPreview($source, 0, $json, $preview['plan_digest']);

    expect($result)->toBe($preview['counts']);
    expect($calls)->toBe(1);
    expect($store->records[$source]['old']->present)->toBeFalse();
    expect($store->records[$source]['new']->state)->toBe('draft');
});

it('rejects a changed snapshot even when source generation was not advanced', function(): void {
    $source = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $store = new TestCanonicalCatalogueStore([$source => 0]);
    $old = sourceImportRecord('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', $source, sourceImportDefinition());
    $store->records[$source]['contact'] = $old;
    $importer = sourceTestImporter($store);
    $json = sourceImportJson([sourceImportDefinition()]);
    $preview = $importer->preview($source, 0, $json);
    $store->records[$source]['contact'] = new CanonicalFormRecord($old->id, $source, $old->key, 1, $old->definitionJson, 'disabled');

    expect(fn() => $importer->applyPreview($source, 0, $json, $preview['plan_digest']))->toThrow(ContractViolation::class, 'IMPORT_PREVIEW_CHANGED');
    expect($store->saveCalls)->toBe(0);
    expect($store->generations[$source])->toBe(0);
});

it('keeps active update and removal restrictions in preview', function(bool $remove): void {
    $source = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $store = new TestCanonicalCatalogueStore([$source => 0]);
    $store->records[$source]['contact'] = sourceImportRecord('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', $source, sourceImportDefinition(), 'active');
    $json = sourceImportJson([$remove ? sourceImportDefinition('other') : sourceImportDefinition('contact', 2, 'Changed')]);

    expect(fn() => sourceTestImporter($store)->preview($source, 0, $json))->toThrow(ContractViolation::class, $remove ? 'ACTIVE_FORM_REMOVAL_REQUIRES_REVIEW' : 'ACTIVE_FORM_CHANGE_REQUIRES_REVIEW');
    expect($store->saveCalls)->toBe(0);
})->with([true, false]);