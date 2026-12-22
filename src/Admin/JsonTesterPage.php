<?php
declare(strict_types=1);

namespace FileMakerForms\Admin;

use FileMakerForms\Contracts\StrictJsonDecoder;
use FileMakerForms\Json\JsonDefinitionTester;
use FileMakerForms\Security\AdminActionGuard;
use RuntimeException;

defined('ABSPATH') || exit;

final class JsonTesterPage
{
    public const SLUG = 'filemaker-forms-json-tester';
    public const ACTION = 'filemaker_forms_validate_json';
    private bool $prepared = false;
    private string $json = '';

    /**
     * @var null|array{
     *     valid: bool,
     *     forms: int,
     *     fields: int,
     *     error: null|array{code: string, path: string, offset: ?int}
     * }
     */
    private ?array $report = null;
    private readonly JsonDefinitionTester $tester;

    public function __construct(?JsonDefinitionTester $tester = null)
    {
        $this->tester = $tester ?? new JsonDefinitionTester();
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'registerMenu']);
    }

    public function registerMenu(): void
    {
        $hook = add_options_page(__('FileMaker Forms JSON Tester', 'filemaker-forms'), __('FileMaker Forms JSON Tester', 'filemaker-forms'), 'manage_options', self::SLUG, [$this, 'render']);

        if (is_string($hook)) {
            add_action('load-'.$hook, [$this, 'prepare']);
        }
    }

    public function prepare(): void
    {
        $this->requirePermission();

        if ($this->prepared) {
            return;
        }

        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if ($method === 'GET') {
            if (($_GET['example'] ?? null) === '1') {
                $this->json = $this->tester->example();
            }
        } elseif ($method === 'POST') {
            $nonce = $_POST['_wpnonce'] ?? null;

            try {
                (new AdminActionGuard())->authorize($method, fn(): bool => current_user_can('manage_options'), fn(): bool => is_string($nonce) && strlen($nonce) <= 128
                    && wp_verify_nonce($this->unslashedText(wp_unslash($nonce)), self::ACTION) !== false);
            } catch (RuntimeException) {
                wp_die(esc_html__('The validation request could not be verified.', 'filemaker-forms'), '', ['response' => 403]);
            }

            $input = $_POST['fm_forms_json'] ?? null;

            if (!is_string($input) || $_FILES !== []) {
                $this->failure('JSON_INPUT_INVALID');
            } elseif (strlen($input) > 2 * StrictJsonDecoder::MAX_BYTES) {
                $this->failure('JSON_TOO_LARGE');
            } else {
                $json = $this->unslashedText(wp_unslash($input));

                if (strlen($json) > StrictJsonDecoder::MAX_BYTES) {
                    $this->failure('JSON_TOO_LARGE');
                } else {
                    $this->json = $json;
                    $this->report = $this->tester->validate($json);
                }
            }
        } else {
            wp_die(esc_html__('This request method is not supported.', 'filemaker-forms'), '', ['response' => 405]);
        }

        if (!headers_sent()) {
            nocache_headers();
            header('Cache-Control: private, no-store, max-age=0, must-revalidate');
        }

        $this->prepared = true;
    }

    public function render(): void
    {
        $this->requirePermission();
        $this->prepare();

        $action = SettingsNavigation::url('json-tester');
        ?>
        <section class="fmforms-validator" aria-label="<?= esc_attr__('JSON Validator', 'filemaker-forms'); ?>">
            <form method="post" action="<?= esc_url($action); ?>" autocomplete="off">
                <?php wp_nonce_field(self::ACTION, '_wpnonce', false); ?>
                <div class="fmforms-validator-toolbar">
                    <a class="button" href="<?= esc_url(add_query_arg('example', '1', $action)); ?>"><?= esc_html__('Load example', 'filemaker-forms'); ?></a>
                    <button class="button button-primary" type="submit"><?= esc_html__('Validate', 'filemaker-forms'); ?></button>
                </div>
                <label for="fm_forms_json" class="screen-reader-text"><?= esc_html__('Catalogue JSON', 'filemaker-forms'); ?></label>
                <p id="fm_forms_json_help" class="description"><?= esc_html__('Paste canonical catalogue JSON. Maximum size: 1 MiB.', 'filemaker-forms'); ?></p>
                <textarea id="fm_forms_json" name="fm_forms_json" rows="20" class="large-text code" spellcheck="false" autocomplete="off" aria-describedby="fm_forms_json_help"><?= esc_textarea($this->json); ?></textarea>
            </form>
            <section class="fmforms-validator-result" aria-labelledby="fmforms-validator-result-title">
                <h2 id="fmforms-validator-result-title"><?= esc_html__('Result', 'filemaker-forms'); ?></h2>
                <?php if ($this->report === null): ?>
                    <p><?= esc_html__('Load an example or paste a catalogue, then choose Validate.', 'filemaker-forms'); ?></p>
                <?php elseif ($this->report['valid']): ?>
                    <div class="notice notice-success" role="status">
                        <p><strong><?= esc_html__('Valid structure', 'filemaker-forms'); ?></strong></p>
                        <p><?= esc_html(sprintf(__('Forms: %1$d. Fields: %2$d.', 'filemaker-forms'), $this->report['forms'], $this->report['fields'])); ?></p>
                    </div>
                    <?php if ($this->report['forms'] === 0): ?>
                        <p><?= esc_html__('Empty catalogue: validation succeeded. Nothing has been imported.', 'filemaker-forms'); ?></p>
                    <?php endif; ?>
                <?php else: ?>
                    <?php $error = $this->report['error']; ?>
                    <div class="notice notice-error" role="alert">
                        <p><?= esc_html__('The catalogue could not be validated.', 'filemaker-forms'); ?></p>
                        <?php if ($error !== null): ?>
                            <p><code><?= esc_html($error['code']); ?></code></p>
                            <?php if ($error['path'] !== ''): ?>
                                <p><code><?= esc_html($error['path']); ?></code></p>
                            <?php endif; ?>
                            <?php if ($error['offset'] !== null): ?>
                                <p><?= esc_html(sprintf(__('Byte offset: %d', 'filemaker-forms'), $error['offset'])); ?></p>
                            <?php endif; ?>
                            <?php if ($error['code'] === 'JSON_TOO_LARGE'): ?>
                                <p><?= esc_html__('The limit is 1 MiB. Oversized input is not retained in this page.', 'filemaker-forms'); ?></p>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </section>
            <p class="description"><?= esc_html__('Validation only. No import or FileMaker call.', 'filemaker-forms'); ?></p>
        </section>
        <?php
    }

    private function unslashedText(mixed $value): string
    {
        if (!is_string($value)) {
            throw new RuntimeException('JSON_INPUT_TYPE_INVALID');
        }

        return $value;
    }

    private function failure(string $code): void
    {
        $this->report = ['valid' => false, 'forms' => 0, 'fields' => 0, 'error' => ['code' => $code, 'path' => '', 'offset' => null]];
    }

    private function requirePermission(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to use this tool.', 'filemaker-forms'), '', ['response' => 403]);
        }
    }
}