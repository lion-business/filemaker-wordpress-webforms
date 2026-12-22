<?php

namespace FileMakerForms\Database;


defined('ABSPATH') || exit;

class FormsTable
{
    private const DB_VERSION = '1';
    private const DB_VERSION_OPTION = 'filemaker_forms_db_version';

    public static function name(): string
    {
        global $wpdb;

        return "{$wpdb->prefix}fm_forms";
    }

    public static function create(): void
    {
        global $wpdb;

        $table = self::name();
        $charsetCollate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                filemaker_id BIGINT UNSIGNED NOT NULL,
                form_key VARCHAR(191) NOT NULL,
                name VARCHAR(255) NOT NULL,
                version BIGINT UNSIGNED NOT NULL DEFAULT 1,
                schema_version INT UNSIGNED NOT NULL DEFAULT 1,
                schema_json LONGTEXT NOT NULL,
                synced_at DATETIME NOT NULL,

                PRIMARY KEY (id),
                UNIQUE KEY filemaker_id (filemaker_id),
                UNIQUE KEY form_key (form_key)
            ) {$charsetCollate};";

        require_once ABSPATH.'wp-admin/includes/upgrade.php';

        dbDelta($sql);
        
        update_option(self::DB_VERSION_OPTION, self::DB_VERSION, false);
    }

    public static function maybeUpgrade(): void
    {
        $installedVersion = (string) get_option(self::DB_VERSION_OPTION, '');

        if ($installedVersion !== self::DB_VERSION) {
            self::create();
        }
    }
}