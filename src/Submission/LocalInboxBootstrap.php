<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Support\SafeDiagnostics;
use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

final class LocalInboxBootstrap
{
    public const OPTION = 'filemaker_forms_inbox_schema_version';
    public const VERSION = '3';

    public static function install(CatalogueConnection $db, SubmissionTables $tables): void 
    {
        LocalInboxSchema::install($db, $tables);
        SubmissionSchema::install($db, $tables);
        LocalRoutingSchema::install($db, $tables);

        $supported = $db->scalar("SELECT JSON_UNQUOTE(JSON_EXTRACT('{\"ok\":\"yes\"}', '$.ok'))");

        if ($supported !== 'yes') {
            throw new RuntimeException('INBOX_JSON_QUERY_UNSUPPORTED');
        }
    }

    public static function maybeUpgrade(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (get_option(self::OPTION) === self::VERSION) {
            return;
        }

        try {
            if (is_multisite()) {
                throw new RuntimeException('INBOX_MULTISITE_UNSUPPORTED');
            }

            global $wpdb;

            $db = new CatalogueConnection();

            try {
                self::install($db, new SubmissionTables($wpdb->prefix));

                $catalogue = new CatalogueTables($wpdb->prefix);

                (new DataApiFormTargetStore($db, $catalogue))->install();
                (new FileMakerJournal($db, $catalogue, wp_salt('auth')))->install();
                
            } finally {
                $db->close();
            }

            update_option(self::OPTION, self::VERSION, false);

            if (get_option(self::OPTION) !== self::VERSION) {
                throw new RuntimeException('INBOX_SCHEMA_CHECKPOINT_FAILED');
            }
        } catch (Throwable) {
            (new SafeDiagnostics())->record('INBOX_SCHEMA_FAILED');

            add_action('admin_notices', static function(): void {
                if (current_user_can('manage_options')) {
                    echo '<div class="notice notice-error"><p>'.esc_html__('The local inbox database is unavailable. Check the installation before enabling local submissions.', 'filemaker-forms').'</p></div>';
                }
            });
        }
    }
}