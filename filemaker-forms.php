<?php

/**
 * Plugin Name: FileMaker Forms
 * Description: Synchronize FileMaker form definitions with WordPress and submit form data back to FileMaker.
 * Version: 1.0.1
 * Requires at least: 6.3
 * Requires PHP: 8.1
 * Text Domain: filemaker-forms
 * Domain Path: /languages
 */

use FileMakerForms\Admin\Admin;
use FileMakerForms\Catalogue\CatalogueBootstrap;
use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Database\FormsTable;
use FileMakerForms\Editor\EditorFormsRestController;
use FileMakerForms\Forms\FormRestController;
use FileMakerForms\Forms\SubmissionHandler;
use FileMakerForms\Presentation\CanonicalPublicBlocks;
use FileMakerForms\Presentation\LocalPublicPresentation;
use FileMakerForms\Submission\LocalInboxBootstrap;
use FileMakerForms\Submission\LocalInboxMaintenance;
use FileMakerForms\Submission\LocalSubmissionEndpoints;
use FileMakerForms\Sync\SyncCommand;

defined('ABSPATH') || exit;

$composerLoader = __DIR__.'/vendor/autoload.php';

if (!is_readable($composerLoader)) {
    add_action('admin_notices', static function(): void {
        if (current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>'.esc_html__('FileMaker Forms dependencies are missing. Install the complete plugin package.', 'filemaker-forms').'</p></div>';
        }
    });

    return;
}

require_once $composerLoader;

add_action('init', static function(): void {
    if (isset($_GET['fm_result'])) {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }

        nocache_headers();
    }
}, 0);

add_action('init', function(): void {
    load_plugin_textdomain('filemaker-forms', false, dirname(plugin_basename(__FILE__)).'/languages');
});

add_action('init', static function(): void {
    (new CanonicalPublicBlocks(presentation: new LocalPublicPresentation()))->register();
});

define('FILEMAKER_FORMS_VERSION', '1.0.1');
define('FILEMAKER_FORMS_FILE', __FILE__);
define('FILEMAKER_FORMS_PATH', plugin_dir_path(FILEMAKER_FORMS_FILE));
define('FILEMAKER_FORMS_URL', plugin_dir_url(FILEMAKER_FORMS_FILE));

spl_autoload_register(function(string $class): void {
    $prefix = 'FileMakerForms\\';

    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = FILEMAKER_FORMS_PATH.'src/'.str_replace('\\', '/', $relative).'.php';

    if (is_readable($file)) {
        require_once $file;
    }
});

register_activation_hook(__FILE__, function(): void {
    FormsTable::create();
    CatalogueBootstrap::maybeUpgrade();
});

add_action('plugins_loaded', [FormsTable::class, 'maybeUpgrade']);
add_action('plugins_loaded', [CatalogueBootstrap::class, 'maybeUpgrade']);
add_action('admin_init', [LocalInboxBootstrap::class, 'maybeUpgrade']);
add_action('admin_init', [ConnectionSchema::class, 'maybeUpgrade']);

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('filemaker-forms sync', [new SyncCommand(), 'sync']);
}

add_action('rest_api_init', function(): void {
    (new FormRestController())->register();
    (new EditorFormsRestController())->register();
});

add_action('init', function(): void {
    $assetFile = FILEMAKER_FORMS_PATH.'assets/editor/index.asset.php';
    $asset = is_readable($assetFile) ? require $assetFile : ['dependencies' => [], 'version' => FILEMAKER_FORMS_VERSION];
    $publicVersion = (string) (filemtime(FILEMAKER_FORMS_PATH.'blocks/form/view.js') ?: FILEMAKER_FORMS_VERSION);

    wp_register_script('filemaker-forms-public', FILEMAKER_FORMS_URL.'blocks/form/view.js', [], $publicVersion, true);
    wp_register_style('filemaker-forms-frontend', FILEMAKER_FORMS_URL.'assets/frontend.css', [], FILEMAKER_FORMS_VERSION);
    wp_register_script('filemaker-forms-editor', FILEMAKER_FORMS_URL.'assets/editor/index.js', $asset['dependencies'], $asset['version'], true);
    wp_set_script_translations('filemaker-forms-editor', 'filemaker-forms', FILEMAKER_FORMS_PATH.'languages');

    foreach (['form', 'input', 'submit'] as $block) {
        register_block_type(FILEMAKER_FORMS_PATH.'blocks/'.$block);
    }
});

(new Admin())->register();
(new SubmissionHandler())->register();
(new LocalSubmissionEndpoints())->register();
(new LocalInboxMaintenance())->register();

register_deactivation_hook(__FILE__, [LocalInboxMaintenance::class, 'deactivate']);