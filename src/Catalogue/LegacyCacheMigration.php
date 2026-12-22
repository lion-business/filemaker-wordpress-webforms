<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use Closure;
use FileMakerForms\Contracts\ContractViolation;
use RuntimeException;

defined('ABSPATH') || exit;

final class LegacyCacheMigration
{
    /** @param Closure(): string $newId */
    public function __construct(private WordPressCatalogueStore $store, private Closure $newId) 
    {}

    /**
     * @return array{
     *     generation: int,
     *     digest: string,
     *     json: string,
     *     bindings: list<array{
     *         legacy_id: int,
     *         key: string,
     *         mapping: \stdClass
     *     }>
     * }
     */
    public function preview(string $sourceId, bool $lock = false): array 
    {
        $source = $this->store->source($sourceId);

        if ($source['format'] !== 'legacy_cache' || !is_string($source['legacy_locale'])) {
            throw new RuntimeException('LEGACY_SOURCE_CONFIGURATION_REQUIRED');
        }

        $plan = (new LegacyCatalogueAdapter())->convert($this->store->legacyRows($lock), $source['legacy_locale']);
        $digest = hash('sha256', $plan['json'].CanonicalDefinitionJson::encode((object) ['source_id' => $sourceId, 'locale' => $source['legacy_locale'], 'bindings' => $plan['bindings']]));

        return ['generation' => (int) $source['generation'], 'digest' => $digest, ...$plan];
    }

    /**
     * @return array{
     *     added: int, updated: int, unchanged: int,
     *     retired: int, restored: int, generation: int
     * }
     */
    public function apply(string $sourceId, int $generation, string $expectedDigest): array 
    {
        $plan = $this->preview($sourceId);

        if (!hash_equals($plan['digest'], $expectedDigest)) {
            throw new ContractViolation('LEGACY_PREVIEW_CHANGED');
        }

        $importer = new SourceCatalogueImporter($this->store, $this->newId);

        return $importer->import($sourceId, $generation, $plan['json'], function() use($sourceId, $expectedDigest): void {
            $locked = $this->preview($sourceId, true);

            if (!hash_equals($locked['digest'], $expectedDigest)) {
                throw new ContractViolation('LEGACY_PREVIEW_CHANGED');
            }

            foreach ($locked['bindings'] as $binding) {
                $this->store->bindLegacy($sourceId, $binding['legacy_id'], $binding['key'], CanonicalDefinitionJson::encode($binding['mapping']));
            }
        });
    }
}