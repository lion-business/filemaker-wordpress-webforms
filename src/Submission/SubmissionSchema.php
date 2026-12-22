<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CatalogueConnection;
use RuntimeException;

defined('ABSPATH') || exit;

final class SubmissionSchema
{
    /** @return array<string, array<string, string>> */
    private static function columns(SubmissionTables $t, bool $legacy = false): array 
    {
        $columns = [
            $t->limits => [
                'bucket' => 'char(64)',
                'window_start' => 'bigint unsigned',
                'attempts' => 'int unsigned',
                'expires_at' => 'bigint unsigned'
            ],
            $t->requests => [
                'site_id' => 'bigint unsigned',
                'request_id' => 'char(36)',
                'form_id' => 'char(36)',
                'form_revision' => 'bigint unsigned',
                'binding_digest' => 'char(64)',
                'owner_digest' => 'char(64)',
                'destination_id' => 'char(36)',
                'destination_revision' => 'bigint unsigned',
                'state' => 'varchar(12)',
                'created_at' => 'bigint unsigned',
                'expires_at' => 'bigint unsigned'
            ]
        ];

        if (!$legacy) {
            $columns[$t->requests]['result_code'] = 'varchar(64)';
            $columns[$t->requests]['confirmation'] = 'varchar(24)';
        }

        return $columns;
    }

    public static function install(CatalogueConnection $db, SubmissionTables $t): void 
    {
        foreach (self::columns($t) as $table => $columns) {
            $sql = [];

            foreach ($columns as $name => $type) {
                $default = in_array($name, ['result_code', 'confirmation'], true) ? " DEFAULT ''" : '';
                $sql[] = "`{$name}` {$type} NOT NULL".$default;
            }

            $primary = $table === $t->limits ? 'bucket,window_start' : 'site_id,request_id';

            $sql[] = "PRIMARY KEY ({$primary})";
            $sql[] = 'KEY expiry (expires_at)';

            $db->run("CREATE TABLE IF NOT EXISTS `{$table}` (".implode(',', $sql).") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
        }

        $names = array_column($db->rows("SHOW FULL COLUMNS FROM `{$t->requests}`"), 'Field');

        if (!in_array('result_code', $names, true) && !in_array('confirmation', $names, true)) {
            self::verify($db, $t, true);

            $db->run("ALTER TABLE `{$t->requests}` ADD result_code VARCHAR(64) NOT NULL DEFAULT '', ADD confirmation VARCHAR(24) NOT NULL DEFAULT ''");
        }

        self::verify($db, $t);

        $index = $db->rows($db->sql("SHOW INDEX FROM `{$t->requests}` WHERE Key_name=%s", 'cleanup'));

        if ($index === []) {
            $db->run("ALTER TABLE `{$t->requests}` ADD KEY cleanup (state,expires_at)");
        }

        self::verifyCleanupIndex($db, $t);
    }

    public static function verify(CatalogueConnection $db, SubmissionTables $t, bool $legacy = false): void 
    {
        foreach (self::columns($t, $legacy) as $table => $expected) {
            $status = $db->rows($db->sql('SHOW TABLE STATUS WHERE Name=%s', $table));

            if (count($status) !== 1 || strtolower((string) $status[0]['Engine']) !== 'innodb') {
                throw new RuntimeException('SUBMISSION_SCHEMA_ENGINE_INVALID');
            }

            $columns = $db->rows("SHOW FULL COLUMNS FROM `{$table}`");

            if (count($columns) !== count($expected)) {
                throw new RuntimeException('SUBMISSION_SCHEMA_COLUMNS_INVALID');
            }

            foreach ($columns as $column) {
                $name = (string) $column['Field'];
                $type = preg_replace('/(bigint|int)\([0-9]+\)/', '$1', strtolower((string) $column['Type']));

                if (!isset($expected[$name]) || $type !== $expected[$name] || $column['Null'] !== 'NO' || ($column['Collation'] !== null && $column['Collation'] !== 'utf8mb4_bin')) {
                    throw new RuntimeException('SUBMISSION_SCHEMA_COLUMNS_INVALID');
                }
            }

            $indexes = $db->rows($db->sql("SHOW INDEX FROM `{$table}` WHERE Key_name=%s", 'PRIMARY'));

            usort($indexes, static fn(array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);

            $keys = $table === $t->limits ? ['bucket', 'window_start'] : ['site_id', 'request_id'];

            if (array_column($indexes, 'Column_name') !== $keys || array_filter($indexes, static fn(array $r): bool => (int) $r['Non_unique'] !== 0 || $r['Sub_part'] !== null) !== []) {
                throw new RuntimeException('SUBMISSION_SCHEMA_INDEX_INVALID');
            }
        }
    }

    public static function verifyCleanupIndex(CatalogueConnection $db, SubmissionTables $t): void 
    {
        $index = $db->rows($db->sql("SHOW INDEX FROM `{$t->requests}` WHERE Key_name=%s", 'cleanup'));

        usort($index, static fn(array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);

        if (array_column($index, 'Column_name') !== ['state', 'expires_at'] || array_filter($index, static fn(array $r): bool => (int) $r['Non_unique'] !== 1 || $r['Sub_part'] !== null) !== []) {
            throw new RuntimeException('SUBMISSION_CLEANUP_INDEX_INVALID');
        }
    }
}