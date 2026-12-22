<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use FileMakerForms\Support\SafeDiagnostics;
use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

final class CatalogueBootstrap
{
    private const SCHEMA_VERSION = '5';

    public static function install(): void
    {
        if (is_multisite()) {
            throw new RuntimeException('CATALOGUE_MULTISITE_UNSUPPORTED');
        }

        global $wpdb;

        CatalogueSchema::install(new CatalogueConnection(), new CatalogueTables($wpdb->prefix));

        update_option('filemaker_forms_catalogue_schema_version', self::SCHEMA_VERSION, false);

        if (get_option('filemaker_forms_catalogue_schema_version') !== self::SCHEMA_VERSION) {
            throw new RuntimeException('CATALOGUE_SCHEMA_CHECKPOINT_FAILED');
        }
    }

    public static function maybeUpgrade(): void
    {
        if (get_option('filemaker_forms_catalogue_schema_version') === self::SCHEMA_VERSION) {
            return;
        }

        try {
            self::install();
        } catch (Throwable) {
            (new SafeDiagnostics())->record('CATALOGUE_SCHEMA_FAILED');

            add_action('admin_notices', static function(): void {
                if (current_user_can('manage_options')) {
                    echo '<div class="notice notice-error"><p>'.esc_html__('The form catalogue database is unavailable. Check the installation before importing.', 'filemaker-forms').'</p></div>';
                }
            });
        }
    }
}