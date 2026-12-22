<?php

declare(strict_types=1);

namespace FileMakerForms\Admin;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Security\AdminActionGuard;
use FileMakerForms\Submission\LocalInboxReader;
use FileMakerForms\Submission\LocalInboxSettings;
use FileMakerForms\Submission\SubmissionTables;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type Detail from LocalInboxReader
 * @phpstan-import-type Summary from LocalInboxReader
 */
final class LocalInboxPage
{
    public const ACTION = 'filemaker_forms_inbox';
    /** @var Closure(): LocalInboxReader */
    private Closure $factory;
    /** @var Closure(string): never */
    private Closure $redirect;
    /** @var Closure(): int */
    private Closure $clock;
    private LocalInboxSettings $settings;
    private bool $prepared = false;
    private bool $failed = false;
    private ?int $days = null;
    private int $page = 1;
    private string $state = 'stored';
    private string $form = '';
    private string $from = '';
    private string $to = '';
    private string $selected = '';
    private string $notice = '';
    /** @var array{items: list<Summary>, more: bool} */
    private array $listing = ['items' => [], 'more' => false];
    /** @var ?Detail */
    private ?array $detail = null;

    /**
     * @param (Closure(): LocalInboxReader)|null $factory
     * @param (Closure(string): never)|null $redirect
     * @param (Closure(): int)|null $clock
     */
    public function __construct(?Closure $factory = null, ?Closure $redirect = null, ?Closure $clock = null) 
    {
        $this->factory = $factory ?? static function(): LocalInboxReader {
            global $wpdb;

            return new LocalInboxReader(new CatalogueConnection(), new SubmissionTables($wpdb->prefix));
        };

        $this->redirect = $redirect ?? static function(string $url): never {
            if (!wp_safe_redirect($url, 303)) {
                wp_die(esc_html__('Reopen the local inbox to review the operation.', 'filemaker-forms'), '', ['response' => 500]);
            }

            exit;
        };

        $this->clock = $clock ?? static fn (): int => time();
        $this->settings = new LocalInboxSettings();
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
            $this->state = $this->text($_GET, 'state', 'stored', 12);
            $this->form = $this->text($_GET, 'form', '', 36);
            $this->from = $this->text($_GET, 'from', '', 10);
            $this->to = $this->text($_GET, 'to', '', 10);
            $this->selected = $this->text($_GET, 'entry', '', 36);

            $page = $this->text($_GET, 'inbox_page', '1', 4);

            if (preg_match('/^[1-9][0-9]{0,3}$/D', $page) !== 1 || ($this->selected !== '' && !CanonicalFormRecord::isUuid($this->selected))) {
                throw new InvalidArgumentException('INBOX_QUERY_INVALID');
            }

            $this->page = (int) $page;
            $this->days = $this->settings->days();
            $reader = ($this->factory)();
            $now = ($this->clock)();

            $this->listing = $reader->listing(get_current_blog_id(), $this->page, $this->state, $this->form, $this->from, $this->to, $now);

            if ($this->selected !== '') {
                $this->detail = $reader->detail(get_current_blog_id(), $this->selected, $now);
            }
        } catch (InvalidArgumentException) {
            wp_die(esc_html__('The inbox filters or entry reference are invalid.', 'filemaker-forms'), '', ['response' => 400]);
        } catch (Throwable) {
            $this->failed = true;
            $this->listing = ['items' => [], 'more' => false];
            $this->detail = null;
        }

        $notice = get_transient('fm_forms_inbox_notice_'.get_current_user_id());

        if (is_string($notice) && in_array($notice, ['retention', 'erased'], true)) {
            $this->notice = $notice;

            delete_transient('fm_forms_inbox_notice_'.get_current_user_id());
        }

        $this->prepared = true;
    }

    private function mutate(): void
    {
        try {
            $intent = $this->text($_POST, 'intent', '', 16);
            $id = $this->text($_POST, 'request_id', '', 36);

            if ($_FILES !== [] || !in_array($intent, ['retention', 'erase'], true) || ($intent === 'erase' && !CanonicalFormRecord::isUuid($id))) {
                throw new InvalidArgumentException('INBOX_ACTION_INVALID');
            }
        } catch (InvalidArgumentException) {
            wp_die(esc_html__('The inbox request is invalid.', 'filemaker-forms'), '', ['response' => 400]);
        }

        $action = self::ACTION.":$intent".($intent === 'erase' ? ':'.$id : '');
        $nonce = $_POST['_wpnonce'] ?? null;

        try {
            (new AdminActionGuard())->authorize('POST', static fn(): bool => current_user_can('manage_options'), 
                static fn(): bool => is_string($nonce) && strlen($nonce) <= 128 && in_array(wp_verify_nonce((string) wp_unslash($nonce), $action), [1, 2], true));
        } catch (RuntimeException) {
            wp_die(esc_html__('The inbox request could not be verified.', 'filemaker-forms'), '', ['response' => 403]);
        }

        try {
            if ($intent === 'retention') {
                $days = $this->text($_POST, 'days', '', 3);

                if (!in_array($days, ['0', '30', '90', '365'], true)) {
                    throw new InvalidArgumentException('INBOX_RETENTION_INVALID');
                }

                $this->settings->save((int) $days);
            } else {
                if ($this->text($_POST, 'confirm', '', 1) !== '1') {
                    throw new InvalidArgumentException('INBOX_CONFIRMATION_REQUIRED');
                }

                ($this->factory)()->erase(get_current_blog_id(), $id, ($this->clock)());
            }
        } catch (InvalidArgumentException) {
            wp_die(esc_html__('Choose a valid retention period or confirm deletion.', 'filemaker-forms'), '', ['response' => 400]);
            
        } catch (Throwable) {
            wp_die(esc_html__('The inbox operation could not be completed or confirmed. Reload the inbox before trying again.', 'filemaker-forms'), '', ['response' => 500]);

        }

        set_transient('fm_forms_inbox_notice_'.get_current_user_id(), $intent === 'retention' ? 'retention' : 'erased', 60);

        ($this->redirect)(SettingsNavigation::url('inbox'));
    }

    public function render(): void
    {
        $this->permission();
        $this->prepare();

        $url = SettingsNavigation::url('inbox');

        $choices = [
            30 => __('30 days', 'filemaker-forms'),
            90 => __('90 days', 'filemaker-forms'),
            365 => __('365 days', 'filemaker-forms'),
            0 => __('Keep until manually deleted', 'filemaker-forms'),
        ];
        ?>
        <div class="wrap">
            <h1><?= esc_html__('Local inbox', 'filemaker-forms'); ?></h1>
            <?php if ($this->failed): ?>
                <div class="notice notice-error" role="alert">
                    <p><?= esc_html__('The local inbox is unavailable. Check the installation and reload this page.', 'filemaker-forms'); ?></p>
                </div>
            <?php else: ?>
                <?php if ($this->notice !== ''): ?>
                    <div class="notice notice-success" role="status">
                        <p><?= $this->notice === 'retention' ? esc_html__('Retention saved for new entries.', 'filemaker-forms') : esc_html__('The entry was deleted or was already unavailable.', 'filemaker-forms'); ?></p>
                    </div>
                <?php endif; ?>
                <h2><?= esc_html__('Retention for new entries', 'filemaker-forms'); ?></h2>
                <form method="post" action="<?= esc_url($url); ?>">
                    <input type="hidden" name="intent" value="retention">
                    <?php wp_nonce_field(self::ACTION.':retention', '_wpnonce', false); ?>
                    <label for="fm-inbox-days"><?= esc_html__('Keep answers for', 'filemaker-forms'); ?></label>
                    <select id="fm-inbox-days" name="days" required>
                        <option value="" disabled<?= $this->days === null ? ' selected' : ''; ?>><?= esc_html__('Choose explicitly', 'filemaker-forms'); ?></option>
                        <?php foreach ($choices as $days => $label): ?>
                            <option value="<?= esc_attr((string) $days); ?>"<?= $this->days === $days ? ' selected' : ''; ?>><?= esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php submit_button(__('Save retention', 'filemaker-forms'), 'secondary', 'submit', false); ?>
                </form>
                <p><?= esc_html__('Existing expiry dates stay unchanged. Local submissions remain unavailable until their delivery configuration is enabled.', 'filemaker-forms'); ?></p>
                <p><?= esc_html__('Deactivation or uninstall preserves local answers and stops automatic retention cleanup. Delete unwanted local entries before removing the plugin. Uninstall removes saved FileMaker credentials; reinstalling requires entering them again.', 'filemaker-forms'); ?></p>
                <h2><?= esc_html__('Entries', 'filemaker-forms'); ?></h2>
                <form method="get" action="<?= esc_url(admin_url('options-general.php')); ?>">
                    <input type="hidden" name="page" value="filemaker-forms">
                    <input type="hidden" name="tab" value="inbox">
                    <p>
                        <label for="fm-inbox-state"><?= esc_html__('Status', 'filemaker-forms'); ?></label>
                        <select id="fm-inbox-state" name="state">
                            <option value="stored"<?= $this->state === 'stored' ? ' selected' : ''; ?>><?= esc_html__('Stored answers', 'filemaker-forms'); ?></option>
                            <option value="erased"<?= $this->state === 'erased' ? ' selected' : ''; ?>><?= esc_html__('Deleted markers', 'filemaker-forms'); ?></option>
                        </select>
                        <label for="fm-inbox-form"><?= esc_html__('Form ID', 'filemaker-forms'); ?></label>
                        <input id="fm-inbox-form" name="form" value="<?= esc_attr($this->form); ?>" maxlength="36" dir="ltr">
                    </p>
                    <p>
                        <label for="fm-inbox-from"><?= esc_html__('From date (UTC)', 'filemaker-forms'); ?></label>
                        <input id="fm-inbox-from" type="date" name="from" value="<?= esc_attr($this->from); ?>">
                        <label for="fm-inbox-to"><?= esc_html__('Through date (UTC)', 'filemaker-forms'); ?></label>
                        <input id="fm-inbox-to" type="date" name="to" value="<?= esc_attr($this->to); ?>">
                        <?php submit_button(__('Filter entries', 'filemaker-forms'), 'secondary', 'submit', false); ?>
                    </p>
                </form>
                <table class="widefat striped">
                    <caption class="screen-reader-text"><?= esc_html__('Local submissions', 'filemaker-forms'); ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?= esc_html__('Received (UTC)', 'filemaker-forms'); ?></th>
                            <th scope="col"><?= esc_html__('Form', 'filemaker-forms'); ?></th>
                            <th scope="col"><?= esc_html__('Request', 'filemaker-forms'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($this->listing['items'] === []): ?>
                            <tr>
                                <td colspan="3"><?= esc_html__('No entries match these filters.', 'filemaker-forms'); ?></td>
                            </tr>
                        <?php endif; ?>
                        <?php foreach ($this->listing['items'] as $item): ?>
                            <tr>
                                <td><?= esc_html(gmdate('Y-m-d H:i:s', $item['received_at'])); ?></td>
                                <td><?= $item['state'] === 'erased' ? esc_html__('Deleted entry', 'filemaker-forms') : esc_html($item['name']); ?></td>
                                <td>
                                    <a href="<?= esc_url(add_query_arg('entry', $item['request_id'], $this->listUrl($this->page))); ?>">
                                        <code dir="ltr"><?= esc_html($item['request_id']); ?></code>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <p>
                    <?php if ($this->page > 1): ?>
                        <a class="button" href="<?= esc_url($this->listUrl($this->page - 1)); ?>"><?= esc_html__('Previous page', 'filemaker-forms'); ?></a>
                    <?php endif; ?>
                    <?php if ($this->listing['more'] && $this->page < 9999): ?>
                        <a class="button" href="<?= esc_url($this->listUrl($this->page + 1)); ?>"><?= esc_html__('Next page', 'filemaker-forms'); ?></a>
                    <?php endif; ?>
                </p>
                <?php if ($this->selected !== ''): ?>
                    <h2><?= esc_html__('Entry details', 'filemaker-forms'); ?></h2>
                    <?php if ($this->detail === null): ?>
                        <p role="status"><?= esc_html__('This entry is unavailable or has expired.', 'filemaker-forms'); ?></p>
                    <?php elseif ($this->detail['summary']['state'] === 'erased'): ?>
                        <p><?= esc_html__('The answers and form snapshot have been deleted. Only a temporary replay marker remains.', 'filemaker-forms'); ?></p>
                    <?php else: $item = $this->detail['summary']; ?>
                        <h3><?= esc_html($item['name']); ?></h3>
                        <p>
                            <code dir="ltr"><?= esc_html($item['form_id']); ?></code>
                            - <?= esc_html__('Revision', 'filemaker-forms'); ?> 
                            <?= esc_html((string) $this->detail['revision']); ?>
                        </p>
                        <p>
                            <?= esc_html__('Expires (UTC)', 'filemaker-forms'); ?>: 
                            <?= $item['expires_at'] === 0 ? esc_html__('Manual deletion only', 'filemaker-forms') : esc_html(gmdate('Y-m-d H:i:s', $item['expires_at'])); ?>
                        </p>
                        <dl>
                            <?php foreach ($this->detail['answers'] as $answer): ?>
                                <dt><strong><?= esc_html($answer['label']); ?></strong></dt>
                                <dd><pre style="white-space:pre-wrap;overflow-wrap:anywhere"><?= esc_html($answer['value']); ?></pre></dd>
                            <?php endforeach; ?>
                        </dl>
                        <form method="post" action="<?= esc_url($url); ?>">
                            <input type="hidden" name="intent" value="erase">
                            <input type="hidden" name="request_id" value="<?= esc_attr($item['request_id']); ?>">
                            <?php wp_nonce_field(self::ACTION.':erase:'.$item['request_id'], '_wpnonce', false); ?>
                            <p>
                                <label>
                                    <input type="checkbox" name="confirm" value="1" required>
                                    <?= esc_html__('Permanently delete these local answers and their form snapshot.', 'filemaker-forms'); ?>
                                </label>
                            </p>
                            <?php submit_button(__('Delete local entry', 'filemaker-forms'), 'delete'); ?>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    private function listUrl(int $page): string
    {
        return add_query_arg(['state' => $this->state, 'form' => $this->form, 'from' => $this->from, 'to' => $this->to, 'inbox_page' => $page], SettingsNavigation::url('inbox'));
    }

    /** @param array<array-key, mixed> $input */
    private function text(array $input, string $key, string $default, int $max): string 
    {
        $value = $input[$key] ?? $default;

        if (!is_string($value) || strlen($value) > 2 * $max) {
            throw new InvalidArgumentException('INBOX_INPUT_INVALID');
        }

        $value = wp_unslash($value);

        if (strlen($value) > $max || str_contains($value, "\0")) {
            throw new InvalidArgumentException('INBOX_INPUT_INVALID');
        }

        return $value;
    }

    private function permission(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access the local inbox.', 'filemaker-forms'), '', ['response' => 403]);
        }
    }
}