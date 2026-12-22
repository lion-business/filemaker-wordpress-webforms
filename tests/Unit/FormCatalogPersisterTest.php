<?php

declare(strict_types=1);

use FileMakerForms\Sync\Contracts\FormStoreContract;
use FileMakerForms\Sync\FormCatalogPersister;

it('commits a complete valid catalog', function (): void {
    $store = makeFormStore();
    $persister = new FormCatalogPersister($store);
    
    $persister->persist([
        ['filemaker_id' => 76],
        ['filemaker_id' => 77]
    ]);
    
    expect($store->events)->toBe([
        'begin',
        'upsert:76',
        'upsert:77',
        'delete-stale',
        'commit'
    ]);
    expect($store->deletedExcept)->toBe([
        76,
        77
    ]);
});

it('rolls back when an upsert fails', function (): void {
    $store = makeFormStore(77);
    $persister = new FormCatalogPersister($store);
    
    expect(fn () => $persister->persist([
        ['filemaker_id' => 76],
        ['filemaker_id' => 77],
        ['filemaker_id' => 78]
    ]))->toThrow(RuntimeException::class, 'Simulated database failure.');
    expect($store->events)->toBe([
        'begin',
        'upsert:76',
        'upsert:77',
        'rollback'
    ]);
});

it('does not delete stale forms when persistence fails', function (): void {
    $store = makeFormStore(77);
    $persister = new FormCatalogPersister($store);
    
    try {
        $persister->persist([
            ['filemaker_id' => 76],
            ['filemaker_id' => 77]
        ]);
    } catch (RuntimeException) {
        // Expected.
    }

    expect($store->events)->not->toContain('delete-stale');
});

it('rolls back when stale deletion fails', function (): void {
    $store = new class implements FormStoreContract {
        public array $events = [];
        
        public function beginTransaction(): void
        {
            $this->events[] = 'begin';
        }
        
        public function upsert(array $form): string
        {
            $this->events[] = 'upsert';

            return 'added';
        }
        
        public function deleteExceptFileMakerIds(array $fileMakerIds): int 
        {
            $this->events[] = 'delete-stale';
            
            throw new RuntimeException('Delete failure.');
        }
        
        public function commitTransaction(): void
        {
            $this->events[] = 'commit';
        }
        
        public function rollbackTransaction(): void
        {
            $this->events[] = 'rollback';
        }
    };
    
    $persister = new FormCatalogPersister($store);
    expect(fn () => $persister->persist([
        ['filemaker_id' => 76]
    ]))->toThrow(RuntimeException::class, 'Delete failure.');
    
    expect($store->events)->toBe([
        'begin',
        'upsert',
        'delete-stale',
        'rollback'
    ]);
});

it('does not perform stale deletion for an empty catalog', function (): void {
    $store = makeFormStore();
    $persister = new FormCatalogPersister($store);
    $persister->persist([]);
    
    expect($store->events)->toBe([
        'begin',
        'commit'
    ]);
});

it('reports committed additions updates deletions and unchanged forms', function (): void {
    $store = new class implements FormStoreContract {
        public bool $committed = false;
        public function beginTransaction(): void {}

        public function upsert(array $form): string
        {
            return match ($form['filemaker_id']) {
                76 => 'added',
                77 => 'updated',
                78 => 'unchanged'
            };
        }

        public function deleteExceptFileMakerIds(array $fileMakerIds): int
        {
            expect($fileMakerIds)->toBe([76, 77, 78]);

            return 2;
        }

        public function commitTransaction(): void
        {
            $this->committed = true;
        }

        public function rollbackTransaction(): void {}
    };

    $result = (new FormCatalogPersister($store))->persist([
        ['filemaker_id' => 76],
        ['filemaker_id' => 77],
        ['filemaker_id' => 78]
    ]);

    expect($store->committed)->toBeTrue();
    expect($result->added)->toBe(1);
    expect($result->updated)->toBe(1);
    expect($result->deleted)->toBe(2);
    expect($result->unchanged)->toBe(1);
    expect($result->total())->toBe(3);
});