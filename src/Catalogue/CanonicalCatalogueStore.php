<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use Closure;

defined('ABSPATH') || exit;

interface CanonicalCatalogueStore
{
    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public function transaction(Closure $operation): mixed;
    public function lockSource(string $sourceId): int;

    /**
     * @param list<string> $incomingKeys
     * @return array<string, CanonicalFormRecord>
     */
    public function formsForImport(string $sourceId, array $incomingKeys): array;
    public function save(CanonicalFormRecord $record): void;
    public function setGeneration(string $sourceId, int $generation): void;
}