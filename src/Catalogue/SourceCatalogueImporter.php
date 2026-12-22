<?php
declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use Closure;
use FileMakerForms\Contracts\CanonicalCatalogueValidator;
use FileMakerForms\Contracts\ContractViolation;
use RuntimeException;
use stdClass;

defined('ABSPATH') || exit;

/**
 * @phpstan-type Counts array{added: int, updated: int, unchanged: int, retired: int, restored: int, generation: int}
 * @phpstan-type Change array{key: string, action: string, from: ?int, to: ?int}
 * @phpstan-type Preview array{counts: Counts, changes: list<Change>, plan_digest: string}
 */
final class SourceCatalogueImporter
{
    /** @param Closure(): string $newId */
    public function __construct(private CanonicalCatalogueStore $store, private Closure $newId) 
    {}

    /**
     * @param (Closure(): void)|null $beforeCommit
     * @return Counts
     */
    public function import(string $sourceId, int $expectedGeneration, string $json, ?Closure $beforeCommit = null): array 
    {
        return $this->execute($sourceId, $expectedGeneration, $json, false, null, null, $beforeCommit)['counts'];
    }

    /**
     * @param (Closure(): void)|null $guard
     * @return Preview
     */
    public function preview(string $sourceId, int $expectedGeneration, string $json, ?Closure $guard = null): array 
    {
        return $this->execute($sourceId, $expectedGeneration, $json, true, null, $guard);
    }

    /**
     * @param (Closure(): void)|null $guard
     * @param (Closure(): void)|null $beforeCommit
     * @return Counts
     */
    public function applyPreview(string $sourceId, int $expectedGeneration, string $json, string $planDigest, ?Closure $guard = null, ?Closure $beforeCommit = null): array 
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $planDigest) !== 1) {
            throw new ContractViolation('IMPORT_PREVIEW_INVALID');
        }

        return $this->execute($sourceId, $expectedGeneration, $json, false, $planDigest, $guard, $beforeCommit)['counts'];
    }

    /**
     * @param Closure(): void $guard
     * @return Counts
     */
    public function syncReturnedForms(string $sourceId, int $expectedGeneration, string $json, Closure $guard): array 
    {
        return $this->execute($sourceId, $expectedGeneration, $json, false, null, $guard, null, true)['counts'];
    }

    /**
     * @param (Closure(): void)|null $guard
     * @param (Closure(): void)|null $beforeCommit
     * @return Preview
     */
    private function execute(string $sourceId, int $expectedGeneration, string $json, bool $preview, ?string $planDigest = null, ?Closure $guard = null, ?Closure $beforeCommit = null, bool $syncReturnedOnly = false): array 
    {
        if (!CanonicalFormRecord::isUuid($sourceId)) {
            throw new ContractViolation('SOURCE_ID_INVALID');
        }

        if ($expectedGeneration < 0 || $expectedGeneration >= 9007199254740991) {
            throw new ContractViolation('SOURCE_GENERATION_INVALID');
        }

        $catalogue = (new CanonicalCatalogueValidator())->validate($json, $syncReturnedOnly);
        $incoming = [];

        foreach ($catalogue->forms as $form) {
            $incoming[$form->key] = $form;
        }

        return $this->store->transaction(function() use($sourceId, $expectedGeneration, $incoming, $preview, $planDigest, $guard, $beforeCommit, $syncReturnedOnly): array {
            $generation = $this->store->lockSource($sourceId);

            if ($generation !== $expectedGeneration) {
                throw new ContractViolation('SOURCE_CHANGED');
            }

            if ($guard !== null) {
                $guard();
            }

            if ($syncReturnedOnly && $incoming === []) {
                return [
                    'counts' => ['added' => 0, 'updated' => 0, 'unchanged' => 0, 'retired' => 0, 'restored' => 0, 'generation' => $generation],
                    'changes' => [],
                    'plan_digest' => $this->fingerprint($sourceId, $generation, [], [], ['added' => 0, 'updated' => 0, 'unchanged' => 0, 'retired' => 0, 'restored' => 0, 'generation' => $generation])
                ];
            }

            $existing = $this->store->formsForImport($sourceId, array_keys($incoming));
            $ids = [];

            if (count($existing) > 200) {
                throw new RuntimeException('Invalid catalogue storage result.');
            }

            foreach ($existing as $key => $record) {
                if ($record->sourceId !== $sourceId || $record->key !== $key || (!$record->present && !isset($incoming[$key])) || isset($ids[$record->id])) {
                    throw new RuntimeException('Invalid catalogue storage result.');
                }

                $ids[$record->id] = true;
            }

            $counts = ['added' => 0, 'updated' => 0, 'unchanged' => 0, 'retired' => 0, 'restored' => 0, 'generation' => $generation + 1];
            $writes = [];
            $changes = [];

            foreach ($incoming as $key => $definition) {
                $encoded = CanonicalDefinitionJson::encode($definition);
                $old = $existing[$key] ?? null;

                if ($old === null) {
                    if (!$preview) {
                        $id = ($this->newId)();

                        if (!CanonicalFormRecord::isUuid($id) || isset($ids[$id])) {
                            throw new RuntimeException('Invalid generated form identity.');
                        }

                        $ids[$id] = true;
                        $writes[] = new CanonicalFormRecord($id, $sourceId, $key, $definition->revision, $encoded);
                    }

                    $counts['added']++;
                    $changes[] = ['key' => $key, 'action' => 'added', 'from' => null, 'to' => $definition->revision];

                    continue;
                }

                $previous = json_decode($old->definitionJson, false, 64, JSON_THROW_ON_ERROR);

                if (!$previous instanceof stdClass || ($previous->key ?? null) !== $old->key || ($previous->revision ?? null) !== $old->revision) {
                    throw new RuntimeException('Invalid stored form definition.');
                }

                $changed = CanonicalDefinitionJson::encode($previous) !== $encoded;

                if ($definition->revision < $old->revision) {
                    throw new ContractViolation('FORM_REVISION_ROLLBACK');
                }

                if ($changed && $definition->revision === $old->revision) {
                    throw new ContractViolation('FORM_REVISION_REQUIRED');
                }

                if (!$syncReturnedOnly && $changed && $old->state === 'active') {
                    throw new ContractViolation('ACTIVE_FORM_CHANGE_REQUIRES_REVIEW');
                }

                if (!$old->present) {
                    $counts['restored']++;
                } elseif ($changed) {
                    $counts['updated']++;
                } else {
                    $counts['unchanged']++;
                }

                $changes[] = ['key' => $key, 'action' => !$old->present ? 'restored' : ($changed ? 'updated' : 'unchanged'), 'from' => $old->revision, 'to' => $definition->revision];

                if ($changed || !$old->present) {
                    $writes[] = new CanonicalFormRecord($old->id, $sourceId, $key, $definition->revision, $encoded, $old->state);
                }
            }

            foreach ($existing as $key => $old) {
                if (!$syncReturnedOnly && $old->present && !isset($incoming[$key])) {
                    if ($old->state === 'active') {
                        throw new ContractViolation('ACTIVE_FORM_REMOVAL_REQUIRES_REVIEW');
                    }

                    $writes[] = new CanonicalFormRecord($old->id, $sourceId, $key, $old->revision, $old->definitionJson, $old->state, false);
                    $counts['retired']++;
                    $changes[] = ['key' => $key, 'action' => 'retired', 'from' => $old->revision, 'to' => null];
                }
            }

            $digest = $this->fingerprint($sourceId, $generation, $incoming, $existing, $counts);

            if ($planDigest !== null && !hash_equals($digest, $planDigest)) {
                throw new ContractViolation('IMPORT_PREVIEW_CHANGED');
            }

            if (!$preview) {
                foreach ($writes as $record) {
                    $this->store->save($record);
                }
            
                if ($beforeCommit !== null) {
                    $beforeCommit();
                }
            
                if (!$syncReturnedOnly || $writes !== []) {
                    $this->store->setGeneration($sourceId, $counts['generation']);
                } else {
                    $counts['generation'] = $generation;
                }
            }

            return ['counts' => $counts, 'changes' => $changes, 'plan_digest' => $digest];
        });
    }

    /**
     * @param array<string, stdClass> $incoming
     * @param array<string, CanonicalFormRecord> $existing
     * @param Counts $counts
     */
    private function fingerprint(string $sourceId, int $generation, array $incoming, array $existing, array $counts): string 
    {
        ksort($incoming, SORT_STRING);
        ksort($existing, SORT_STRING);

        $before = [];
        $after = [];

        foreach ($existing as $record) {
            $before[] = [$record->id, $record->sourceId, $record->key, $record->revision, $record->definitionJson, $record->state, $record->present];
        }

        foreach ($incoming as $form) {
            $after[] = CanonicalDefinitionJson::encode($form);
        }

        return hash('sha256', json_encode([$sourceId, $generation, $before, $after, $counts], JSON_THROW_ON_ERROR));
    }
}