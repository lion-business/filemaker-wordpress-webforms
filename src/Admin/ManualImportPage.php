<?php

declare(strict_types=1);

namespace FileMakerForms\Admin;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\ManualCatalogueWorkflow;
use FileMakerForms\Catalogue\ManualImportReviewToken;
use FileMakerForms\Catalogue\WordPressCatalogueStore;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use FileMakerForms\Json\JsonDefinitionTester;
use FileMakerForms\Security\AdminActionGuard;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type Counts from \FileMakerForms\Catalogue\SourceCatalogueImporter
 * @phpstan-import-type Change from \FileMakerForms\Catalogue\SourceCatalogueImporter
 */
final class ManualImportPage
{
    public const SLUG = 'filemaker-forms-manual-import';
    public const CREATE_ACTION = 'filemaker_forms_create_manual_source';
    public const IMPORT_ACTION = 'filemaker_forms_review_manual_import';
    /** @var Closure(): ManualCatalogueWorkflow */
    private readonly Closure $factory;
    /** @var Closure(string): never */
    private readonly Closure $redirect;
    private ?ManualCatalogueWorkflow $workflow = null;
    private bool $prepared = false;
    private string $selected = '';
    private string $json = '';
    private string $sourceName = '';
    private ?string $next = null;
    /** @var list<array{id: string, name: string, generation: int}> */
    private array $sources = [];
    /** @var null|array{id: string, name: string, generation: int} */
    private ?array $selectedSource = null;
    /** @var null|array{counts: Counts, changes: list<Change>, token: string} */
    private ?array $preview = null;
    /** @var null|array{code: string, path: string, offset: ?int} */
    private ?array $error = null;
    /** @var null|array{kind: string, counts: array<string, int>} */
    private ?array $notice = null;

    /**
     * @param (Closure(): ManualCatalogueWorkflow)|null $factory
     * @param (Closure(string): never)|null $redirect
     */
    public function __construct(?Closure $factory = null, ?Closure $redirect = null)
    {
        $this->factory = $factory ?? static function(): ManualCatalogueWorkflow {
            global $wpdb;

            return new ManualCatalogueWorkflow(new WordPressCatalogueStore(new CatalogueConnection(), new CatalogueTables($wpdb->prefix)), new ManualImportReviewToken(wp_salt('auth')), static fn(): string => wp_generate_uuid4());
        };

        $this->redirect = $redirect ?? static function(string $url): never {
            if (!wp_safe_redirect($url, 303)) {
                wp_die(esc_html__('The operation completed. Reopen Manual Import to review the source.', 'filemaker-forms'), '', ['response' => 500]);
            }

            exit;
        };
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'registerMenu']);
    }

    public function registerMenu(): void
    {
        $hook = add_options_page(__('FileMaker Forms Manual Import', 'filemaker-forms'), __('FileMaker Forms Manual Import', 'filemaker-forms'), 'manage_options', self::SLUG, [$this, 'render']);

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

        if (!in_array($method, ['GET', 'POST'], true)) {
            wp_die(esc_html__('This request method is not supported.', 'filemaker-forms'), '', ['response' => 405]);
        }

        $intent = '';

        if ($method === 'POST') {
            $intent = $_POST['fm_intent'] ?? null;

            if (!is_string($intent) || !in_array($intent, ['create', 'preview', 'apply'], true)) {
                wp_die(esc_html__('The requested operation is invalid.', 'filemaker-forms'), '', ['response' => 400]);
            }

            $this->authorize($intent);
        }

        if (!headers_sent()) {
            nocache_headers();
            header('Cache-Control: private, no-store, max-age=0, must-revalidate');
        }

        $redirect = null;
        $after = '';

        try {
            if ($method === 'GET') {
                $this->selected = $this->input($_GET, 'source', 36, true);
                $after = $this->input($_GET, 'after', 36, true);

                if (($_GET['example'] ?? null) === '1') {
                    $this->json = (new JsonDefinitionTester())->example();
                }
            } else {
                if ($_FILES !== []) {
                    throw new ContractViolation('FORM_INPUT_INVALID');
                }

                $scope = $this->actorScope();

                if ($intent === 'create') {
                    $this->sourceName = $this->input($_POST, 'fm_source_name', 764);
                    $this->selected = $this->service()->createSource($this->sourceName);
                    $redirect = $this->url($this->selected);
                    $this->flash('created', []);
                } else {
                    $this->selected = $this->input($_POST, 'fm_source_id', 36);
                    $this->json = $this->input($_POST, 'fm_forms_json', StrictJsonDecoder::MAX_BYTES);

                    if ($intent === 'preview') {
                        $this->preview = $this->service()->preview($this->selected, $this->json, get_current_blog_id(), $scope, time());
                    } else {
                        $token = $this->input($_POST, 'fm_review_token', 2048);
                        $counts = $this->service()->apply($this->selected, $this->json, $token, get_current_blog_id(), $scope, time());
                        $redirect = $this->url($this->selected);
                        $this->flash('imported', $counts);
                    }
                }
            }
        } catch (ContractViolation $e) {
            $this->error = $e->details();
        } catch (InvalidArgumentException) {
            $this->failure('FORM_INPUT_INVALID');
        } catch (Throwable) {
            $this->failure('MANUAL_OPERATION_UNCONFIRMED');
        }

        // Redirects stop processing and must remain outside the operation catch.
        if ($redirect !== null) {
            ($this->redirect)($redirect);
        }

        try {
            $listing = $this->service()->sources($after === '' ? null : $after, 20);
            $this->sources = $listing['rows'];
            $this->next = $listing['next'];

            if ($this->selected !== '') {
                $this->selectedSource = $this->service()->source($this->selected);

                if (!in_array($this->selected, array_column($this->sources, 'id'), true)) {
                    $this->sources[] = $this->selectedSource;
                }
            }
        } catch (Throwable) {
            $this->selected = '';
            $this->selectedSource = null;
            $this->preview = null;

            if ($this->error === null) {
                $this->failure('SOURCE_UNAVAILABLE');
            }
        }

        if ($method === 'GET') {
            $this->notice = $this->consumeFlash();
        }

        $this->prepared = true;
    }

    public function render(): void
    {
        $this->requirePermission();

        if (!$this->prepared) {
            $this->prepare();
        }

        $url = $this->url();
        $source = $this->selectedSource;
        $sources = $this->sources;
        $selected = $this->selected;
        $json = $this->json;
        $sourceName = $this->sourceName;
        $preview = $this->preview;
        $error = $this->error;
        $notice = $this->notice;
        $nextUrl = $this->next === null ? null : $this->url($selected).'&after='.rawurlencode($this->next);
        $exampleUrl = $this->url($selected).'&example=1';

        $labels = [
            'added' => __('Added', 'filemaker-forms'),
            'updated' => __('Updated', 'filemaker-forms'),
            'unchanged' => __('Unchanged', 'filemaker-forms'),
            'retired' => __('Retired', 'filemaker-forms'),
            'restored' => __('Restored', 'filemaker-forms')        
        ];

        require __DIR__.'/Views/manual-import.php';
    }

    private function service(): ManualCatalogueWorkflow
    {
        return $this->workflow ??= ($this->factory)();
    }

    private function url(string $source = ''): string
    {
        return SettingsNavigation::url('manual-import').($source === '' ? '' : '&source='.rawurlencode($source));
    }

    private function requirePermission(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage manual sources.', 'filemaker-forms'), '', ['response' => 403]);
        }
    }

    private function authorize(string $intent): void
    {
        $nonce = $_POST[$intent === 'create' ? 'fm_create_nonce' : 'fm_import_nonce'] ?? null;
        $action = $intent === 'create' ? self::CREATE_ACTION : self::IMPORT_ACTION;

        try {
            (new AdminActionGuard())->authorize('POST', fn(): bool => current_user_can('manage_options'), fn(): bool => is_string($nonce) && strlen($nonce) <= 128 && wp_verify_nonce($this->plain(wp_unslash($nonce)), $action) !== false);
        } catch (RuntimeException) {
            wp_die(esc_html__('The request could not be verified.', 'filemaker-forms'), '', ['response' => 403]);
        }
    }

    /** @param array<string, mixed> $data */
    private function input(array $data, string $key, int $max, bool $optional = false): string
    {
        $raw = $data[$key] ?? ($optional ? '' : null);

        if (!is_string($raw)) {
            throw new ContractViolation('FORM_INPUT_INVALID');
        }

        if (strlen($raw) > 2 * $max) {
            throw new ContractViolation($key === 'fm_forms_json' ? 'JSON_TOO_LARGE' : 'FORM_INPUT_INVALID');
        }

        $value = $this->plain(wp_unslash($raw));

        if (strlen($value) > $max) {
            throw new ContractViolation($key === 'fm_forms_json' ? 'JSON_TOO_LARGE' : 'FORM_INPUT_INVALID');
        }

        if (str_contains($value, "\0") || preg_match('//u', $value) !== 1) {
            throw new ContractViolation('FORM_INPUT_INVALID');
        }

        if (in_array($key, ['source', 'after', 'fm_source_id'], true) && $value !== '' && !CanonicalFormRecord::isUuid($value)) {
            throw new ContractViolation('SOURCE_ID_INVALID');
        }

        return $value;
    }

    private function plain(mixed $value): string
    {
        if (!is_string($value)) {
            throw new RuntimeException('FORM_INPUT_TYPE_INVALID');
        }

        return $value;
    }

    private function actorScope(): string
    {
        $user = get_current_user_id();
        $session = wp_get_session_token();

        if ($user < 1 || $session === '') {
            throw new RuntimeException('ADMIN_SESSION_REQUIRED');
        }

        return hash('sha256', json_encode([get_current_blog_id(), $user, $session], JSON_THROW_ON_ERROR));
    }

    private function failure(string $code): void
    {
        $this->error = ['code' => $code, 'path' => '', 'offset' => null];
    }

    /** @param array<string, int> $counts */
    private function flash(string $kind, array $counts): void
    {
        try {
            set_transient('fm_forms_manual_notice_'.hash('sha256', $this->actorScope()), ['source' => $this->selected, 'kind' => $kind, 'counts' => $counts], 900);
        } catch (Throwable) {
            // Notice failure must not misreport a committed import as failed.
        }
    }

    /** @return null|array{kind: string, counts: array<string, int>} */
    private function consumeFlash(): ?array
    {
        try {
            $key = 'fm_forms_manual_notice_'.hash('sha256', $this->actorScope());
            $value = get_transient($key);

            if (!is_array($value)) {
                return null;
            }

            delete_transient($key);

            if (($value['source'] ?? null) !== $this->selected) {
                return null;
            }

            if (($value['kind'] ?? null) === 'created') {
                return ['kind' => 'created', 'counts' => []];
            }

            if (($value['kind'] ?? null) !== 'imported' || !is_array($value['counts'] ?? null)) {
                return null;
            }

            $counts = [];

            foreach (['added', 'updated', 'unchanged', 'retired', 'restored', 'generation'] as $name) {
                $number = $value['counts'][$name] ?? null;

                if (!is_int($number) || $number < 0) {
                    return null;
                }

                $counts[$name] = $number;
            }

            return ['kind' => 'imported', 'counts' => $counts];
        } catch (Throwable) {
            return null;
        }
    }
}