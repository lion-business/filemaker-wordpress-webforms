<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use Closure;
use InvalidArgumentException;
use RuntimeException;

defined('ABSPATH') || exit;

final class WordPressCatalogueStore implements CanonicalCatalogueStore
{
    private ?string $lockedSource = null;
    private bool $working = false;

    public function __construct(private CatalogueConnection $db, private CatalogueTables $tables) 
    {}

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public function transaction(Closure $operation): mixed
    {
        if ($this->working) {
            throw new RuntimeException('CATALOGUE_NESTED_TRANSACTION');
        }

        CatalogueSchema::verify($this->db, $this->tables);
        $this->working = true;

        try {
            return $this->db->atomic($operation);

        } finally {
            $this->working = false;
            $this->lockedSource = null;
        }
    }

    public function createSource(string $id, string $name, ?string $legacyLocale = null): void 
    {
        if (!CanonicalFormRecord::isUuid($id) || trim($name) === '' || strlen($name) > 191 || ($legacyLocale !== null && preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D', $legacyLocale) !== 1)) {
            throw new InvalidArgumentException('Invalid source metadata.');
        }

        $this->transaction(function() use($id, $name, $legacyLocale): void {
            $t = $this->tables->sources;

            if ($legacyLocale === null) {
                $this->db->run($this->db->sql("INSERT INTO `{$t}` (id,name,format,legacy_locale,generation) VALUES (%s,%s,'canonical',NULL,0)", $id, $name));
            } else {
                $this->db->run($this->db->sql("INSERT INTO `{$t}` (id,name,format,legacy_locale,generation) VALUES (%s,%s,'legacy_cache',%s,0)", $id, $name, $legacyLocale));
            }
        });
    }

    /** @return array<string, mixed> */
    public function source(string $id): array
    {
        $rows = $this->db->rows($this->db->sql("SELECT id,name,format,legacy_locale,generation,method FROM `{$this->tables->sources}` WHERE id=%s", $id));

        if (count($rows) !== 1) {
            throw new RuntimeException('CATALOGUE_SOURCE_NOT_FOUND');
        }

        return $rows[0];
    }

    public function lockSource(string $sourceId): int
    {
        if (!$this->working || $this->lockedSource !== null) {
            throw new RuntimeException('CATALOGUE_SOURCE_LOCK_INVALID');
        }

        $rows = $this->db->rows($this->db->sql("SELECT generation FROM `{$this->tables->sources}` WHERE id=%s FOR UPDATE", $sourceId));

        if (count($rows) !== 1) {
            throw new RuntimeException('CATALOGUE_SOURCE_NOT_FOUND');
        }

        $this->lockedSource = $sourceId;

        return (int) $rows[0]['generation'];
    }

    public function formsForImport(string $sourceId, array $incomingKeys): array 
    {
        $this->assertLocked($sourceId);

        if (count($incomingKeys) > 100) {
            throw new InvalidArgumentException('Invalid bounded import keys.');
        }

        $marks = implode(',', array_fill(0, count($incomingKeys), '%s'));
        $scope = $incomingKeys === [] ? 'present=1' : "(present=1 OR form_key IN ({$marks}))";
        $rows = $this->db->rows($this->db->sql("SELECT * FROM `{$this->tables->forms}` WHERE source_id=%s AND {$scope} LIMIT 201", $sourceId, ...$incomingKeys));

        if (count($rows) > 200) {
            throw new RuntimeException('CATALOGUE_SOURCE_LIMIT_INVALID');
        }

        $records = [];

        foreach ($rows as $r) {
            $record = new CanonicalFormRecord((string) $r['id'], (string) $r['source_id'], (string) $r['form_key'], (int) $r['revision'], (string) $r['definition_json'], (string) $r['state'], (bool) $r['present']);
            $records[$record->key] = $record;
        }

        return $records;
    }

    public function save(CanonicalFormRecord $r): void
    {
        $this->assertLocked($r->sourceId);
        $t = $this->tables->forms;

        $id = $this->db->scalar($this->db->sql("SELECT id FROM `{$t}` WHERE source_id=%s AND form_key=%s", $r->sourceId, $r->key));

        if ($id === null) {
            $this->db->run($this->db->sql("INSERT INTO `{$t}` (id,source_id,form_key,revision,definition_json,state,present) VALUES (%s,%s,%s,%d,%s,%s,%d)", $r->id, $r->sourceId, $r->key, $r->revision, $r->definitionJson,
                $r->state, (int) $r->present));

        } elseif ($id === $r->id) {
            $this->db->run($this->db->sql("UPDATE `{$t}` SET revision=%d,definition_json=%s,state=%s,present=%d WHERE id=%s AND source_id=%s AND form_key=%s", $r->revision, $r->definitionJson, $r->state,
                (int) $r->present, $r->id, $r->sourceId, $r->key));
        } else {
            throw new RuntimeException('CATALOGUE_FORM_IDENTITY_CHANGED');
        }
    }

    public function setGeneration(string $sourceId, int $generation): void 
    {
        $this->assertLocked($sourceId);

        $result = $this->db->run($this->db->sql("UPDATE `{$this->tables->sources}` SET generation=%d WHERE id=%s", $generation, $sourceId));

        if ($result !== 1) {
            throw new RuntimeException('CATALOGUE_GENERATION_WRITE_FAILED');
        }
    }

    /** @return list<array<string, mixed>> */
    public function legacyRows(bool $lock = false): array
    {
        if ($lock && !$this->working) {
            throw new RuntimeException('CATALOGUE_SOURCE_LOCK_INVALID');
        }

        $t = $this->tables->legacy;
        $status = $this->db->rows($this->db->sql('SHOW TABLE STATUS WHERE Name=%s', $t));

        if (count($status) !== 1 || strtolower((string) $status[0]['Engine']) !== 'innodb') {
            throw new RuntimeException('LEGACY_CACHE_ENGINE_UNSUPPORTED');
        }

        $ids = $this->db->rows("SELECT id FROM `{$t}` ORDER BY id LIMIT 101" .($lock ? ' FOR UPDATE' : ''));

        if (count($ids) > 100) {
            throw new RuntimeException('LEGACY_CATALOGUE_TOO_LARGE');
        }

        $rows = [];
        $remaining = 1048576;

        foreach ($ids as $id) {
            $row = $this->db->rows($this->db->sql("SELECT id,filemaker_id,form_key,version, LEFT(CAST(schema_json AS BINARY),%d) AS schema_json FROM `{$t}` WHERE id=%s", $remaining + 1, (string) $id['id']));

            if (count($row) !== 1 || strlen((string) $row[0]['schema_json']) > $remaining) {
                throw new RuntimeException('LEGACY_CACHE_CHANGED_OR_TOO_LARGE');
            }

            $remaining -= strlen((string) $row[0]['schema_json']);
            $rows[] = $row[0];
        }

        return $rows;
    }

    public function bindLegacy(string $sourceId, int $legacyId, string $key, string $mappingJson): void 
    {
        $this->assertLocked($sourceId);

        $formId = $this->db->scalar($this->db->sql("SELECT id FROM `{$this->tables->forms}` WHERE source_id=%s AND form_key=%s AND present=1", $sourceId, $key));

        if ($formId === null) {
            throw new RuntimeException('LEGACY_TARGET_MISSING');
        }

        $t = $this->tables->legacyMap;
        $old = $this->db->rows($this->db->sql("SELECT source_id,form_id FROM `{$t}` WHERE legacy_id=%d", $legacyId));

        if ($old !== [] && ($old[0]['source_id'] !== $sourceId || $old[0]['form_id'] !== $formId)) {
            throw new RuntimeException('LEGACY_BRIDGE_IDENTITY_CHANGED');
        }

        if ($old === []) {
            $this->db->run($this->db->sql("INSERT INTO `{$t}` (legacy_id,form_id,source_id,mapping_json) VALUES (%d,%s,%s,%s)", $legacyId, $formId, $sourceId, $mappingJson));
        } else {
            $this->db->run($this->db->sql("UPDATE `{$t}` SET mapping_json=%s WHERE legacy_id=%d AND source_id=%s AND form_id=%s", $mappingJson, $legacyId, $sourceId, $formId));
        }
    }

    public function createManualSource(string $id, string $name): void
    {
        $name = trim($name);

        if (!CanonicalFormRecord::isUuid($id)) {
            throw new InvalidArgumentException('MANUAL_SOURCE_ID_INVALID');
        }

        if ($name === '') {
            throw new InvalidArgumentException('MANUAL_SOURCE_NAME_EMPTY');
        }

        if (strlen($name) > 764) {
            throw new InvalidArgumentException('MANUAL_SOURCE_NAME_BYTES_EXCEEDED');
        }

        if (preg_match('//u', $name) !== 1) {
            throw new InvalidArgumentException('MANUAL_SOURCE_NAME_UTF8_INVALID');
        }

        if (str_contains($name, "\0")) {
            throw new InvalidArgumentException('MANUAL_SOURCE_NAME_NUL');
        }

        $characters = preg_match_all('/./us', $name);

        if ($characters === false || $characters > 191) {
            throw new InvalidArgumentException('MANUAL_SOURCE_NAME_LENGTH_INVALID');
        }

        $this->transaction(function() use($id, $name): void {
            $this->db->run($this->db->sql("INSERT INTO `{$this->tables->sources}` (id,name,format,legacy_locale,generation,method) VALUES (%s,%s,'canonical',NULL,0,'manual')", $id, $name));
        });
    }

    /**
     * @return array{
     *     rows: list<array{id: string, name: string, generation: int}>,
     *     next: ?string
     * }
     */
    public function manualSources(?string $after = null, int $limit = 20): array 
    {
        if ($limit < 1 || $limit > 100 || ($after !== null && !CanonicalFormRecord::isUuid($after))) {
            throw new InvalidArgumentException('Invalid bounded manual source listing.');
        }

        CatalogueSchema::verify($this->db, $this->tables);

        $rows = $this->db->rows($this->db->sql("SELECT id,name,generation FROM `{$this->tables->sources}` WHERE method='manual' AND format='canonical' AND id>%s ORDER BY id LIMIT %d", $after ?? '', $limit + 1));
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $result = [];

        foreach ($rows as $row) {
            $result[] = ['id' => (string) $row['id'], 'name' => (string) $row['name'], 'generation' => (int) $row['generation']];
        }

        return ['rows' => $result, 'next' => $more ? $result[count($result) - 1]['id'] : null];
    }

    private function assertLocked(string $sourceId): void
    {
        if (!$this->working || $this->lockedSource !== $sourceId) {
            throw new RuntimeException('CATALOGUE_SOURCE_LOCK_REQUIRED');
        }
    }
}