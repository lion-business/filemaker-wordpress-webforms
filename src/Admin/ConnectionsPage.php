<?php

declare(strict_types=1);

namespace FileMakerForms\Admin;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Connections\ConnectionAdminWorkflow;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Connections\OdbcSettings;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Security\AdminActionGuard;
use FileMakerForms\Support\SafeDiagnostics;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

/** @phpstan-import-type Summary from ConnectionStore */
final class ConnectionsPage
{
    /** @var Closure(): ConnectionAdminWorkflow */
    private readonly Closure $factory;
    /** @var Closure(string): never */
    private readonly Closure $redirect;
    private bool $prepared = false;
    private bool $failed = false;
    private ?string $after = null;
    /** @var Summary|null */
    private ?array $selected = null;
    /** @var array{items: list<Summary>, next: ?string} */
    private array $listing = ['items' => [], 'next' => null];
    private ?bool $testNotice = null;

    /**
     * @param (Closure(): ConnectionAdminWorkflow)|null $factory
     * @param (Closure(string): never)|null $redirect
     */
    public function __construct(?Closure $factory = null, ?Closure $redirect = null) 
    {
        $this->factory = $factory ?? static fn(): ConnectionAdminWorkflow => new ConnectionAdminWorkflow();
        $this->redirect = $redirect ?? static function(string $url): never {
            if (!wp_safe_redirect($url, 303)) {
                wp_die(esc_html__('Reopen Connections to review the saved configuration.', 'filemaker-forms'), '', ['response' => 500]);
            }

            exit;
        };
    }

    public function prepare(): void
    {
        $this->permission();

        if ($this->prepared) {
            return;
        }

        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if (!in_array($method, ['GET', 'POST'], true)) {
            wp_die(esc_html__('This request method is not supported.', 'filemaker-forms'), '', ['response' => 405]);
        }

        if (!headers_sent()) {
            nocache_headers();
            header('Cache-Control: private, no-store, max-age=0, must-revalidate');
        }

        if ($method === 'POST') {
            $this->mutate();
        }

        try {
            $after = $this->text($_GET, 'connections_after', 36);
            $id = $this->text($_GET, 'connection', 36);

            foreach ([$after, $id] as $value) {
                if ($value !== '' && !CanonicalFormRecord::isUuid($value)) {
                    throw new InvalidArgumentException('CONNECTION_QUERY_INVALID');
                }
            }

            $this->after = $after === '' ? null : $after;
        } catch (InvalidArgumentException) {
            wp_die(esc_html__('The connection reference is invalid.', 'filemaker-forms'), '', ['response' => 400]);
        }

        try {
            $workflow = ($this->factory)();
            $this->listing = $workflow->page($this->after);

            if ($id !== '') {
                $this->selected = $workflow->find($id);
            }
        } catch (Throwable) {
            $this->failed = true;
            $this->listing = ['items' => [], 'next' => null];
            $this->selected = null;
        }

        if (!$this->failed && $id !== '' && $this->selected === null) {
            wp_die(esc_html__('This connection is unavailable.', 'filemaker-forms'), '', ['response' => 404]);
        }

        $noticeKey = 'fm_forms_connection_test_'.get_current_user_id();
        $notice = get_transient($noticeKey);

        if (is_array($notice)) {
            delete_transient($noticeKey);

            if (!$this->failed && $this->selected !== null && ($notice['id'] ?? null) === $this->selected['id'] && ($notice['revision'] ?? null) === $this->selected['revision'] && is_bool($notice['logout_confirmed'] ?? null)) {
                $this->testNotice = $notice['logout_confirmed'];
            }
        }

        $this->prepared = true;
    }

    private function mutate(): never
    {
        try {
            $intent = $this->text($_POST, 'intent', 4);

            if ($intent === '') {
                $intent = 'save';
            }

            if (!in_array($intent, ['save', 'test'], true)) {
                throw new InvalidArgumentException('CONNECTION_INTENT_INVALID');
            }
        } catch (InvalidArgumentException) {
            wp_die(esc_html__('The connection action is invalid.', 'filemaker-forms'), '', ['response' => 400]);
        }

        $action = $intent === 'test' ? ConnectionAdminWorkflow::TEST_ACTION : ConnectionAdminWorkflow::ACTION;
        $rawNonce = $_POST['_wpnonce'] ?? null;
        $nonce = is_string($rawNonce) && strlen($rawNonce) <= 256 ? wp_unslash($rawNonce) : '';

        try {
            (new AdminActionGuard())->authorize('POST',
                static fn(): bool => current_user_can('manage_options'),
                static fn(): bool => strlen($nonce) <= 128 && in_array(wp_verify_nonce($nonce, $action), [1, 2], true)
            );
        } catch (RuntimeException) {
            wp_die(esc_html__('The connection request could not be verified.', 'filemaker-forms'), '', ['response' => 403]);
        }

        try {
            if ($_FILES !== []) {
                throw new InvalidArgumentException('CONNECTION_UPLOAD_UNSUPPORTED');
            }

            $input = [];
            $fields = $intent === 'test' ? ['id' => 36, 'revision' => 16, 'database' => 255] : ['id' => 36, 'revision' => 16, 'name' => 120, 'base_url' => 2048, 'connector' => 16, 'enabled' => 1,
                'secret_action' => 7, 'username' => 512, 'password' => 4096, 'dsn' => 128, 'database' => 255, 'network_addresses' => 1024];

            foreach ($fields as $key => $max) {
                $input[$key] = $this->text($_POST, $key, $max);
            }

            $workflow = ($this->factory)();

            if ($intent === 'test') {
                $result = $workflow->test('POST', $nonce, $input);
                $id = $result['id'];

                if (!set_transient('fm_forms_connection_test_'.get_current_user_id(), ['id' => $id, 'revision' => $result['revision'], 'logout_confirmed' => $result['logout_confirmed']], 60)) {
                    throw new RuntimeException('CONNECTION_TEST_NOTICE_FAILED');
                }
            } else {
                $saved = $workflow->save('POST', $nonce, $input);
                $id = $saved['id'];
            }
        } catch (ContractViolation $e) {
            $message = match ($e->reason) {
                'CONNECTION_CREDENTIALS_REQUIRED' => __('Enter credentials before enabling this connection, or save it as disabled.', 'filemaker-forms'),
                'CONNECTION_CREDENTIAL_REVIEW_REQUIRED' => __('Changing the server or connector requires replacing or clearing the credentials.', 'filemaker-forms'),
                'CONNECTION_TYPE_IN_USE' => __('This connector cannot be changed while saved imports or submission targets reference it. Remove or reassign those configurations, or create another connection. Repair any invalid saved configuration before changing its connector.', 'filemaker-forms'),
                default => __('The connection changed or is unavailable. Reload Connections before trying again.', 'filemaker-forms')
            };

            wp_die(esc_html($message), '', ['response' => 409]);
        } catch (InvalidArgumentException $error) {
            $message = in_array($error->getMessage(), ['CONNECTION_NETWORK_CONFIGURATION_INVALID', 'CONNECTION_ADDRESS_INVALID', 'CONNECTION_DNS_RESULT_INVALID'], true)
                ? __('Enter up to 16 valid public or private server IP addresses. Loopback, link-local and reserved addresses are not permitted.', 'filemaker-forms')
                : __('Check the connection fields and database filename.', 'filemaker-forms');

            wp_die(esc_html($message), '', ['response' => 400]);
            
        } catch (Throwable $e) {
            (new SafeDiagnostics())->record('CONNECTION_ADMIN_ACTION_FAILED');

            $message = match ($e->getMessage()) {
                'CONNECTION_AUTHENTICATION_FAILED' => __('Authentication failed. Check the account, password, database filename and privileges for the selected connector.', 'filemaker-forms'),
                'CONNECTION_NETWORK_DENIED' => __('The server is blocked by the connection network policy. Review Network access in this connection and any hosting restrictions.', 'filemaker-forms'),
                'CONNECTION_SECRET_UNAVAILABLE',
                'CONNECTION_DEPLOYMENT_KEYS_REQUIRED' => __('Saved credentials cannot be opened. Review deployment keys or replace the credentials.', 'filemaker-forms'),
                default => __('The connection action could not be completed or confirmed. Review the server configuration before trying again.', 'filemaker-forms')
            };

            wp_die(esc_html($message), '', ['response' => 500]);
        }

        $query = ['connection' => $id];

        if ($intent === 'save') {
            $query['saved'] = '1';
        }

        ($this->redirect)(add_query_arg($query, SettingsNavigation::url('connections')));
    }

    public function render(): void
    {
        $this->prepare();

        $url = SettingsNavigation::url('connections');
        ?>
        <div class="fmforms-connections">
            <h2 class="screen-reader-text"><?= esc_html__('Connections', 'filemaker-forms'); ?></h2>
            <?php if ($this->testNotice !== null): ?>
                <div class="notice <?= $this->testNotice ? 'notice-success' : 'notice-warning'; ?>" role="status">
                    <p>
                        <?php if (($this->selected['connector'] ?? null) === 'odbc'): ?>
                            <?= esc_html__('The saved ODBC configuration responded. No script was run.', 'filemaker-forms'); ?>
                        <?php elseif (($this->selected['connector'] ?? null) === 'odata'): ?>
                            <?= esc_html__('Authentication succeeded and the selected database responded. No script was run.', 'filemaker-forms'); ?>
                        <?php else: ?>
                            <?= $this->testNotice ? esc_html__('Authentication succeeded and the test session was closed.', 'filemaker-forms')
                                : esc_html__('Authentication succeeded, but session closure could not be confirmed. The session will expire according to the server timeout.', 'filemaker-forms'); ?>
                        <?php endif; ?>
                    </p>
                </div>
            <?php endif; ?>
            <?php if ($this->failed): ?>
                <div class="notice notice-error" role="alert">
                    <p><?= esc_html__('Connection storage is unavailable. Check the installation and reload this page.', 'filemaker-forms'); ?></p>
                </div>
            <?php else: ?>
                <?php if (($_GET['saved'] ?? null) === '1'): ?>
                    <div class="notice notice-success" role="status">
                        <p><?= esc_html__('Connection configuration saved.', 'filemaker-forms'); ?></p>
                    </div>
                <?php endif; ?>
                <div class="fmforms-connection-layout">
                    <section class="fmforms-connection-list" aria-labelledby="fmforms-connections-heading">
                        <header class="fmforms-panel-heading">
                            <h2 id="fmforms-connections-heading"><?= esc_html__('Connections', 'filemaker-forms'); ?></h2>
                            <a class="button button-primary" href="<?= esc_url($url); ?>"><?= esc_html__('Add connection', 'filemaker-forms'); ?></a>
                        </header>
                        <nav aria-label="<?= esc_attr__('Saved connections', 'filemaker-forms'); ?>">
                            <ul class="fmforms-connection-items">
                                <?php foreach ($this->listing['items'] as $item): ?>
                                    <?php $selected = $this->selected !== null && $this->selected['id'] === $item['id']; ?>
                                    <li>
                                        <a class="fmforms-connection-link" href="<?= esc_url(add_query_arg('connection', $item['id'], $url)); ?>"<?php if ($selected): ?> aria-current="true"<?php endif; ?>>
                                            <span class="fmforms-connection-label">
                                                <strong><?= esc_html($item['name']); ?></strong>
                                                <span><?= esc_html($this->connectorLabel($item['connector'])); ?></span>
                                            </span>
                                            <span class="fmforms-badge <?= $item['enabled'] ? 'fmforms-badge--success' : 'fmforms-badge--neutral'; ?>">
                                                <?= $item['enabled'] ? esc_html__('Enabled', 'filemaker-forms') : esc_html__('Disabled', 'filemaker-forms'); ?>
                                            </span>
                                        </a>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </nav>
                        <?php if ($this->listing['items'] === []): ?>
                            <p class="fmforms-empty"><?= esc_html__('No named connections configured. Add a connection to start.', 'filemaker-forms'); ?></p>
                        <?php endif; ?>
                        <?php if ($this->after !== null || $this->listing['next'] !== null): ?>
                            <div class="fmforms-pagination">
                                <?php if ($this->after !== null): ?>
                                    <a class="button" href="<?= esc_url($url); ?>"><?= esc_html__('First page', 'filemaker-forms'); ?></a>
                                <?php endif; ?>
                                <?php if ($this->listing['next'] !== null): ?>
                                    <a class="button" href="<?= esc_url(add_query_arg('connections_after', $this->listing['next'], $url)); ?>"><?= esc_html__('Next page', 'filemaker-forms'); ?></a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </section>
                    <section class="fmforms-connection-editor" aria-labelledby="fmforms-connection-heading"><?php $this->editor($this->selected); ?></section>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    private function connectorLabel(string $connector): string
    {
        return match ($connector) {
            'data_api' => __('Data API', 'filemaker-forms'),
            'odata' => __('OData', 'filemaker-forms'),
            'odbc' => __('ODBC', 'filemaker-forms'),
            default => __('Unknown connector', 'filemaker-forms'),
        };
    }

    /** @param Summary|null $connection */
    private function editor(?array $connection): void
    {
        $url = SettingsNavigation::url('connections');
        $id = $connection === null ? '' : $connection['id'];
        $revision = $connection === null ? 0 : $connection['revision'];
        $name = $connection === null ? '' : $connection['name'];
        $server = $connection === null ? '' : $connection['base_url'];
        $enabled = $connection !== null && $connection['enabled'];
        $mode = $connection === null ? 'replace' : 'keep';
        $isOdbc = $connection !== null && $connection['connector'] === 'odbc';
        $odbcSettings = null;

        if ($isOdbc && str_starts_with($connection['base_url'], '{')) {
            $odbcSettings = OdbcSettings::fromJson($connection['base_url']);
        }

        $dsn = $odbcSettings === null ? '' : $odbcSettings->dsn;
        $odbcDatabase = $odbcSettings === null ? '' : $odbcSettings->database;

        if ($isOdbc) {
            $server = '';
        }
        ?>
        <header class="fmforms-panel-heading">
            <h2 id="fmforms-connection-heading"><?= $connection === null ? esc_html__('New connection', 'filemaker-forms') : esc_html($connection['name']); ?></h2>
            <?php if ($connection !== null): ?>
                <span class="fmforms-badge <?= $connection['has_credentials'] ? 'fmforms-badge--success' : 'fmforms-badge--neutral'; ?>">
                    <?= $connection['has_credentials'] ? esc_html__('Credentials saved', 'filemaker-forms') : esc_html__('Credentials not configured', 'filemaker-forms'); ?>
                </span>
            <?php endif; ?>
        </header>
        <p class="fmforms-information"><?= esc_html__('Connections can be reused by imports and destinations. Change the connector only after removing or reassigning its dependencies.', 'filemaker-forms'); ?></p>
        <form method="post" action="<?= esc_url($url); ?>" autocomplete="off" data-fmforms-connection-editor>
            <?php wp_nonce_field(ConnectionAdminWorkflow::ACTION, '_wpnonce', false); ?>
            <input type="hidden" name="id" value="<?= esc_attr($id); ?>">
            <input type="hidden" name="revision" value="<?= esc_attr((string) $revision); ?>">
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="fm-connection-name"><?= esc_html__('Name', 'filemaker-forms'); ?></label></th>
                    <td><input id="fm-connection-name" name="name" class="regular-text" maxlength="120" required value="<?= esc_attr($name); ?>"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="fm-connection-server"><?= esc_html__('HTTPS server URL', 'filemaker-forms'); ?></label></th>
                    <td>
                        <input id="fm-connection-server" name="base_url" type="text" class="regular-text code" maxlength="2048" dir="ltr" placeholder="https://filemaker.example.com" 
                            value="<?= esc_attr($server); ?>">
                        <p class="description"><?= esc_html__('Required for Data API and OData. Leave empty for ODBC.', 'filemaker-forms'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="fm-connection-connector"><?= esc_html__('Connector', 'filemaker-forms'); ?></label>
                    </th>
                    <td>
                        <select id="fm-connection-connector" name="connector" aria-describedby="fm-connection-connector-help">
                            <option value="data_api" <?= ($connection['connector'] ?? 'data_api') === 'data_api' ? 'selected' : ''; ?>><?= esc_html__('FileMaker Data API', 'filemaker-forms'); ?></option>
                            <option value="odata" <?= ($connection['connector'] ?? 'data_api') === 'odata' ? 'selected' : ''; ?>><?= esc_html__('FileMaker OData', 'filemaker-forms'); ?></option>
                            <option value="odbc" <?= ($connection['connector'] ?? 'data_api') === 'odbc' ? 'selected' : ''; ?>><?= esc_html__('FileMaker ODBC', 'filemaker-forms'); ?></option>
                        </select>
                        <p id="fm-connection-connector-help" class="description"><?= esc_html__('Changing the connector requires removing or reassigning all linked imports and submission targets. You can create a separate connection instead. Replace or clear credentials when changing the connector.', 'filemaker-forms'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="fm-connection-network-addresses"><?= esc_html__('Network access', 'filemaker-forms'); ?></label>
                    </th>
                    <td>
                        <textarea id="fm-connection-network-addresses" name="network_addresses" class="large-text code" rows="4" maxlength="1024" dir="ltr" aria-describedby="fm-connection-network-help"><?= esc_textarea(implode("\n", $connection['network_addresses'] ?? [])); ?></textarea>
                        <p id="fm-connection-network-help" class="description">
                            <?= esc_html__('Permitted server IP addresses, one per line; maximum 16. Leave empty for public HTTPS servers on port 443. For a private server or another HTTPS port, list every IP address the hostname resolves to from WordPress. Keep the hostname and port in the HTTPS server URL.', 'filemaker-forms'); ?>
                        </p>
                        <p class="description"><?= esc_html__('The saved addresses apply to this connection only. Hosting restrictions still apply.', 'filemaker-forms'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="fm-connection-dsn"><?= esc_html__('ODBC DSN', 'filemaker-forms'); ?></label>
                    </th>
                    <td>
                        <input id="fm-connection-dsn" name="dsn" class="regular-text" maxlength="128" autocomplete="off" value="<?= esc_attr($dsn); ?>">
                        <p class="description"><?= esc_html__('For ODBC connections, enter the DSN installed on the WordPress server.', 'filemaker-forms'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="fm-connection-odbc-database"><?= esc_html__('ODBC database filename', 'filemaker-forms'); ?></label>
                    </th>
                    <td>
                        <input id="fm-connection-odbc-database" name="database" class="regular-text" maxlength="255" autocomplete="off" value="<?= esc_attr($odbcDatabase); ?>">
                        <p class="description"><?= esc_html__('Enter the FileMaker filename configured for this DSN. Changing the DSN or database requires replacing or clearing the saved credentials.', 'filemaker-forms'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="fm-connection-enabled"><?= esc_html__('State', 'filemaker-forms'); ?></label></th>
                    <td>
                        <select id="fm-connection-enabled" name="enabled">
                            <option value="0"<?= !$enabled ? ' selected' : ''; ?>><?= esc_html__('Disabled', 'filemaker-forms'); ?></option>
                            <option value="1"<?= $enabled ? ' selected' : ''; ?>><?= esc_html__('Enabled', 'filemaker-forms'); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="fm-connection-secret-action"><?= esc_html__('Credentials', 'filemaker-forms'); ?></label></th>
                    <td>
                        <select id="fm-connection-secret-action" name="secret_action">
                            <?php if ($connection !== null): ?>
                                <option value="keep"<?= $mode === 'keep' ? ' selected' : ''; ?>><?= esc_html__('Keep existing', 'filemaker-forms'); ?></option>
                            <?php endif; ?>
                            <option value="replace"<?= $mode === 'replace' ? ' selected' : ''; ?>><?= esc_html__('Replace', 'filemaker-forms'); ?></option>
                            <option value="clear"><?= esc_html__('Clear', 'filemaker-forms'); ?></option>
                        </select>
                        <p class="description"><?= esc_html__('Fill both fields when replacing credentials. Leave them blank when keeping or clearing credentials. Clearing requires saving the connection as disabled.', 'filemaker-forms'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="fm-connection-username"><?= esc_html__('New username', 'filemaker-forms'); ?></label></th>
                    <td><input id="fm-connection-username" name="username" class="regular-text" maxlength="512" autocomplete="off" value=""></td>
                </tr>
                <tr>
                    <th scope="row"><label for="fm-connection-password"><?= esc_html__('New password', 'filemaker-forms'); ?></label></th>
                    <td><input id="fm-connection-password" name="password" type="password" class="regular-text" maxlength="4096" autocomplete="new-password" value=""></td>
                </tr>
            </table>
            <?php submit_button(__('Save connection', 'filemaker-forms')); ?>
            <p class="description"><?= esc_html__('Saving does not contact FileMaker. Test the saved configuration separately.', 'filemaker-forms'); ?></p>
        </form>
        <?php if ($connection !== null && $connection['enabled'] && $connection['has_credentials']): ?>
            <h3 class="fmforms-test-heading"><?= esc_html__('Test saved connection', 'filemaker-forms'); ?></h3>
            <form method="post" action="<?= esc_url($url); ?>">
                <?php wp_nonce_field(ConnectionAdminWorkflow::TEST_ACTION, '_wpnonce', false); ?>
                <input type="hidden" name="intent" value="test">
                <input type="hidden" name="id" value="<?= esc_attr($connection['id']); ?>">
                <input type="hidden" name="revision" value="<?= esc_attr((string) $connection['revision']); ?>">
                <p>
                    <label for="fm-connection-test-database"><?= esc_html__('Hosted database filename', 'filemaker-forms'); ?></label>
                    <input id="fm-connection-test-database" name="database" class="regular-text" maxlength="255" autocomplete="off" required>
                </p>
                <p class="description"><?= $connection['connector'] !== 'data_api' 
                    ? esc_html__('Tests authentication by reading the selected database table list. This does not run scripts, import forms or submit data.', 'filemaker-forms')
                    : esc_html__('Tests authentication to this file and closes the session. This does not import forms or submit data.', 'filemaker-forms'); ?>
                </p>
                <?php submit_button(__('Test authentication', 'filemaker-forms'), 'secondary'); ?>
            </form>
        <?php endif; ?>
        <?php
    }

    private function permission(): void
    {
        if (!current_user_can('manage_options') || is_multisite()) {
            wp_die(esc_html__('You do not have permission to manage connections.', 'filemaker-forms'), '', ['response' => 403]);
        }
    }

    /** @param array<array-key, mixed> $input */
    private function text(array $input, string $key, int $max): string
    {
        $value = $input[$key] ?? '';

        if (!is_string($value) || strlen($value) > 2 * $max) {
            throw new InvalidArgumentException('CONNECTION_INPUT_INVALID');
        }

        $value = wp_unslash($value);

        if (strlen($value) > $max) {
            throw new InvalidArgumentException('CONNECTION_INPUT_INVALID');
        }

        return $value;
    }
}