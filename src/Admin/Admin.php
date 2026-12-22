<?php

namespace FileMakerForms\Admin;

use FileMakerForms\FileMaker\Client;
use FileMakerForms\Security\AdminActionGuard;
use FileMakerForms\Support\SafeDiagnostics;
use FileMakerForms\Sync\FormSynchronizer;
use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

class Admin
{
    private SettingsPage $settingsPage;

    public function __construct()
    {
        $this->settingsPage = new SettingsPage();
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'registerMenu']);
        add_action('admin_init', [$this->settingsPage, 'register']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_action('admin_post_filemaker_forms_test_connection', [$this, 'testConnection']);
        add_action('admin_post_filemaker_forms_sync', [$this, 'sync']);
    }

    public function registerMenu(): void
    {
        $navigation = new SettingsNavigation($this->settingsPage);

        $hook = add_options_page(__('FileMaker Forms', 'filemaker-forms'), __('FileMaker Forms', 'filemaker-forms'), 'manage_options', SettingsNavigation::SLUG, [$navigation, 'render']);

        if (is_string($hook)) {
            add_action('load-'.$hook, [$navigation, 'prepare']);
        }
    }

    public function enqueueAssets(string $hook): void
    {
        if ($hook !== 'settings_page_filemaker-forms') {
            return;
        }

        wp_enqueue_style('filemaker-forms-admin', FILEMAKER_FORMS_URL.'assets/admin.css', [], FILEMAKER_FORMS_VERSION);
        wp_enqueue_script('filemaker-forms-admin', FILEMAKER_FORMS_URL.'assets/admin.js', [], FILEMAKER_FORMS_VERSION, true);
    }

    public function testConnection(): void
    {
        $this->authorize('filemaker_forms_test_connection');

        try {
            $result = (new Client())->testConnection();
            
            /* translators: %s: configured FileMaker database name. */
            $this->setNotice('success', sprintf(__('Connection successful. Database [%s] is reachable and authentication succeeded.', 'filemaker-forms'), $result['database']));
        } catch (Throwable) {
            $this->actionFailed('CONNECTION_TEST_FAILED');
        }

        $this->redirect();
    }

    public function sync(): void
    {
        $this->authorize('filemaker_forms_sync');

        try {
            $result = (new FormSynchronizer())->sync();

            /* translators: 1: added, 2: updated, 3: deleted, 4: unchanged form counts. */
            $this->setNotice('success', sprintf(__('Synchronization completed: %1$d added, %2$d updated, %3$d deleted, %4$d unchanged.', 'filemaker-forms'), $result->added, $result->updated, $result->deleted, $result->unchanged));

        } catch (Throwable) {
            $this->actionFailed('SYNC_FAILED');
        }

        $this->redirect();
    }

    private function authorize(string $action): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';

        try {
            (new AdminActionGuard())->authorize(is_string($method) ? $method : '', static fn(): bool => current_user_can('manage_options'), static function() use($action): bool {
                $nonce = $_POST['_wpnonce'] ?? null;

                if (!is_string($nonce) || $nonce === '' || strlen($nonce) > 128) {
                    return false;
                }

                return in_array(wp_verify_nonce(wp_unslash($nonce), $action), [1, 2], true);
            });
        } catch (RuntimeException $e) {
            wp_die(esc_html__('The request could not be authorized. Reload the page and try again.', 'filemaker-forms'), '', ['response' => $e->getCode() === 405 ? 405 : 403]);

            exit;
        }
    }

    private function actionFailed(string $event): void
    {
        $reference = (new SafeDiagnostics())->record($event);
        $message = __('The operation failed. Check the configuration and try again.', 'filemaker-forms');

        if ($reference !== null) {
            /* translators: %s: non-sensitive diagnostic reference. */
            $message .= ' '.sprintf(__('Reference: %s.', 'filemaker-forms'), $reference);
        }

        $this->setNotice('error', $message);
    }

    private function setNotice(string $type, string $message): void
    {
        set_transient('filemaker_forms_notice_'.get_current_user_id(), ['type' => $type, 'message' => $message], MINUTE_IN_SECONDS);
    }

    private function redirect(): void
    {
        wp_safe_redirect(admin_url('options-general.php?page=filemaker-forms'));

        exit;
    }
}