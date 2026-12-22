<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type Source from ScriptSourceStore
 */
final class LegacyScriptSourceAdoption
{
    public function __construct(private readonly CatalogueConnection $db, private readonly CatalogueTables $tables) 
    {}

    /**
     * @return Source
     */
    public function adopt(int $siteId, string $sourceId, int $expectedGeneration, int $expectedConnectionRevision, ScriptSourceDefinition $definition,): array 
    {
        if ($siteId < 1 || !CanonicalFormRecord::isUuid($sourceId) || $expectedGeneration < 1 || $expectedGeneration >= 9007199254740991 || $expectedConnectionRevision < 1 || $expectedConnectionRevision > 9007199254740991) {
            throw new InvalidArgumentException('LEGACY_ADOPTION_INPUT_INVALID');
        }

        $definition = ScriptSourceDefinition::fromJson($definition->toJson(), $definition->format, $definition->legacyLocale);

        if ($definition->format !== 'legacy') {
            throw new ContractViolation('LEGACY_SOURCE_FORMAT_REQUIRED');
        }

        ConnectionSchema::verify($this->db, $this->tables->prefix);

        $catalogue = new WordPressCatalogueStore($this->db, $this->tables);

        return $catalogue->transaction(function() use($catalogue, $siteId, $sourceId, $expectedGeneration, $expectedConnectionRevision, $definition): array {
            $generation = $catalogue->lockSource($sourceId);

            if ($generation !== $expectedGeneration) {
                throw new ContractViolation('SOURCE_CHANGED');
            }

            $rows = $this->db->rows($this->db->sql("SELECT format, legacy_locale, method, configuration_json, import_mapping_json FROM `{$this->tables->sources}` WHERE id = %s", $sourceId));

            if (count($rows) !== 1 || $rows[0]['format'] !== 'legacy_cache' || $rows[0]['method'] !== 'unassigned' || $rows[0]['configuration_json'] !== null || $rows[0]['import_mapping_json'] !== null) {
                throw new ContractViolation('LEGACY_SOURCE_NOT_ADOPTABLE');
            }

            if ($rows[0]['legacy_locale'] !== $definition->legacyLocale) {
                throw new ContractViolation('LEGACY_SOURCE_LOCALE_CHANGED');
            }

            $connections = ConnectionSchema::table($this->tables->prefix);
            $connection = $this->db->rows($this->db->sql("SELECT revision, connector, auth_mode FROM `{$connections}` WHERE site_id = %d AND id = %s FOR UPDATE", $siteId, $definition->connectionId));

            if (count($connection) !== 1 || (string) $connection[0]['revision'] !== (string) $expectedConnectionRevision || $connection[0]['connector'] !== 'data_api' || $connection[0]['auth_mode'] !== 'basic') {
                throw new ContractViolation('CONNECTION_CHANGED');
            }

            $mappingJson = $this->mappingJson($sourceId);
            $changed = $this->db->update($this->tables->sources, 
            [
                'format' => 'legacy',
                'method' => 'script',
                'configuration_json' => $definition->toJson(),
                'import_mapping_json' => $mappingJson,
                'generation' => $generation + 1
            ],
            [
                'id' => $sourceId,
                'generation' => $generation,
                'format' => 'legacy_cache',
                'method' => 'unassigned'
            ],
            ['%s', '%s', '%s', '%s', '%d'],
            ['%s', '%d', '%s', '%s']);

            if ($changed !== 1) {
                throw new RuntimeException('LEGACY_ADOPTION_UNCONFIRMED');
            }

            $saved = (new ScriptSourceStore($this->db, $this->tables))->find($sourceId);

            if ($saved === null) {
                throw new RuntimeException('LEGACY_ADOPTION_UNCONFIRMED');
            }

            return $saved;
        });
    }

    private function mappingJson(string $sourceId): string
    {
        $forms = $this->db->rows($this->db->sql("SELECT f.id, f.form_key, b.legacy_id, OCTET_LENGTH(b.mapping_json) AS mapping_bytes FROM `{$this->tables->forms}` f
             LEFT JOIN `{$this->tables->legacyMap}` b ON b.form_id = f.id AND b.source_id = f.source_id
             WHERE f.source_id = %s ORDER BY f.id LIMIT 201 FOR UPDATE", $sourceId));

        $bindingCount = $this->db->scalar($this->db->sql("SELECT COUNT(*) FROM `{$this->tables->legacyMap}` WHERE source_id = %s", $sourceId));

        if (count($forms) > 200 || $bindingCount !== (string) count($forms)) {
            throw new ContractViolation('LEGACY_BRIDGE_INCOMPLETE');
        }

        $remaining = StrictJsonDecoder::MAX_BYTES;
        $mappings = new stdClass();
        $externalIds = [];

        foreach ($forms as $form) {
            $id = $form['id'] ?? null;
            $key = $form['form_key'] ?? null;
            $legacyId = $form['legacy_id'] ?? null;
            $bytes = $form['mapping_bytes'] ?? null;

            if (!is_string($id) || !CanonicalFormRecord::isUuid($id) || !is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key) !== 1 || !is_string($legacyId) || !is_string($bytes)
                || !ctype_digit($bytes) || strlen($bytes) > 7 || (int) $bytes < 1 || (int) $bytes > $remaining) {
                throw new ContractViolation('LEGACY_BRIDGE_INCOMPLETE');
            }

            $raw = $this->db->scalar($this->db->sql("SELECT LEFT(CAST(mapping_json AS BINARY), %d) FROM `{$this->tables->legacyMap}` WHERE source_id = %s AND form_id = %s AND legacy_id = %s",
                $remaining + 1, $sourceId, $id, $legacyId));

            if ($raw === null || strlen($raw) !== (int) $bytes) {
                throw new ContractViolation('LEGACY_MAPPING_INVALID');
            }

            $remaining -= strlen($raw);
            $mapping = $this->mapping($raw);
            $externalId = $mapping->external_id;

            if (isset($externalIds[$externalId])) {
                throw new ContractViolation('LEGACY_SOURCE_IDENTITY_CHANGED');
            }

            $externalIds[$externalId] = true;
            $mappings->{$key} = $mapping;
        }

        $json = CanonicalDefinitionJson::encode($mappings);

        if (strlen($json) > StrictJsonDecoder::MAX_BYTES) {
            throw new ContractViolation('LEGACY_MAPPING_TOO_LARGE');
        }

        return $json;
    }

    private function mapping(string $json): stdClass
    {
        $mapping = (new StrictJsonDecoder())->decode($json);

        if (!$mapping instanceof stdClass) {
            throw new ContractViolation('LEGACY_MAPPING_INVALID');
        }

        $keys = array_keys(get_object_vars($mapping));
        sort($keys, SORT_STRING);

        if ($keys !== ['external_id', 'fields', 'legacy_form_key'] || !is_string($mapping->external_id) || preg_match('/^[1-9][0-9]{0,15}$/D', $mapping->external_id) !== 1 || (int) $mapping->external_id > 9007199254740991
            || !is_string($mapping->legacy_form_key) || !is_array($mapping->fields) || !array_is_list($mapping->fields)) {
            throw new ContractViolation('LEGACY_MAPPING_INVALID');
        }

        $fieldKeys = [];
        $legacyKeys = [];

        foreach ($mapping->fields as $field) {
            if (!$field instanceof stdClass) {
                throw new ContractViolation('LEGACY_MAPPING_INVALID');
            }

            $keys = array_keys(get_object_vars($field));
            sort($keys, SORT_STRING);

            if ($keys !== ['key', 'legacy_key'] || !is_string($field->key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $field->key) !== 1 || !is_string($field->legacy_key) || $field->legacy_key === ''
                || isset($fieldKeys[$field->key]) || isset($legacyKeys[$field->legacy_key])) {
                throw new ContractViolation('LEGACY_MAPPING_INVALID');
            }

            $fieldKeys[$field->key] = true;
            $legacyKeys[$field->legacy_key] = true;
        }

        return $mapping;
    }
}