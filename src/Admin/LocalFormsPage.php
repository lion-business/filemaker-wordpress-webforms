<?php

declare(strict_types=1);

namespace FileMakerForms\Admin;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\WordPressCatalogueStore;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Editor\WordPressEditorCatalogue;
use FileMakerForms\Security\AdminActionGuard;
use FileMakerForms\Submission\FileMakerDeliveryService;
use FileMakerForms\Submission\LocalFormsWorkflow;
use FileMakerForms\Submission\LocalRoutingStore;
use FileMakerForms\Submission\SubmissionTables;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

/** @phpstan-import-type Row from LocalFormsWorkflow */
final class LocalFormsPage
{
    public const ACTION = 'filemaker_forms_local_configuration';
    /** @var Closure(): LocalFormsWorkflow */
    private Closure $factory;
    /** @var Closure(string): never */
    private Closure $redirect;
    private bool $prepared = false;
    private bool $failed = false;
    private ?string $after = null;
    private ?string $targetForm = null;
    /** @var array{rows: list<Row>, next: ?string} */
    private array $forms = ['rows' => [], 'next' => null];

    /**
     * @param (Closure(): LocalFormsWorkflow)|null $factory
     * @param (Closure(string): never)|null $redirect
     */
    public function __construct(?Closure $factory = null, ?Closure $redirect = null) 
    {
        $this->factory = $factory ?? static function(): LocalFormsWorkflow {
            global $wpdb;

            $db = new CatalogueConnection();
            $catalogue = new CatalogueTables($wpdb->prefix);

            return new LocalFormsWorkflow(new WordPressCatalogueStore($db, $catalogue), new WordPressEditorCatalogue($db, $catalogue), new LocalRoutingStore($db, new SubmissionTables($wpdb->prefix)),
                get_current_blog_id(), new FileMakerDeliveryService($db, $catalogue, wp_salt('auth')));
        };

        $this->redirect = $redirect ?? static function(string $url): never {
            if (!wp_safe_redirect($url, 303)) {
                wp_die(esc_html__('Reopen Forms to review the configuration.', 'filemaker-forms'), '', ['response' => 500]);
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

        try {
            $after = $this->text($_GET, 'forms_after', '', 36);

            if ($after !== '' && !CanonicalFormRecord::isUuid($after)) {
                throw new InvalidArgumentException('FORM_CURSOR_INVALID');
            }

            $this->after = $after === '' ? null : $after;

            if (array_key_exists('target_form', $_GET)) {
                $target = $this->text($_GET, 'target_form', '', 36);

                if (!CanonicalFormRecord::isUuid($target)) {
                    throw new InvalidArgumentException('FORM_TARGET_INVALID');
                }

                $this->targetForm = $target;
            }
        } catch (InvalidArgumentException) {
            wp_die(esc_html__('The form list reference is invalid.', 'filemaker-forms'), '', ['response' => 400]);

        }

        if ($method === 'POST' && $this->targetForm === null) {
            $this->mutate();
        }

        try {
            $workflow = ($this->factory)();
            $this->forms = $workflow->page($this->after);
        } catch (Throwable) {
            $this->failed = true;
        }

        $this->prepared = true;
    }

    private function mutate(): void
    {
        $nonce = $_POST['_wpnonce'] ?? null;

        try {
            (new AdminActionGuard())->authorize('POST', 
                static fn(): bool => current_user_can('manage_options'),
                static fn(): bool => is_string($nonce) && strlen($nonce) <= 128 && in_array(wp_verify_nonce((string) wp_unslash($nonce), self::ACTION), [1, 2], true));
        } catch (RuntimeException) {
            wp_die(esc_html__('The configuration request could not be verified.', 'filemaker-forms'), '', ['response' => 403]);
        }

        try {
            if ($_FILES !== []) {
                throw new InvalidArgumentException('FORM_UPLOAD_UNSUPPORTED');
            }

            $intent = $this->text($_POST, 'intent', '', 12);

            if ($intent === 'route') {
                $enabled = $this->text($_POST, 'enabled', '', 1);

                if (!in_array($enabled, ['0', '1'], true)) {
                    throw new InvalidArgumentException('LOCAL_ROUTE_MODE_INVALID');
                }

                $revision = $this->number('revision');

                ($this->factory)()->configure($enabled === '1', $revision);
            } elseif ($intent === 'state') {
                $id = $this->text($_POST, 'form_id', '', 36);
                $state = $this->text($_POST, 'state', '', 8);
                $digest = $this->text($_POST, 'digest', '', 64);
                $generation = $this->number('generation');

                if ($this->text($_POST, 'confirm', '', 1) !== '1') {
                    throw new InvalidArgumentException('FORM_CONFIRMATION_REQUIRED');
                }

                ($this->factory)()->setState($id, $state, $generation, $digest);
            } else {
                throw new InvalidArgumentException('FORM_INTENT_INVALID');
            }
        } catch (InvalidArgumentException) {
            wp_die(esc_html__('The configuration request is invalid. Confirm the selected action and try again.', 'filemaker-forms'), '', ['response' => 400]);
        } catch (ContractViolation $e) {
            $message = match ($e->reason) {
                'INBOX_RETENTION_REQUIRED' => __('Choose an inbox retention period before enabling local delivery.', 'filemaker-forms'),
                'LOCAL_ROUTE_REQUIRED' => __('Enable local delivery before activating a form.', 'filemaker-forms'),
                'INBOX_PASSWORD_FIELD_UNSUPPORTED' => __('Forms containing password fields cannot use the local inbox.', 'filemaker-forms'),
                default => __('The form or configuration changed. Reload Forms and review it again.', 'filemaker-forms')
            };

            wp_die(esc_html($message), '', ['response' => 409]);
        } catch (Throwable) {
            wp_die(esc_html__('The configuration could not be completed or confirmed. Reload Forms before trying again.', 'filemaker-forms'), '', ['response' => 500]);
        }

        ($this->redirect)($this->url());
    }

    public function render(): void
    {
        $this->permission();
        $this->prepare();

        $url = $this->url();
        ?>
        <div class="wrap fmforms-forms">
            <h2 class="screen-reader-text"><?= esc_html__('Forms', 'filemaker-forms'); ?></h2>
            <?php if ($this->failed): ?>
                <div class="notice notice-error" role="alert">
                    <p><?= esc_html__('Form configuration is unavailable. Check the installation and reload this page.', 'filemaker-forms'); ?></p>
                </div>
            <?php else: ?>
                <div class="fmforms-table-scroll fmforms-forms-scroll">
                    <table class="widefat fmforms-forms-table">
                        <thead>
                            <tr>
                                <th scope="col"><?= esc_html__('Form', 'filemaker-forms'); ?></th>
                                <th scope="col"><?= esc_html__('Method', 'filemaker-forms'); ?></th>
                                <th scope="col"><?= esc_html__('Status', 'filemaker-forms'); ?></th>
                                <th scope="col"><?= esc_html__('Destination', 'filemaker-forms'); ?></th>
                                <th scope="col"><?= esc_html__('Actions', 'filemaker-forms'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($this->forms['rows'] === []): ?>
                                <tr>
                                    <td colspan="5"><?= esc_html__('No forms found. Import a canonical catalogue first.', 'filemaker-forms'); ?></td>
                                </tr>
                            <?php endif; ?>
                            <?php foreach ($this->forms['rows'] as $form): ?>
                                <tr<?php if ($this->targetForm === $form['id']): ?> class="fmforms-form-selected"<?php endif; ?>>
                                    <th scope="row"><?= esc_html($form['name']); ?></th>
                                    <td><?= esc_html($form['script'] ? __('Script', 'filemaker-forms') : ($form['assistant'] ? __('Assistant', 'filemaker-forms') : __('Manual', 'filemaker-forms'))); ?></td>
                                    <td>
                                        <span class="fmforms-badge <?= $form['state'] === 'active' ? 'fmforms-badge--success' : 'fmforms-badge--neutral'; ?>">
                                            <?= esc_html(match ($form['state']) {
                                                'active' => __('Active', 'filemaker-forms'),
                                                'disabled' => __('Disabled', 'filemaker-forms'),
                                                default => __('Draft', 'filemaker-forms')
                                            }); ?>
                                        </span>
                                    </td>
                                    <td><?= esc_html($form['destination_status'] !== '' ? $form['destination_status'] : __('Not configured', 'filemaker-forms')); ?></td>
                                    <td>
                                        <p>
                                            <a class="button" href="<?= esc_url(add_query_arg('target_form', $form['id'], $url).'#fmforms-destination'); ?>" <?php if ($this->targetForm === $form['id']): ?>aria-current="true"<?php endif; ?>>
                                                <?= esc_html__('Destination', 'filemaker-forms'); ?>
                                            </a>
                                        </p>
                                        <?php if ($form['assistant']): ?>
                                            <form method="post" action="<?= esc_url(SettingsNavigation::url('sources')); ?>">
                                                <input type="hidden" name="fm_intent" value="assistant">
                                                <input type="hidden" name="assistant_step" value="edit-form">
                                                <input type="hidden" name="assistant_form_id" value="<?= esc_attr($form['id']); ?>">
                                                <input type="hidden" name="_wpnonce" value="<?= esc_attr(wp_create_nonce(ScriptSourcesPage::ASSISTANT_ACTION)); ?>">
                                                <?php submit_button(__('Edit in Assistant', 'filemaker-forms'), 'secondary', 'fm_edit_assistant', false); ?>
                                            </form>
                                        <?php endif; ?>
                                        <details class="fmforms-availability">
                                            <summary><?= $form['state'] === 'active' ? esc_html__('Disable form', 'filemaker-forms') : esc_html__('Activate form', 'filemaker-forms'); ?></summary>
                                            <form method="post" action="<?= esc_url($url); ?>">
                                                <?php wp_nonce_field(self::ACTION, '_wpnonce', false); ?>
                                                <input type="hidden" name="intent" value="state">
                                                <input type="hidden" name="form_id" value="<?= esc_attr($form['id']); ?>">
                                                <input type="hidden" name="generation" value="<?= esc_attr((string) $form['generation']); ?>">
                                                <input type="hidden" name="digest" value="<?= esc_attr($form['digest']); ?>">
                                                <input type="hidden" name="state" value="<?= $form['state'] === 'active' ? 'disabled' : 'active'; ?>">
                                                <label>
                                                    <input type="checkbox" name="confirm" value="1" required>
                                                    <?= esc_html__('I have reviewed this form and its submission destination.', 'filemaker-forms'); ?>
                                                </label>
                                                <?php submit_button($form['state'] === 'active' ? __('Disable form', 'filemaker-forms') : __('Activate form', 'filemaker-forms'), 'secondary', 'submit', false); ?>
                                            </form>
                                        </details>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="fmforms-pagination">
                    <?php if ($this->after !== null): ?>
                        <a class="button" href="<?= esc_url(SettingsNavigation::url('forms')); ?>"><?= esc_html__('First page', 'filemaker-forms'); ?></a>
                    <?php endif; ?>
                    <?php if ($this->forms['next'] !== null): ?>
                        <a class="button" href="<?= esc_url(add_query_arg('forms_after', $this->forms['next'], SettingsNavigation::url('forms'))); ?>"><?= esc_html__('Next page', 'filemaker-forms'); ?></a>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
            <?php if ($this->targetForm !== null): ?>
                <?php (new FormTargetPage())->render(); ?>
            <?php else: ?>
                <p class="fmforms-empty"><?= esc_html__('Choose Destination beside a form to configure its delivery and field mapping.', 'filemaker-forms'); ?></p>
            <?php endif; ?>
        </div>
        <?php
    }

    private function number(string $key): int
    {
        $value = $this->text($_POST, $key, '', 16);

        if (preg_match('/^(?:0|[1-9][0-9]{0,15})$/D', $value) !== 1 || (int) $value > 9007199254740991) {
            throw new InvalidArgumentException('FORM_NUMBER_INVALID');
        }

        return (int) $value;
    }

    /** @param array<array-key, mixed> $input */
    private function text(array $input, string $key, string $default, int $max): string 
    {
        $value = $input[$key] ?? $default;

        if (!is_string($value) || strlen($value) > 2 * $max) {
            throw new InvalidArgumentException('FORM_INPUT_INVALID');
        }

        $value = wp_unslash($value);

        if (strlen($value) > $max || str_contains($value, "\0")) {
            throw new InvalidArgumentException('FORM_INPUT_INVALID');
        }

        return $value;
    }

    private function url(): string
    {
        $url = SettingsNavigation::url('forms');

        return $this->after === null ? $url : add_query_arg('forms_after', $this->after, $url);
    }

    private function permission(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to configure forms.', 'filemaker-forms'), '', ['response' => 403]);
        }
    }
}