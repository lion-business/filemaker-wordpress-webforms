<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\SourceCatalogueClearer;
use FileMakerForms\Contracts\ContractViolation;

it('clears only the chosen source and preserves identity while disabling forms', function(): void {
    $a = '11111111-1111-4111-8111-111111111111';
    $b = '22222222-2222-4222-8222-222222222222';
    
    $store = new TestCanonicalCatalogueStore([$a => 0, $b => 0]);
    $store->records[$a]['contact'] = sourceImportRecord('a0000000-0000-4000-8000-000000000001', $a, sourceImportDefinition(), 'active');

    $other = sourceImportRecord('a0000000-0000-4000-8000-000000000002', $b, sourceImportDefinition(), 'active');

    $store->records[$b]['contact'] = $other;

    expect((new SourceCatalogueClearer($store))->clear($a, 0))->toBe(['retired' => 1, 'generation' => 1]);
    expect($store->records[$a]['contact']->id)->toBe('a0000000-0000-4000-8000-000000000001');
    expect($store->records[$a]['contact']->state)->toBe('disabled');
    expect($store->records[$a]['contact']->present)->toBeFalse();
    expect($store->records[$b]['contact'])->toBe($other);
});

it('rejects a stale clear without changing records', function(): void {
    $a = '11111111-1111-4111-8111-111111111111';
    $store = new TestCanonicalCatalogueStore([$a => 1]);

    expect(fn() => (new SourceCatalogueClearer($store))->clear($a, 0))->toThrow(ContractViolation::class, 'SOURCE_CHANGED');
    expect($store->saveCalls)->toBe(0);
});