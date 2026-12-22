<?php

declare(strict_types=1);

use FileMakerForms\Sync\Contracts\FormCatalogSourceContract;
use FileMakerForms\Sync\FormCatalogPersister;
use FileMakerForms\Sync\FormSynchronizer;

it('synchronizes a complete FileMaker catalog', function (): void {
    $source = fakeCatalogSource([
        'forms' => [
            rawSynchronizedForm(76, 'Analyse de budget', '100000 ADBG'),
            rawSynchronizedForm(77, 'Contact', 'Contact')
        ]
    ]);
    
    $store = recordingFormStore();
    $synchronizer = new FormSynchronizer($source, new FormCatalogPersister($store));
    $result = $synchronizer->sync();
    
    expect($result->total())->toBe(2);
    expect($result->added)->toBe(2);
    expect($store->events)->toBe([
        'begin',
        'upsert',
        'upsert',
        'delete-stale',
        'commit'
    ]);
    expect($store->keptIds)->toBe([
        76,
        77
    ]);
});

it('normalizes a single FileMaker form response', function (): void {
    $source = fakeCatalogSource(rawSynchronizedForm(76, 'Analyse de budget', '100000 ADBG'));
    $store = recordingFormStore();
    $synchronizer = new FormSynchronizer($source, new FormCatalogPersister($store));
    
    expect($synchronizer->sync()->total())->toBe(1);
    expect($store->savedForms)->toHaveCount(1);
    expect($store->savedForms[0]['filemaker_id'])->toBe(76);
    expect($store->savedForms[0]['inputs'][0]['key'])->toBe('399');
});

it('validates the whole catalog before starting persistence', function (): void {
    $source = fakeCatalogSource([
        'forms' => [
            rawSynchronizedForm(76, 'Valid', 'Valid'),
            [
                'filemaker_id' => 77,
                'form_key' => '',
                'name' => 'Broken',
                'version' => 1,
                'schema_version' => 1,
                'inputs' => []
            ]
        ]
    ]);
    
    $store = recordingFormStore();
    $synchronizer = new FormSynchronizer($source, new FormCatalogPersister($store));
    
    expect(fn () => $synchronizer->sync())->toThrow(RuntimeException::class);
    expect($store->events)->toBe([]);
});

it('rejects duplicate forms before persistence starts', function (): void {
    $source = fakeCatalogSource([
        'forms' => [
            rawSynchronizedForm(76, 'Form A', 'Form A'),
            rawSynchronizedForm(76, 'Form B', 'Form B')
        ]
    ]);
    
    $store = recordingFormStore();
    $synchronizer = new FormSynchronizer($source, new FormCatalogPersister($store));
    
    expect(fn () => $synchronizer->sync())->toThrow(RuntimeException::class, 'Duplicate FileMaker form ID received: 76.');
    expect($store->events)->toBe([]);
});

it('rejects an empty FileMaker catalog without touching storage', function (): void {
    $source = fakeCatalogSource(['forms' => []]);
    $store = recordingFormStore();
    $synchronizer = new FormSynchronizer($source, new FormCatalogPersister($store));
    
    expect(fn () => $synchronizer->sync())->toThrow(RuntimeException::class, 'FileMaker returned an empty forms catalog.');
    expect($store->events)->toBe([]);
});

it('does not touch storage when the FileMaker source fails', function (): void {
    $source = new class implements FormCatalogSourceContract {
        public function fetch(): array
        {
            throw new RuntimeException('Simulated FileMaker failure.');
        }
    };
    
    $store = recordingFormStore();
    $synchronizer = new FormSynchronizer($source, new FormCatalogPersister($store));
    
    expect(fn () => $synchronizer->sync())->toThrow(RuntimeException::class, 'Simulated FileMaker failure.');
});

it('rejects an unsuccessful response even when it contains valid forms', function (): void {
    $source = fakeCatalogSource([
        'success' => false,
        'forms' => [rawSynchronizedForm(76, 'Contact', 'Contact')]
    ]);

    $store = recordingFormStore();
    $synchronizer = new FormSynchronizer($source, new FormCatalogPersister($store));

    expect(fn () => $synchronizer->sync())->toThrow(RuntimeException::class, 'FileMaker reported an unsuccessful forms response.',);
    expect($store->events)->toBe([]);
    expect($store->savedForms)->toBe([]);
});