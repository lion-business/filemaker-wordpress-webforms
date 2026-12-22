<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Contracts\ContractViolation;
use InvalidArgumentException;
use RuntimeException;

defined('ABSPATH') || exit;

/**
 * @phpstan-type Source array{
 *   id: string,
 *   name: string,
 *   generation: int,
 *   definition: ScriptSourceDefinition
 * }
 */
final class ScriptSourceStore
{
    private WordPressCatalogueStore $catalogue;
    private const COLUMNS = 'id,name,format,legacy_locale,generation,method, LEFT(CAST(configuration_json AS BINARY),16385) AS configuration_json';

    public function __construct(private readonly CatalogueConnection $db, private readonly CatalogueTables $tables) 
    {
        $this->catalogue = new WordPressCatalogueStore($db, $tables);
    }

    /** @return Source|null */
    public function find(string $id): ?array
    {
        $this->identity($id);
        CatalogueSchema::verify($this->db, $this->tables);

        $rows = $this->db->rows($this->db->sql("SELECT ".self::COLUMNS." FROM `{$this->tables->sources}` WHERE id=%s AND method='script'", $id));

        return $rows === [] ? null : $this->project($rows[0]);
    }

    /** @return array{items: list<Source>, next: ?string} */
    public function page(?string $after = null): array
    {
        if ($after !== null) {
            $this->identity($after);
        }

        CatalogueSchema::verify($this->db, $this->tables);

        $rows = $this->db->rows($this->db->sql("SELECT ".self::COLUMNS." FROM `{$this->tables->sources}` WHERE method='script' AND id>%s ORDER BY id LIMIT 26", $after ?? ''));
        $items = [];
        $last = null;

        foreach (array_slice($rows, 0, 25) as $row) {
            $item = $this->project($row);
            $items[] = $item;
            $last = $item['id'];
        }

        return ['items' => $items, 'next' => count($rows) > 25 ? $last : null];
    }

    /** @return Source */
    public function save(int $siteId, ?string $id, int $expectedGeneration, string $name, ScriptSourceDefinition $definition): array 
    {
        if ($id !== null) {
            $this->identity($id);
        }

        $name = trim($name);
        $characters = preg_match_all('/./us', $name);

        if ($siteId < 1 || $expectedGeneration < 0 || $expectedGeneration >= 9007199254740991 || ($id === null && $expectedGeneration !== 0) || $name === '' || strlen($name) > 764
            || $characters === false || $characters > 191 || str_contains($name, "\0")) {
            throw new InvalidArgumentException('SCRIPT_SOURCE_INPUT_INVALID');
        }

        ConnectionSchema::verify($this->db, $this->tables->prefix);
        $connections = ConnectionSchema::table($this->tables->prefix);
        $json = $definition->toJson();

        return $this->catalogue->transaction(function() use($siteId, $id, $expectedGeneration, $name, $definition, $connections, $json): array {
            $sourceId = $id ?? wp_generate_uuid4();

            if ($id === null) {
                $this->identity($sourceId);

                $this->db->run($this->db->sql("INSERT INTO `{$this->tables->sources}` (id,name,format,legacy_locale,generation,method,configuration_json) VALUES (%s,%s,%s,NULLIF(%s,''),0,'script',%s)",
                    $sourceId, $name, $definition->format, $definition->legacyLocale ?? '', $json));
            }

            $generation = $this->catalogue->lockSource($sourceId);

            if ($generation !== $expectedGeneration) {
                throw new ContractViolation('SOURCE_CHANGED');
            }

            $source = $this->catalogue->source($sourceId);

            if ($source['method'] !== 'script') {
                throw new ContractViolation('SOURCE_NOT_SCRIPT');
            }

            $before = $this->find($sourceId);

            if ($before === null) {
                throw new ContractViolation('SOURCE_NOT_SCRIPT');
            }

            $previous = $before['definition'];

            if ($previous->connectionId !== $definition->connectionId || $previous->database !== $definition->database || $previous->format !== $definition->format || $previous->legacyLocale !== $definition->legacyLocale) {
                throw new ContractViolation('SCRIPT_SOURCE_NAMESPACE_CHANGED');
            }

            $connection = $this->db->rows($this->db->sql("SELECT connector FROM `{$connections}` WHERE site_id=%d AND id=%s AND connector IN ('data_api','odata') AND auth_mode='basic' FOR UPDATE",
                $siteId, $definition->connectionId));

            if (count($connection) !== 1) {
                throw new ContractViolation('CONNECTION_UNAVAILABLE');
            }

            $definition->assertForConnector((string) $connection[0]['connector']);
            $changed = $this->db->run($this->db->sql("UPDATE `{$this->tables->sources}` SET name=%s,configuration_json=%s,generation=%d WHERE id=%s AND generation=%d AND method='script'",
                $name, $json, $generation + 1, $sourceId, $generation));

            if ($changed !== 1) {
                throw new RuntimeException('SCRIPT_SOURCE_SAVE_UNCONFIRMED');
            }

            $saved = $this->find($sourceId);

            if ($saved === null) {
                throw new RuntimeException('SCRIPT_SOURCE_SAVE_UNCONFIRMED');
            }

            return $saved;
        });
    }

    private function identity(string $id): void
    {
        if (!CanonicalFormRecord::isUuid($id)) {
            throw new InvalidArgumentException('SCRIPT_SOURCE_ID_INVALID');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return Source
     */
    private function project(array $row): array
    {
        $json = $row['configuration_json'];
        $generation = (string) $row['generation'];

        if (!is_string($json) || strlen($json) > 16384 || preg_match('/^(?:0|[1-9][0-9]{0,15})$/D', $generation) !== 1 || (int) $generation > 9007199254740991) {
            throw new RuntimeException('SCRIPT_SOURCE_CONFIGURATION_INVALID');
        }

        return [
            'id' => (string) $row['id'], 
            'name' => (string) $row['name'], 
            'generation' => (int) $generation, 
            'definition' => ScriptSourceDefinition::fromJson($json, (string) $row['format'], $row['legacy_locale'] === null ? null : (string) $row['legacy_locale'])
        ];
    }
}