<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CatalogueConnection;
use RuntimeException;

defined('ABSPATH') || exit;

final class LocalRoutingSchema
{
    public static function table(SubmissionTables $tables): string
    {
        return $tables->prefix.'fm_form_local_route';
    }

    /** @return array<string, string> */
    private static function columns(): array
    {
        return ['site_id' => 'bigint unsigned', 'destination_id' => 'char(36)', 'revision' => 'bigint unsigned', 'enabled' => 'tinyint unsigned'];
    }

    public static function install(CatalogueConnection $db, SubmissionTables $tables): void 
    {
        $table = self::table($tables);

        $db->run("CREATE TABLE IF NOT EXISTS `{$table}` (`site_id` BIGINT UNSIGNED NOT NULL,`destination_id` CHAR(36) NOT NULL,`revision` BIGINT UNSIGNED NOT NULL,`enabled` TINYINT UNSIGNED NOT NULL,
            PRIMARY KEY (`site_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");

        self::verify($db, $tables);
    }

    public static function verify(CatalogueConnection $db, SubmissionTables $tables): void 
    {
        $table = self::table($tables);
        $status = $db->rows($db->sql('SHOW TABLE STATUS WHERE Name=%s', $table));

        if (count($status) !== 1 || strtolower((string) $status[0]['Engine']) !== 'innodb') {
            throw new RuntimeException('LOCAL_ROUTE_SCHEMA_INVALID');
        }

        $columns = $db->rows("SHOW FULL COLUMNS FROM `{$table}`");
        $expected = self::columns();

        if (count($columns) !== count($expected)) {
            throw new RuntimeException('LOCAL_ROUTE_SCHEMA_INVALID');
        }

        foreach ($columns as $column) {
            $name = (string) $column['Field'];
            $type = preg_replace('/(bigint|tinyint)\([0-9]+\)/', '$1', strtolower((string) $column['Type']));

            if (!isset($expected[$name]) || $type !== $expected[$name] || $column['Null'] !== 'NO' || ($column['Collation'] !== null && $column['Collation'] !== 'utf8mb4_bin')) {
                throw new RuntimeException('LOCAL_ROUTE_SCHEMA_INVALID');
            }
        }

        $index = $db->rows($db->sql("SHOW INDEX FROM `{$table}` WHERE Key_name=%s", 'PRIMARY'));

        if (count($index) !== 1 || $index[0]['Column_name'] !== 'site_id' || (int) $index[0]['Non_unique'] !== 0 || $index[0]['Sub_part'] !== null) {
            throw new RuntimeException('LOCAL_ROUTE_SCHEMA_INVALID');
        }
    }
}