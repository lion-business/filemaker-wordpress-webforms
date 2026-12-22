<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use FileMakerForms\Contracts\ContractViolation;
use RuntimeException;

defined('ABSPATH') || exit;

final class SourceCatalogueClearer
{
    public function __construct(private CanonicalCatalogueStore $store) 
    {}

    /** @return array{retired: int, generation: int} */
    public function clear(string $sourceId, int $expectedGeneration): array 
    {
        if (!CanonicalFormRecord::isUuid($sourceId) || $expectedGeneration < 0 || $expectedGeneration >= 9007199254740991) {
            throw new ContractViolation('SOURCE_CLEAR_ARGUMENTS_INVALID');
        }

        return $this->store->transaction(function() use($sourceId, $expectedGeneration): array {
            if ($this->store->lockSource($sourceId) !== $expectedGeneration) {
                throw new ContractViolation('SOURCE_CHANGED');
            }

            $records = $this->store->formsForImport($sourceId, []);

            if (count($records) > 100) {
                throw new RuntimeException('CATALOGUE_SOURCE_LIMIT_INVALID');
            }

            foreach ($records as $key => $record) {
                if ($record->sourceId !== $sourceId || $record->key !== $key || !$record->present) {
                    throw new RuntimeException('Invalid catalogue storage result.');
                }
            }

            foreach ($records as $record) {
                $this->store->save(new CanonicalFormRecord($record->id, $sourceId, $record->key, $record->revision, $record->definitionJson, 'disabled', false));
            }

            $this->store->setGeneration($sourceId, $expectedGeneration + 1);

            return ['retired' => count($records), 'generation' => $expectedGeneration + 1];
        });
    }
}