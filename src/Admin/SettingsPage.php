<?php

namespace FileMakerForms\Admin;

use FileMakerForms\Forms\FormRepository;

defined('ABSPATH') || exit;

class SettingsPage
{
    private const OPTION_SERVER_URL = 'filemaker_forms_server_url';
    private const OPTION_DATABASE = 'filemaker_forms_database';
    private const OPTION_USERNAME = 'filemaker_forms_username';
    private const OPTION_PASSWORD = 'filemaker_forms_password';
    private const OPTION_SYNC_LAYOUT = 'filemaker_forms_api_layout';
    private const OPTION_SYNC_SCRIPT = 'filemaker_forms_sync_script';
    private const OPTION_SUBMISSION_LAYOUT = 'filemaker_forms_submission_layout';
    private const OPTION_SUBMISSION_SCRIPT = 'filemaker_forms_submission_script';
    private const OPTION_SUBMISSION_PAYLOAD_FIELD = 'filemaker_forms_submission_payload_field';

    public function register(): void
    {
        $this->registerOption(self::OPTION_SERVER_URL, [$this, 'sanitizeServerUrl']);
        $this->registerOption(self::OPTION_DATABASE, 'sanitize_text_field');
        $this->registerOption(self::OPTION_USERNAME, 'sanitize_text_field');
        $this->registerOption(self::OPTION_PASSWORD, [$this, 'sanitizePassword']);
        $this->registerOption(self::OPTION_SYNC_LAYOUT, 'sanitize_text_field');
        $this->registerOption(self::OPTION_SYNC_SCRIPT, 'sanitize_text_field', 'API - Forms - Sync');
        $this->registerOption(self::OPTION_SUBMISSION_LAYOUT, 'sanitize_text_field');
        $this->registerOption(self::OPTION_SUBMISSION_SCRIPT, 'sanitize_text_field', 'API - Forms - Submit');
        $this->registerOption(self::OPTION_SUBMISSION_PAYLOAD_FIELD, 'sanitize_text_field');
    }

    private function registerOption(string $name, callable|string $sanitizeCallback, string $default = ''): void 
    {
        register_setting('filemaker_forms', $name, [
            'type' => 'string',
            'sanitize_callback' => $sanitizeCallback,
            'default' => $default
        ]);
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'filemaker-forms'));
        }

        $repository = new FormRepository();
        $formCount = $repository->count();
        $lastSyncedAt = $repository->lastSyncedAt();
        $passwordStored = (string) get_option(self::OPTION_PASSWORD, '') !== '';
        ?>

        <div class="wrap fmff-admin">
            <div class="fmff-header">
                <div>
                    <h1><?= esc_html__('FileMaker Forms', 'filemaker-forms'); ?></h1>
                    <p><?= esc_html__('Connect WordPress to FileMaker, synchronize form definitions and configure secure form submissions.', 'filemaker-forms'); ?></p>
                </div>
                <div class="fmff-status">
                    <strong><?= esc_html((string) $formCount); ?></strong>
                    <span><?= esc_html(_n('form cached', 'forms cached', $formCount, 'filemaker-forms')); ?></span>
                </div>
            </div>
            <?php
            settings_errors('filemaker_forms');
            $this->renderActionNotice();
            ?>
            <form method="post" action="options.php">
                <?php
                settings_fields('filemaker_forms');
                ?>
                <div class="fmff-grid">
                    <section class="fmff-card fmff-card--wide">
                        <div class="fmff-card__heading">
                            <div><h2><?= esc_html__('1. FileMaker connection', 'filemaker-forms'); ?></h2>
                                <p><?= esc_html__('Credentials used to authenticate against the FileMaker Data API.', 'filemaker-forms'); ?></p>
                            </div>
                            <span class="fmff-badge">Data API</span>
                        </div>
                        <div class="fmff-fields fmff-fields--2">
                            <?php $this->renderTextField(self::OPTION_SERVER_URL, __('Server URL', 'filemaker-forms'), 'url', 'https://filemaker.example.com', __('HTTPS base URL only. Do not include /fmi/data.', 'filemaker-forms'), 'url');?>
                            <?php $this->renderTextField(self::OPTION_DATABASE, __('Database', 'filemaker-forms'), 'text', 'MyDatabase', __('Exact FileMaker database filename without .fmp12.', 'filemaker-forms'));?>
                            <?php $this->renderTextField(self::OPTION_USERNAME, __('Username', 'filemaker-forms'), 'text', '', __('Use a dedicated FileMaker Data API account.', 'filemaker-forms'), 'username');?>
                            <label class="fmff-field">
                                <span class="fmff-field__label"><?= esc_html__('Password', 'filemaker-forms'); ?></span>
                                <div class="fmff-password-field">
                                    <input id="filemaker-forms-password" type="password" name="<?= esc_attr(self::OPTION_PASSWORD); ?>" value="" autocomplete="new-password">
                                    <button type="button" class="button fmff-password-toggle" aria-controls="filemaker-forms-password" aria-pressed="false" data-show-label="<?= esc_attr__('Show password', 'filemaker-forms'); ?>" data-hide-label="<?= esc_attr__('Hide password', 'filemaker-forms'); ?>"><?= esc_html__('Show password', 'filemaker-forms'); ?></button>
                                </div>
                                <span class="fmff-field__help">
                                    <?php if ($passwordStored): ?>
                                        <?= esc_html__('A password is already saved. Leave this field empty to keep it unchanged.', 'filemaker-forms'); ?>
                                    <?php else: ?>
                                        <?= esc_html__('Enter the password for the dedicated FileMaker API account.', 'filemaker-forms'); ?>
                                    <?php endif; ?>
                                </span>
                            </label>
                        </div>
                    </section>

                    <section class="fmff-card">
                        <div class="fmff-card__heading">
                            <div>
                                <h2><?= esc_html__('2. Form synchronization', 'filemaker-forms'); ?></h2>
                                <p><?= esc_html__('FileMaker script used to send the JSON form tree to WordPress.', 'filemaker-forms'); ?></p>
                            </div>
                        </div>
                        <?php $this->renderTextField(self::OPTION_SYNC_LAYOUT, __('Sync layout', 'filemaker-forms'), 'text', 'API_WebForms_Sync', __( 'FileMaker layout providing the context in which the synchronization script runs.', 'filemaker-forms'));?>
                        <?php $this->renderTextField(self::OPTION_SYNC_SCRIPT, __('Sync script', 'filemaker-forms'), 'text', 'API - Forms - Sync', __('The script must return the form JSON as its script result.', 'filemaker-forms')); ?>
                        <div class="fmff-meta">
                            <span><strong><?= esc_html__('Cached forms: ', 'filemaker-forms'); ?></strong><?= esc_html((string) $formCount); ?></span>
                            <span><strong><?= esc_html__('Last sync: ', 'filemaker-forms'); ?></strong><?= esc_html($lastSyncedAt ?? __('Never', 'filemaker-forms')); ?></span>
                        </div>
                    </section>

                    <section class="fmff-card">
                        <div class="fmff-card__heading">
                            <div>
                                <h2><?= esc_html__('3. Form submission', 'filemaker-forms'); ?></h2>
                                <p><?= esc_html__('Destination used when a visitor submits a synchronized form.', 'filemaker-forms'); ?></p>
                            </div>
                        </div>

                        <?php $this->renderTextField(self::OPTION_SUBMISSION_LAYOUT, __('Submission layout', 'filemaker-forms'), 'text', 'API_WebForms_Submit', __('FileMaker layout on which the submission record is created.', 'filemaker-forms')); ?>
                        <?php $this->renderTextField(self::OPTION_SUBMISSION_SCRIPT, __('Submission script', 'filemaker-forms'), 'text', 'API - Forms - Submit', __('Executed by FileMaker after creating the submission record.', 'filemaker-forms')); ?>
                        <?php $this->renderTextField(self::OPTION_SUBMISSION_PAYLOAD_FIELD, __('JSON payload field', 'filemaker-forms'), 'text', 'API_WebForms::PayloadJSON', __('A text field available on the submission layout. The complete submitted JSON is stored here.', 'filemaker-forms')); ?>
                    </section>
                </div>

                <div class="fmff-savebar">
                    <?php submit_button(__('Save settings', 'filemaker-forms'), 'primary', 'submit', false);?>
                    <span><?= esc_html__('Connection settings must be saved before testing or synchronizing.', 'filemaker-forms'); ?></span>
                </div>
            </form>

            <div class="fmff-actions">
                <form method="post" action="<?= esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="filemaker_forms_test_connection">
                    <?php wp_nonce_field('filemaker_forms_test_connection'); ?>
                    <?php submit_button(__('Test connection', 'filemaker-forms'), 'secondary', 'submit', false); ?>
                </form>
                <form method="post" action="<?= esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="filemaker_forms_sync">
                    <?php wp_nonce_field('filemaker_forms_sync');?>
                    <?php submit_button(__('Sync forms now', 'filemaker-forms'), 'secondary', 'submit', false); ?>
                </form>
            </div>
        </div>
        <?php
    }

    private function renderTextField(string $option, string $label, string $type = 'text', string $placeholder = '', string $help = '', string $autocomplete = 'off'): void 
    {
        $value = (string) get_option($option, '');
        ?>

        <label class="fmff-field">
            <span class="fmff-field__label"><?= esc_html($label); ?></span>
            <input type="<?= esc_attr($type); ?>" name="<?= esc_attr($option); ?>" value="<?= esc_attr($value); ?>" placeholder="<?= esc_attr($placeholder); ?>" autocomplete="<?= esc_attr($autocomplete); ?>">
            <?php if ($help !== ''): ?>
                <span class="fmff-field__help"><?= esc_html($help); ?></span>
            <?php endif; ?>
        </label>
        <?php
    }
    
    private function renderActionNotice(): void
    {
        $key = 'filemaker_forms_notice_'.get_current_user_id();

        $notice = get_transient($key);
        if (!is_array($notice)) {
            return;
        }

        delete_transient($key);

        $type = ($notice['type'] ?? '') === 'success' ? 'success' : 'error';

        $message = (string) ($notice['message'] ?? '');
        if ($message === '') {
            return;
        }
        ?>

        <div class="notice notice-<?= esc_attr($type); ?> is-dismissible">
            <p><?= esc_html($message); ?></p>
        </div>
        <?php
    }

    public function sanitizeServerUrl(mixed $value): string 
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        $url = esc_url_raw($value, ['https']);
        if ($url === '') {
            return $this->rejectServerUrl();
        }

        $parts = wp_parse_url($url);
        if (!is_array($parts)) {
            return $this->rejectServerUrl();
        }

        $scheme = strtolower((string) ( $parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        $path = (string) ($parts['path'] ?? '');
        $hasCredentials = !empty($parts['user']) || !empty($parts['pass']);
        $hasQuery = isset($parts['query']) && $parts['query'] !== '';
        $hasFragment = isset($parts['fragment']) && $parts['fragment'] !== '';
        $validPath = $path === '' || $path === '/';

        if ($scheme !== 'https' || $host === '' || $hasCredentials || $hasQuery || $hasFragment || !$validPath) {
            return $this->rejectServerUrl();
        }

        return untrailingslashit($url);
    }

    private function rejectServerUrl(): string
    {
        add_settings_error('filemaker_forms', 'invalid_server_url', __('The FileMaker Server URL must be a HTTPS base URL such as https://fm.example.com. Do not include credentials, query parameters, fragments or /fmi/data.', 'filemaker-forms'), 'error');
        
        return (string) get_option(self::OPTION_SERVER_URL, '');
    }

    public function sanitizePassword(mixed $value): string 
    {
        if (!is_string($value)) {
            return (string) get_option(self::OPTION_PASSWORD, '');
        }

        if ($value === '') {
            return (string) get_option(self::OPTION_PASSWORD, '');
        }

        $value = str_replace("\0", '', $value);
        if (strlen($value) > 1024) {
            add_settings_error('filemaker_forms', 'invalid_password', __('The FileMaker password is unexpectedly long.', 'filemaker-forms'), 'error');

            return (string) get_option(self::OPTION_PASSWORD, '');
        }

        return $value;
    }
}