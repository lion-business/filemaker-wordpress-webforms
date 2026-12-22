<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Support\SafeDiagnostics;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

final class ConnectionSchema
{
    public const OPTION = 'filemaker_forms_connections_schema_version';

    public static function table(string $prefix): string
    {
        if (preg_match('/^[A-Za-z0-9_]{1,36}$/D', $prefix) !== 1) {
            throw new InvalidArgumentException('CONNECTION_TABLE_PREFIX_INVALID');
        }

        return $prefix.'fm_form_connections';
    }

    /** @return array<string, string> */
    private static function columns(): array
    {
        return [
            'site_id' => 'bigint unsigned',
            'id' => 'char(36)',
            'name' => 'varchar(120)',
            'base_url' => 'varchar(2048)',
            'connector' => 'varchar(16)',
            'auth_mode' => 'varchar(16)',
            'enabled' => 'tinyint unsigned',
            'revision' => 'bigint unsigned',
            'secret_box' => 'text',
            'network_addresses' => 'varchar(1024)'
        ];
    }

    public static function install(CatalogueConnection $db, string $prefix): void
    {
        $table = self::table($prefix);
        $columns = [];

        foreach (self::columns() as $name => $type) {
            $columns[] = "`{$name}` {$type} NOT NULL".($name === 'network_addresses' ? " DEFAULT '[]'" : '');
        }

        $db->run("CREATE TABLE IF NOT EXISTS `{$table}` (".implode(',', $columns).", PRIMARY KEY (`site_id`,`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");

        if ($db->rows($db->sql("SHOW COLUMNS FROM `{$table}` WHERE Field=%s", 'network_addresses')) === []) {
            $db->run("ALTER TABLE `{$table}` ADD COLUMN network_addresses VARCHAR(1024) NOT NULL DEFAULT '[]'");
        }

        self::verify($db, $prefix);
    }

    public static function verify(CatalogueConnection $db, string $prefix): void
    {
        $table = self::table($prefix);
        $status = $db->rows($db->sql('SHOW TABLE STATUS WHERE Name=%s', $table));

        if (count($status) !== 1 || strtolower((string) $status[0]['Engine']) !== 'innodb') {
            throw new RuntimeException('CONNECTION_SCHEMA_INVALID');
        }

        $columns = $db->rows("SHOW FULL COLUMNS FROM `{$table}`");
        $expected = self::columns();

        if (count($columns) !== count($expected)) {
            throw new RuntimeException('CONNECTION_SCHEMA_INVALID');
        }

        foreach ($columns as $column) {
            $name = (string) $column['Field'];
            $type = preg_replace('/(bigint|tinyint)\([0-9]+\)/', '$1', strtolower((string) $column['Type']));

            if (!isset($expected[$name]) || $type !== $expected[$name] || $column['Null'] !== 'NO' || ($column['Collation'] !== null && $column['Collation'] !== 'utf8mb4_bin')) {
                throw new RuntimeException('CONNECTION_SCHEMA_INVALID');
            }
        }

        $indexes = $db->rows($db->sql("SHOW INDEX FROM `{$table}` WHERE Key_name=%s", 'PRIMARY'));

        usort($indexes, static fn(array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);

        if (array_column($indexes, 'Column_name') !== ['site_id', 'id']) {
            throw new RuntimeException('CONNECTION_SCHEMA_INVALID');
        }

        foreach ($indexes as $index) {
            if ((int) $index['Non_unique'] !== 0 || $index['Sub_part'] !== null) {
                throw new RuntimeException('CONNECTION_SCHEMA_INVALID');
            }
        }
    }

    public static function maybeUpgrade(): void
    {
        if (is_multisite() || !current_user_can('manage_options') || get_option(self::OPTION) === '2') {
            return;
        }

        try {
            global $wpdb;

            self::install(new CatalogueConnection(), $wpdb->prefix);
            update_option(self::OPTION, '2', false);

            if (get_option(self::OPTION) !== '2') {
                throw new RuntimeException('CONNECTION_SCHEMA_CHECKPOINT_FAILED');
            }
        } catch (Throwable) {
            (new SafeDiagnostics())->record('CONNECTION_SCHEMA_FAILED');

            add_action('admin_notices', static function (): void {
                if (current_user_can('manage_options')) {
                    echo '<div class="notice notice-error"><p>'.esc_html__('Named connection storage is unavailable. Check the installation before configuring a connection.', 'filemaker-forms').'</p></div>';
                }
            });
        }
    }
}