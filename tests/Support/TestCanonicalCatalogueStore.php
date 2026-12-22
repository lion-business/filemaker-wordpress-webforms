<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CanonicalCatalogueStore;
use FileMakerForms\Catalogue\CanonicalFormRecord;

final class TestCanonicalCatalogueStore implements CanonicalCatalogueStore
{
    public array $records = [];
    public array $events = [];
    public int $saveCalls = 0;
    public ?int $failOnSave = null;
    public bool $failOnCommit = false;
    private bool $inTransaction = false;
    private ?string $lockedSource = null;

    public function __construct(public array $generations)
    {}

    public function transaction(Closure $operation): mixed
    {
        if ($this->inTransaction) {
            throw new RuntimeException('Nested transaction rejected.');
        }

        $records = $this->records;
        $generations = $this->generations;

        $this->inTransaction = true;
        $this->events[] = 'begin';

        try {
            $result = $operation();

            if ($this->failOnCommit) {
                throw new RuntimeException('Simulated commit failure.');
            }

            $this->events[] = 'commit';

            return $result;

        } catch (Throwable $e) {
            $this->records = $records;
            $this->generations = $generations;
            $this->events[] = 'rollback';

            throw $e;

        } finally {
            $this->lockedSource = null;
            $this->inTransaction = false;
        }
    }

    public function lockSource(string $sourceId): int
    {
        if (!$this->inTransaction || !array_key_exists($sourceId, $this->generations)) {
            throw new RuntimeException('Unknown or unlocked form source.');
        }

        $this->lockedSource = $sourceId;
        $this->events[] = 'lock';

        return $this->generations[$sourceId];
    }

    public function formsForImport(string $sourceId, array $incomingKeys): array 
    {
        $this->assertLocked($sourceId);
        $this->events[] = 'read';

        return array_filter($this->records[$sourceId] ?? [], static fn(CanonicalFormRecord $record): bool => $record->present || in_array($record->key, $incomingKeys, true));
    }

    public function save(CanonicalFormRecord $record): void
    {
        $this->assertLocked($record->sourceId);
        $this->saveCalls++;
        $this->events[] = 'save';

        if ($this->saveCalls === $this->failOnSave) {
            throw new RuntimeException('Simulated write failure.');
        }

        foreach ($this->records as $sourceId => $records) {
            foreach ($records as $key => $old) {
                if ($old->id === $record->id && ($sourceId !== $record->sourceId || $key !== $record->key)) {
                    throw new RuntimeException('Duplicate stored form identity.');
                }
            }
        }

        $this->records[$record->sourceId][$record->key] = $record;
    }

    public function setGeneration(string $sourceId, int $generation): void 
    {
        $this->assertLocked($sourceId);
        $this->generations[$sourceId] = $generation;
        $this->events[] = 'generation';
    }

    private function assertLocked(string $sourceId): void
    {
        if (!$this->inTransaction || $this->lockedSource !== $sourceId) {
            throw new RuntimeException('Source lock required.');
        }
    }
}