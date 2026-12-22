<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Connections\OdbcSettings;
use FileMakerForms\Contracts\ContractViolation;
use RuntimeException;
use stdClass;

defined('ABSPATH') || exit;

final class DataApiFormTargetStore
{
    public function __construct(private readonly CatalogueConnection $db, private readonly CatalogueTables $tables) 
    {}

    public function table(): string
    {
        return $this->tables->prefix.'fm_form_targets';
    }

    public function install(): void
    {
        $table = $this->table();

        $this->db->run("CREATE TABLE IF NOT EXISTS `{$table}` (site_id BIGINT UNSIGNED NOT NULL, form_id CHAR(36) NOT NULL, revision BIGINT UNSIGNED NOT NULL, configuration_json MEDIUMTEXT NOT NULL, PRIMARY KEY (site_id, form_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    }

    /** @return array{revision: int, target: DataApiFormTarget}|null */
    public function find(int $siteId, string $formId): ?array
    {
        $this->assertIdentity($siteId, $formId);
        $table = $this->table();
        $rows = $this->db->rows($this->db->sql("SELECT revision, configuration_json FROM `{$table}` WHERE site_id=%d AND form_id=%s", $siteId, $formId));

        if ($rows === []) {
            return null;
        }

        $configuration = json_decode((string) $rows[0]['configuration_json'], false, 32, JSON_THROW_ON_ERROR);

        if (!$configuration instanceof stdClass || !is_string($configuration->connectionId ?? null) || !is_string($configuration->database ?? null) || !is_string($configuration->layout ?? null)
            || !is_string($configuration->mode ?? null) || !($configuration->mapping ?? null) instanceof stdClass || !is_string($configuration->script ?? null) || !is_string($configuration->scriptParameter ?? null)) {
            throw new RuntimeException('TARGET_CONFIGURATION_INVALID');
        }

        $scriptPayload = $configuration->scriptPayload ?? 'manual';

        if (!is_string($scriptPayload)) {
            throw new RuntimeException('TARGET_CONFIGURATION_INVALID');
        }

        $mapping = [];

        foreach (get_object_vars($configuration->mapping) as $key => $value) {
            if (!is_string($value)) {
                throw new RuntimeException('TARGET_CONFIGURATION_INVALID');
            }

            $mapping[$key] = $value;
        }

        return ['revision' => (int) $rows[0]['revision'], 'target' => new DataApiFormTarget($configuration->connectionId, $configuration->database, $configuration->layout, $configuration->mode, $mapping, 
            $configuration->script, $configuration->scriptParameter, $scriptPayload,)];
    }

    public function save(int $siteId, string $formId, int $expectedFormRevision, int $expectedTargetRevision, int $expectedConnectionRevision, DataApiFormTarget $target): int {
        $this->assertIdentity($siteId, $formId);

        if ($expectedFormRevision < 1 || $expectedConnectionRevision < 1 || $expectedTargetRevision < 0 || $expectedTargetRevision >= 9007199254740991) {
            throw new ContractViolation('TARGET_REVISION_INVALID');
        }

        return $this->db->atomic(function() use($siteId, $formId, $expectedFormRevision, $expectedTargetRevision, $expectedConnectionRevision, $target): int {
            $forms = $this->tables->forms;
            $formRows = $this->db->rows($this->db->sql("SELECT revision, definition_json FROM `{$forms}` WHERE id=%s AND present=1 FOR UPDATE", $formId));

            if (count($formRows) !== 1 || (int) $formRows[0]['revision'] !== $expectedFormRevision) {
                throw new ContractViolation('TARGET_FORM_CHANGED');
            }

            $definition = json_decode((string) $formRows[0]['definition_json'], false, 32, JSON_THROW_ON_ERROR);

            if (!$definition instanceof stdClass || !is_array($definition->fields ?? null)) {
                throw new RuntimeException('TARGET_FORM_INVALID');
            }

            $keys = [];

            foreach ($definition->fields as $field) {
                if (!$field instanceof stdClass || !is_string($field->key ?? null)) {
                    throw new RuntimeException('TARGET_FORM_INVALID');
                }

                $keys[] = $field->key;
            }

            $target->assertMatches($keys);

            $connections = ConnectionSchema::table($this->tables->prefix);
            $connectionRows = $this->db->rows($this->db->sql("SELECT revision,connector,base_url FROM `{$connections}` WHERE site_id=%d AND id=%s AND connector IN ('data_api','odata','odbc') AND auth_mode='basic' 
                AND enabled=1 AND secret_box<>'' FOR UPDATE", $siteId, $target->connectionId));

            if (count($connectionRows) !== 1 || (int) $connectionRows[0]['revision'] !== $expectedConnectionRevision) {
                throw new ContractViolation('TARGET_CONNECTION_CHANGED');
            }

            $target->assertForConnector((string) $connectionRows[0]['connector']);

            if ($connectionRows[0]['connector'] === 'odbc') {
                OdbcSettings::fromJson((string) $connectionRows[0]['base_url'])->assertDatabase($target->database);
            }

            $table = $this->table();
            $current = $this->db->rows($this->db->sql("SELECT revision FROM `{$table}` WHERE site_id=%d AND form_id=%s FOR UPDATE", $siteId, $formId));
            $revision = $current === [] ? 0 : (int) $current[0]['revision'];

            if ($revision !== $expectedTargetRevision) {
                throw new ContractViolation('TARGET_CHANGED');
            }

            $next = $revision + 1;
            $configuration = json_encode(['connectionId' => $target->connectionId, 'database' => $target->database, 'layout' => $target->layout, 'mode' => $target->mode, 'mapping' => (object) $target->mapping,
                'script' => $target->script, 'scriptParameter' => $target->scriptParameter, 'scriptPayload' => $target->scriptPayload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if ($current === []) {
                $result = $this->db->insert($table, ['site_id' => $siteId, 'form_id' => $formId, 'revision' => $next, 'configuration_json' => $configuration], ['%d', '%s', '%d', '%s']);
            } else {
                $result = $this->db->update($table, ['revision' => $next, 'configuration_json' => $configuration], ['site_id' => $siteId, 'form_id' => $formId, 'revision' => $revision], ['%d', '%s'], ['%d', '%s', '%d']);
            }

            if ($result !== 1) {
                throw new RuntimeException('TARGET_SAVE_FAILED');
            }

            return $next;
        });
    }

    private function assertIdentity(int $siteId, string $formId): void
    {
        if ($siteId < 1 || !CanonicalFormRecord::isUuid($formId)) {
            throw new ContractViolation('TARGET_IDENTITY_INVALID');
        }
    }
}