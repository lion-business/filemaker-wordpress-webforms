<?php
declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use RuntimeException;

defined('ABSPATH') || exit;

final class CatalogueSchema
{
    public static function install(CatalogueConnection $db, CatalogueTables $t): void
    {
        $definitions = self::definitions($t);

        foreach ($definitions as $table => $columns) {
            $db->run("CREATE TABLE IF NOT EXISTS `{$table}` ({$columns}) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
        }

        self::verify($db, $t, true, true);

        foreach (array_keys($definitions) as $table) {
            $columns = $db->rows("SHOW FULL COLUMNS FROM `{$table}`");
            $needsConversion = false;

            foreach ($columns as $column) {
                if ($column['Collation'] === 'ascii_bin') {
                    $needsConversion = true;
                    break;
                }
            }

            if ($needsConversion) {
                $db->run("ALTER TABLE `{$table}` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
            }
        }

        $names = array_column($db->rows("SHOW FULL COLUMNS FROM `{$t->sources}`"), 'Field');

        if (!in_array('method', $names, true)) {
            $db->run("ALTER TABLE `{$t->sources}` ADD method VARCHAR(12) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'unassigned'");
        }

        $names = array_column($db->rows("SHOW FULL COLUMNS FROM `{$t->sources}`"), 'Field');

        if (!in_array('configuration_json', $names, true)) {
            $db->run("ALTER TABLE `{$t->sources}` ADD configuration_json LONGTEXT NULL");
        }

        $names = array_column($db->rows("SHOW FULL COLUMNS FROM `{$t->sources}`"), 'Field');

        if (!in_array('import_mapping_json', $names, true)) {
            $db->run("ALTER TABLE `{$t->sources}` ADD import_mapping_json LONGTEXT NULL");
        }

        self::verify($db, $t);
    }

    /** @return array<string, string> */
    private static function definitions(CatalogueTables $t): array
    {
        return [
            $t->sources => "id CHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL PRIMARY KEY,
                name VARCHAR(191) NOT NULL, format VARCHAR(16) NOT NULL,
                legacy_locale VARCHAR(12) NULL,
                generation BIGINT UNSIGNED NOT NULL DEFAULT 0,
                method VARCHAR(12) NOT NULL DEFAULT 'unassigned',
                configuration_json LONGTEXT NULL,
                import_mapping_json LONGTEXT NULL",
            $t->forms => "id CHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL PRIMARY KEY,
                source_id CHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                form_key VARCHAR(64) NOT NULL, revision BIGINT UNSIGNED NOT NULL,
                definition_json LONGTEXT NOT NULL, state VARCHAR(8) NOT NULL,
                present TINYINT UNSIGNED NOT NULL,
                UNIQUE KEY source_key (source_id, form_key)",
            $t->legacyMap => "legacy_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                form_id CHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                source_id CHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                mapping_json LONGTEXT NOT NULL, UNIQUE KEY form_id (form_id)"
        ];
    }

    public static function verify(CatalogueConnection $db, CatalogueTables $t, bool $allowLegacyAscii = false, bool $allowLegacyMethod = false): void 
    {
        $required = [
            $t->sources => ['id', 'name', 'format', 'legacy_locale', 'generation'],
            $t->forms => ['id', 'source_id', 'form_key', 'revision', 'definition_json', 'state', 'present'],
            $t->legacyMap => ['legacy_id', 'form_id', 'source_id', 'mapping_json']
        ];

        if (!$allowLegacyMethod) {
            $required[$t->sources][] = 'method';
            $required[$t->sources][] = 'configuration_json';
            $required[$t->sources][] = 'import_mapping_json';
        }

        foreach ($required as $table => $names) {
            $status = $db->rows($db->sql('SHOW TABLE STATUS WHERE Name = %s', $table));

            if (count($status) !== 1 || strtolower((string) $status[0]['Engine']) !== 'innodb') {
                throw new RuntimeException('CATALOGUE_SCHEMA_ENGINE_INVALID');
            }

            $columns = $db->rows("SHOW FULL COLUMNS FROM `{$table}`");

            if (array_diff($names, array_column($columns, 'Field')) !== []) {
                throw new RuntimeException('CATALOGUE_SCHEMA_COLUMNS_INVALID');
            }

            $types = [
                'id' => 'char(36)',
                'source_id' => 'char(36)',
                'form_id' => 'char(36)',
                'name' => 'varchar(191)',
                'format' => 'varchar(16)',
                'legacy_locale' => 'varchar(12)',
                'method' => 'varchar(12)',
                'generation' => 'bigint unsigned',
                'revision' => 'bigint unsigned',
                'legacy_id' => 'bigint unsigned',
                'form_key' => 'varchar(64)',
                'definition_json' => 'longtext',
                'mapping_json' => 'longtext',
                'state' => 'varchar(8)',
                'present' => 'tinyint unsigned',
                'configuration_json' => 'longtext',
                'import_mapping_json' => 'longtext',
            ];

            foreach ($columns as $column) {
                $name = (string) $column['Field'];
                $type = preg_replace('/(bigint|tinyint)\([0-9]+\)/', '$1', strtolower((string) $column['Type']));

                if (isset($types[$name]) && ($type !== $types[$name] || $column['Null'] !== (in_array($name, ['legacy_locale', 'configuration_json', 'import_mapping_json'], true) ? 'YES' : 'NO'))) {
                    throw new RuntimeException('CATALOGUE_SCHEMA_COLUMNS_INVALID');
                }

                if ($column['Collation'] !== null && $column['Collation'] !== 'utf8mb4_bin' && !($allowLegacyAscii && $column['Collation'] === 'ascii_bin')) {
                    throw new RuntimeException('CATALOGUE_SCHEMA_COLLATION_INVALID');
                }
            }
        }

        self::index($db, $t->sources, 'PRIMARY', ['id']);
        self::index($db, $t->forms, 'PRIMARY', ['id']);
        self::index($db, $t->forms, 'source_key', ['source_id', 'form_key']);
        self::index($db, $t->legacyMap, 'PRIMARY', ['legacy_id']);
        self::index($db, $t->legacyMap, 'form_id', ['form_id']);
    }

    /** @param list<string> $columns */
    private static function index(CatalogueConnection $db, string $table, string $name, array $columns): void 
    {
        $rows = $db->rows($db->sql("SHOW INDEX FROM `{$table}` WHERE Key_name = %s", $name));

        usort($rows, static fn(array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);

        if (array_column($rows, 'Column_name') !== $columns || array_filter($rows, static fn(array $r): bool => (int) $r['Non_unique'] !== 0 || $r['Sub_part'] !== null) !== []) {
            throw new RuntimeException('CATALOGUE_SCHEMA_INDEX_INVALID');
        }
    }
}