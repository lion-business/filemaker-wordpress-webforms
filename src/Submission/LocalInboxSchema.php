<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CatalogueConnection;
use RuntimeException;

defined('ABSPATH') || exit;

final class LocalInboxSchema
{
    public static function table(SubmissionTables $tables): string
    {
        return $tables->prefix.'fm_form_inbox';
    }

    /** @return array<string, string> */
    private static function columns(): array
    {
        return [
            'site_id' => 'bigint unsigned',
            'request_id' => 'char(36)',
            'binding_digest' => 'char(64)',
            'payload_json' => 'mediumtext',
            'state' => 'varchar(12)',
            'received_at' => 'bigint unsigned',
            'expires_at' => 'bigint unsigned',
            'purge_after' => 'bigint unsigned',
        ];
    }

    public static function install(CatalogueConnection $db, SubmissionTables $tables): void 
    {
        $table = self::table($tables);
        $columns = [];

        foreach (self::columns() as $name => $type) {
            $columns[] = "`{$name}` {$type} NOT NULL";
        }

        $db->run("CREATE TABLE IF NOT EXISTS `{$table}` (".implode(',', $columns).", PRIMARY KEY (`site_id`,`request_id`), 
            KEY `retention` (`state`,`expires_at`,`site_id`,`request_id`), 
            KEY `purge` (`state`,`purge_after`,`site_id`,`request_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");

        self::verify($db, $tables);
    }

    public static function verify(CatalogueConnection $db, SubmissionTables $tables): void 
    {
        $table = self::table($tables);
        $status = $db->rows($db->sql('SHOW TABLE STATUS WHERE Name=%s', $table));

        if (count($status) !== 1 || strtolower((string) $status[0]['Engine']) !== 'innodb') {
            throw new RuntimeException('INBOX_SCHEMA_ENGINE_INVALID');
        }

        $expected = self::columns();
        $columns = $db->rows("SHOW FULL COLUMNS FROM `{$table}`");

        if (count($columns) !== count($expected)) {
            throw new RuntimeException('INBOX_SCHEMA_COLUMNS_INVALID');
        }

        foreach ($columns as $column) {
            $name = (string) $column['Field'];
            $type = preg_replace('/(bigint|int)\([0-9]+\)/', '$1', strtolower((string) $column['Type']));

            if (!isset($expected[$name]) || $type !== $expected[$name] || $column['Null'] !== 'NO' || ($column['Collation'] !== null && $column['Collation'] !== 'utf8mb4_bin')) {
                throw new RuntimeException('INBOX_SCHEMA_COLUMNS_INVALID');
            }
        }

        foreach (['PRIMARY' => ['site_id', 'request_id'], 'retention' => ['state', 'expires_at', 'site_id', 'request_id'], 'purge' => ['state', 'purge_after', 'site_id', 'request_id']] as $name => $keys) {
            $index = $db->rows($db->sql("SHOW INDEX FROM `{$table}` WHERE Key_name=%s", $name));

            usort($index, static fn(array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);

            $nonUnique = $name === 'PRIMARY' ? 0 : 1;

            if (array_column($index, 'Column_name') !== $keys || array_filter($index, static fn(array $row): bool => (int) $row['Non_unique'] !== $nonUnique || $row['Sub_part'] !== null) !== []) {
                throw new RuntimeException('INBOX_SCHEMA_INDEX_INVALID');
            }
        }
    }
}