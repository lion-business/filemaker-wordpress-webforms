<?php
declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use Closure;
use FileMakerForms\Contracts\ContractViolation;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type Counts from SourceCatalogueImporter
 * @phpstan-import-type Change from SourceCatalogueImporter
 */
final class ManualCatalogueWorkflow
{
    private readonly SourceCatalogueImporter $importer;

    /** @param Closure(): string $newId */
    public function __construct(private WordPressCatalogueStore $store, private ManualImportReviewToken $tokens, private Closure $newId) 
    {
        $this->importer = new SourceCatalogueImporter($store, $newId);
    }

    // Internal service: the admin caller must check capability and nonce first.
    public function createSource(string $name): string
    {
        $id = ($this->newId)();
        $this->store->createManualSource($id, $name);

        return $id;
    }

    /**
     * @return array{
     *     rows: list<array{id: string, name: string, generation: int}>,
     *     next: ?string
     * }
     */
    public function sources(?string $after = null, int $limit = 20): array
    {
        return $this->store->manualSources($after, $limit);
    }

    /** @return array{counts: Counts, changes: list<Change>, token: string} */
    public function preview(string $sourceId, string $json, int $siteId, string $actorScope, int $now): array 
    {
        if (!CanonicalFormRecord::isUuid($sourceId)) {
            throw new ContractViolation('SOURCE_ID_INVALID');
        }

        $source = $this->store->source($sourceId);
        $generation = (int) $source['generation'];
        $preview = $this->importer->preview($sourceId, $generation, $json, $this->guard($sourceId));

        return [
            'counts' => $preview['counts'],
            'changes' => $preview['changes'],
            'token' => $this->tokens->issue($siteId, $actorScope, $sourceId, $generation, $json, $preview['plan_digest'], $now)
        ];
    }

    /** @return Counts */
    public function apply(string $sourceId, string $json, string $token, int $siteId, string $actorScope, int $now): array 
    {
        $review = $this->tokens->verify($token, $siteId, $actorScope, $sourceId, $json, $now);

        return $this->importer->applyPreview($sourceId, $review['generation'], $json, $review['plan'], $this->guard($sourceId));
    }

    /** @return array{id: string, name: string, generation: int} */
    public function source(string $sourceId): array
    {
        if (!CanonicalFormRecord::isUuid($sourceId)) {
            throw new ContractViolation('SOURCE_ID_INVALID');
        }

        $source = $this->store->source($sourceId);

        if (($source['method'] ?? null) !== 'manual' || $source['format'] !== 'canonical') {
            throw new ContractViolation('SOURCE_NOT_MANUAL');
        }

        return ['id' => (string) $source['id'], 'name' => (string) $source['name'], 'generation' => (int) $source['generation']];
    }

    /** @return Closure(): void */
    private function guard(string $sourceId): Closure
    {
        return function() use($sourceId): void {
            $source = $this->store->source($sourceId);

            if (($source['method'] ?? null) !== 'manual' || $source['format'] !== 'canonical') {
                throw new ContractViolation('SOURCE_NOT_MANUAL');
            }
        };
    }
}