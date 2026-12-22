<?php

declare(strict_types=1);

namespace FileMakerForms\Admin;

use Closure;
use Error;
use FileMakerForms\Catalogue\AssistantFormCreator;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\ScriptImportWorkflow;
use FileMakerForms\Catalogue\ScriptSourceAdminWorkflow;
use FileMakerForms\Catalogue\ScriptSourceStore;
use FileMakerForms\Catalogue\SourceCatalogueImporter;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Connections\ConnectionDiscovery;
use FileMakerForms\Connections\OdbcSettings;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use FileMakerForms\Security\AdminActionGuard;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Throwable;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type Source from ScriptSourceStore
 * @phpstan-import-type Counts from SourceCatalogueImporter
 * @phpstan-type Services array{
 *     configuration: ScriptSourceAdminWorkflow,
 *     imports: ScriptImportWorkflow,
 *     db: CatalogueConnection,
 *     tables: CatalogueTables
 * }
 * @phpstan-type ListedSource array{name: string, url: string}
 */
final class ScriptSourcesPage
{
    /** @var Closure(): Services */
    private readonly Closure $factory;
    /** @var Closure(string): never */
    private readonly Closure $redirect;
    /** @var Services|null */
    private ?array $services = null;
    /** @var list<ListedSource> */
    private array $listing = [];
    /** @var Source|null */
    private ?array $source = null;
    /** @var Counts|null */
    private ?array $syncResult = null;
    private bool $prepared = false;
    private bool $available = false;
    private ?string $next = null;
    private ?string $error = null;
    public const ASSISTANT_ACTION = 'filemaker_forms_assistant_discovery';
    /**
     * @var array{
     *     connection: string,
     *     database: string,
     *     files: list<string>,
     *     layouts: list<string>,
     *     layout: string,
     *     fields: list<array{name: string, type: string, required: bool, max_length: string, choices: string}>
     * }
     */
    private array $assistant = ['connection' => '', 'database' => '', 'files' => [], 'layouts' => [], 'layout' => '', 'fields' => []];
    private string $assistantFormId = '';
    private int $assistantFormRevision = 0;
    private string $assistantFormName = '';

    /**
     * @var array<string, array{
     *     label: string,
     *     type: string,
     *     required: bool,
     *     max_length: string,
     *     choices: string,
     *     default_enabled: bool,
     *     default_value: string
     * }>
     */
    private array $assistantSavedFields = [];

    /**
     * @param (Closure(): Services)|null $factory
     * @param (Closure(string): never)|null $redirect
     */
    public function __construct(?Closure $factory = null, ?Closure $redirect = null)
    {
        $this->factory = $factory ?? static function(): array {
            global $wpdb;

            $db = new CatalogueConnection();
            $tables = new CatalogueTables($wpdb->prefix);

            return [
                'configuration' => new ScriptSourceAdminWorkflow(static fn(): ScriptSourceStore => new ScriptSourceStore($db, $tables)),
                'imports' => new ScriptImportWorkflow($db, $tables, wp_salt('auth')),
                'db' => $db,
                'tables' => $tables
            ];
        };

        $this->redirect = $redirect ?? static function(string $url): never {
            if (!wp_safe_redirect($url, 303)) {
                wp_die(esc_html__('Reopen Sync forms to check the saved settings.', 'filemaker-forms'), '', ['response' => 500]);
            }

            exit;
        };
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
        $nonce = '';

        if ($method === 'POST') {
            $rawIntent = $_POST['fm_intent'] ?? null;

            if (!is_string($rawIntent) || !in_array($rawIntent, ['save', 'sync', 'assistant'], true)) {
                wp_die(esc_html__('The requested operation is invalid.', 'filemaker-forms'), '', ['response' => 400]);
            }

            $intent = $rawIntent;
            $nonce = $this->authorize($intent);
        }

        if (!headers_sent()) {
            nocache_headers();
            header('Cache-Control: private, no-store, max-age=0, must-revalidate');
        }

        $selected = '';
        $after = '';
        $redirect = null;

        try {
            if ($method === 'POST' && $_FILES !== []) {
                throw new RuntimeException('SOURCE_INPUT_INVALID');
            }

            if ($intent === 'assistant') {
                $redirect = $this->discoverAssistant();
            } elseif ($method === 'POST') {
                $id = $this->input($_POST, 'id', 36);
                $this->validateId($id);
                $selected = $id;
                $generation = $this->input($_POST, 'generation', 16);

                if ($intent === 'save') {
                    $saved = $this->service()['configuration']->save('POST', $nonce, [
                        'id' => $selected,
                        'generation' => $generation,
                        'name' => $this->input($_POST, 'name', 764),
                        'connection_id' => $this->input($_POST, 'connection_id', 36),
                        'database' => $this->input($_POST, 'database', 255),
                        'layout' => $this->input($_POST, 'layout', 255, true),
                        'script' => $this->input($_POST, 'script', 255),
                        'parameter_set' => '0',
                        'parameter' => '',
                        'format' => 'canonical',
                        'legacy_locale' => ''
                    ]);

                    $redirect = $this->url($saved['id']);
                } else {
                    if ($selected === '') {
                        throw new RuntimeException('SOURCE_ID_INVALID');
                    }

                    $this->syncResult = $this->service()['imports']->sync('POST', $nonce, $selected, $this->generation($generation));
                }
            } else {
                $id = $this->input($_GET, 'source', 36, true);
                $cursor = $this->input($_GET, 'after', 36, true);

                $this->validateId($id);
                $this->validateId($cursor);

                $selected = $id;
                $after = $cursor;
            }
        } catch (ContractViolation $e) {
            $this->error = $intent === 'assistant' ? __("The form could not be saved. Check the field settings. Error: {$e->reason}", 'filemaker-forms') : __('The catalogue operation could not be completed.', 'filemaker-forms');

        } catch (InvalidArgumentException $e) {
            $this->error = match ($e->getMessage()) {
                'SCRIPT_SOURCE_LAYOUT_REQUIRED' => __('Choose a layout for a Data API script setup.', 'filemaker-forms'),
                'ODATA_SCRIPT_CONFIGURATION_INVALID' => __('For OData, leave Layout empty and use a script name beginning with a letter or underscore and containing only letters, digits and underscores.', 'filemaker-forms'),
                default => __('Check the script setup fields before saving.', 'filemaker-forms')
            };

        } catch (Throwable) {
            $this->error = $intent === 'assistant' ? __("FileMaker discovery failed. Check the connection and the account's access to the selected file or layout.", 'filemaker-forms')
                : __('The operation could not be confirmed. Check the saved script settings and FileMaker connection before trying again.', 'filemaker-forms');
        }

        if ($redirect !== null) {
            ($this->redirect)($redirect);
        }

        try {
            $configuration = $this->service()['configuration'];
            $page = $configuration->page($after === '' ? null : $after);

            foreach ($page['items'] as $item) {
                if ($item['definition']->format === 'canonical') {
                    $this->listing[] = ['name' => $item['name'], 'url' => $this->url($item['id'])];
                }
            }

            $this->next = $page['next'];

            if ($selected !== '') {
                $source = $configuration->find($selected);

                if ($source === null || $source['definition']->format !== 'canonical') {
                    throw new RuntimeException('SOURCE_UNAVAILABLE');
                }

                $this->source = $source;
            }

            $this->available = true;
        } catch (Throwable) {
            $this->error ??= __('The requested script setup is unavailable.', 'filemaker-forms');
        }

        $this->prepared = true;
    }

    public function render(): void
    {
        $this->prepare();

        $source = $this->source;
        $definition = $source['definition'] ?? null;
        $fields = ['name' => $source['name'] ?? '', 'connection_id' => $definition->connectionId ?? '', 'database' => $definition->database ?? '', 'layout' => $definition->layout ?? '', 'script' => $definition->script ?? ''];
        $labels = ['name' => __('Setup name', 'filemaker-forms'), 'connection_id' => __('Connection', 'filemaker-forms'), 'database' => __('FileMaker database', 'filemaker-forms'), 'layout' => __('Layout (Data API only)', 'filemaker-forms'), 'script' => __('Script', 'filemaker-forms')];
        $url = $this->url();
        $listing = $this->listing;
        $nextUrl = $this->next === null ? null : $url.'&after='.rawurlencode($this->next);
        $error = $this->error;
        $available = $this->available;
        $syncResult = $this->syncResult;
        $connections = [];

        if ($available) {
            try {
                $connections = $this->connectionOptions();
            } catch (Throwable) {
                $error ??= __('Saved connections could not be loaded.', 'filemaker-forms');
                $available = false;
            }
        }

        $assistantConnections = $connections;
        $scriptConnections = array_values(array_filter($connections, static fn($connection): bool => $connection['connector'] !== 'odbc'));
        $scriptConnector = 'data_api';

        if ($source !== null) {
            foreach ($connections as $connection) {
                if ($connection['id'] === $definition->connectionId) {
                    $scriptConnector = $connection['connector'];
                    break;
                }
            }
        }

        if ($source !== null && $scriptConnector === 'odata') {
            unset($fields['layout']);
        }

        $assistant = $this->assistant;
        $assistantFormId = $this->assistantFormId;
        $assistantFormRevision = $this->assistantFormRevision;
        $assistantFormName = $this->assistantFormName;
        $assistantSavedFields = $this->assistantSavedFields;
        $method = ($_GET['method'] ?? null) === 'script' ? 'script' : 'assistant';

        if ($source !== null || in_array($_POST['fm_intent'] ?? null, ['save', 'sync'], true)) {
            $method = 'script';
        }
        
        if (($_POST['fm_intent'] ?? null) === 'assistant') {
            $method = 'assistant';
        }

        require __DIR__.'/Views/script-sources.php';
    }

    private function discoverAssistant(): ?string
    {
        $step = $this->input($_POST, 'assistant_step', 11);

        if (!in_array($step, ['files', 'layouts', 'fields', 'edit-form', 'save-form'], true)) {
            throw new RuntimeException('ASSISTANT_SELECTION_INVALID');
        }

        $formId = $this->input($_POST, 'assistant_form_id', 36, true);

        if (($step === 'edit-form' && $formId === '') || ($formId !== '' && (!in_array($step, ['edit-form', 'save-form'], true) || !CanonicalFormRecord::isUuid($formId)))) {
            throw new RuntimeException('ASSISTANT_SELECTION_INVALID');
        }

        $services = $this->service();
        $store = new ConnectionStore($services['db'], $services['tables']->prefix);
        $creator = new AssistantFormCreator($services['db'], $services['tables']);
        $siteId = get_current_blog_id();
        $edit = $formId === '' ? null : $creator->load($formId);
        $expectedRevision = null;

        if ($edit !== null) {
            $expectedRevision = $step === 'edit-form' ? $edit['record']->revision : $this->generation($this->input($_POST, 'assistant_form_revision', 16));

            if ($edit['record']->revision !== $expectedRevision) {
                throw new ContractViolation('ASSISTANT_FORM_CHANGED');
            }

            $this->loadAssistantFieldSettings($edit['record'], $edit['field_map']);
        }

        $connectionId = $edit['connection'] ?? $this->input($_POST, 'connection_id', 36);

        if (!CanonicalFormRecord::isUuid($connectionId)) {
            throw new RuntimeException('ASSISTANT_SELECTION_INVALID');
        }
        $connection = $store->find($siteId, $connectionId);

        if ($connection === null || !$connection['enabled'] || !$connection['has_credentials']) {
            throw new RuntimeException('CONNECTION_UNAVAILABLE');
        }

        $discovery = new ConnectionDiscovery($store);
        $revision = $connection['revision'];

        if ($step === 'files') {
            $this->assistant['files'] = $discovery->files($siteId, $connectionId, $revision);
            $this->assistant['connection'] = $connectionId;

            return null;
        }

        $database = $edit['database'] ?? $this->input($_POST, 'database', 255);

        if ($step === 'layouts') {
            $this->assistant['layouts'] = $discovery->layouts($siteId, $connectionId, $revision, $database);
            $this->assistant['connection'] = $connectionId;
            $this->assistant['database'] = $database;

            return null;
        }

            $layout = $edit['layout'] ?? $this->input($_POST, 'layout', 255);
            $metadata = $discovery->layoutMetadata($siteId, $connectionId, $revision, $database, $layout);

            $this->assistant['connection'] = $connectionId;
            $this->assistant['database'] = $database;
            $this->assistant['layout'] = $layout;
            $this->assistant['fields'] = $creator->fields($metadata);

            if ($step === 'fields' || $step === 'edit-form') {
                return null;
            }

            $rows = $_POST['assistant_fields'] ?? null;

            if (!is_array($rows) || ($_POST['assistant_complete'] ?? null) !== '1') {
                throw new ContractViolation('ASSISTANT_FIELD_INPUT_INCOMPLETE');
            }

            try {
                $creator->create($siteId, $connectionId, $revision, $database, $layout, $metadata, $this->input($_POST, 'assistant_name', 255), wp_unslash($rows), $formId === '' ? null : $formId, $expectedRevision,
                    $connection['connector']);
            } catch (ContractViolation $e) {
                // The existing handler displays the field validation error.
                throw $e;
            } catch (Throwable $e) {
                $code = match ($e->getMessage()) {
                    'ASSISTANT_SOURCE_SAVE_FAILED' => 'ASSISTANT_SOURCE_SAVE_FAILED',
                    'CATALOGUE_DATABASE_FAILED' => 'CATALOGUE_DATABASE_FAILED',
                    'CATALOGUE_COMMIT_UNCONFIRMED' => 'CATALOGUE_COMMIT_UNCONFIRMED',
                    'SOURCE_INPUT_INVALID' => 'SOURCE_INPUT_INVALID',
                    default => $e instanceof Error ? 'ASSISTANT_PHP_ERROR' : 'ASSISTANT_SAVE_FAILED'
                };

                $this->error = __('FileMaker fields were loaded, but WordPress could not confirm the draft save. Error: '.$code, 'filemaker-forms');

                return null;
            }

            return SettingsNavigation::url('forms');

    }

    /** @return Services */
    private function service(): array
    {
        return $this->services ??= ($this->factory)();
    }

    private function loadAssistantFieldSettings(CanonicalFormRecord $record, stdClass $fieldMap): void 
    {
        $definition = (new StrictJsonDecoder())->decode($record->definitionJson);

        if (!$definition instanceof stdClass || !(($definition->name ?? null) instanceof stdClass) || !is_string($definition->name->en_US ?? null) || !is_array($definition->fields ?? null)) {
            throw new ContractViolation('ASSISTANT_CONFIGURATION_INVALID');
        }

        $this->assistantFormId = $record->id;
        $this->assistantFormRevision = $record->revision;
        $this->assistantFormName = $definition->name->en_US;

        foreach ($definition->fields as $field) {
            if (!$field instanceof stdClass || !is_string($field->key ?? null) || !is_string($field->type ?? null) || !(($field->label ?? null) instanceof stdClass) || !is_string($field->label->en_US ?? null)) {
                throw new ContractViolation('ASSISTANT_CONFIGURATION_INVALID');
            }

            $remote = $fieldMap->{$field->key} ?? null;

            if (!is_string($remote)) {
                throw new ContractViolation('ASSISTANT_CONFIGURATION_INVALID');
            }

            $lines = [];
            $options = $field->options ?? [];

            if (!is_array($options)) {
                throw new ContractViolation('ASSISTANT_CONFIGURATION_INVALID');
            }

            foreach ($options as $option) {
                if (!$option instanceof stdClass || !is_string($option->value ?? null) || !(($option->label ?? null) instanceof stdClass) || !is_string($option->label->en_US ?? null)) {
                    throw new ContractViolation('ASSISTANT_CONFIGURATION_INVALID');
                }

                $label = $option->label->en_US;
                $lines[] = $option->value === $label ? $option->value : $option->value."\t".$label;
            }

            $validation = $field->validation ?? null;
            $maxLength = $validation instanceof stdClass ? ($validation->max_length ?? null) : null;
            
            $defaultEnabled = property_exists($field, 'default');
            $default = $field->default ?? '';

            if (is_array($default)) {
                foreach ($default as $value) {
                    if (!is_string($value)) {
                        throw new ContractViolation('ASSISTANT_CONFIGURATION_INVALID');
                    }
                }

                $defaultValue = implode("\n", $default);

            } elseif (is_string($default) || is_int($default) || is_float($default)) {
                $defaultValue = (string) $default;

            } else {
                throw new ContractViolation('ASSISTANT_CONFIGURATION_INVALID');
            }

            $this->assistantSavedFields[$remote] = [
                'label' => $field->label->en_US,
                'type' => $field->type,
                'required' => ($field->required ?? false) === true,
                'max_length' => is_int($maxLength) ? (string) $maxLength : '',
                'choices' => implode("\n", $lines),
                'default_enabled' => $defaultEnabled,
                'default_value' => $defaultValue
            ];
        }
    }

    /**
     * @return list<array{
     *     id: string,
     *     name: string,
     *     base_url: string,
     *     connector: string
     * }>
    */
    private function connectionOptions(): array
    {
        $services = $this->service();
        $store = new ConnectionStore($services['db'], $services['tables']->prefix);
        $after = null;
        $options = [];

        do {
            $page = $store->page(get_current_blog_id(), $after);

            foreach ($page['items'] as $connection) {
                $options[] = [
                    'id' => $connection['id'], 
                    'name' => $connection['name'], 
                    'base_url' => $connection['connector'] === 'odbc' ? OdbcSettings::label($connection['base_url']) : $connection['base_url'], 
                    'connector' => $connection['connector']
                ];
            }

            $after = $page['next'];
        } while ($after !== null);

        return $options;
    }

    private function generation(string $value): int
    {
        if (preg_match('/^(?:0|[1-9][0-9]{0,15})$/D', $value) !== 1 || (strlen($value) === 16 && strcmp($value, '9007199254740991') >= 0)) {
            throw new RuntimeException('SOURCE_GENERATION_INVALID');
        }

        return (int) $value;
    }

    private function validateId(string $id): void
    {
        if ($id !== '' && !CanonicalFormRecord::isUuid($id)) {
            throw new RuntimeException('SOURCE_ID_INVALID');
        }
    }

    /** @param array<string, mixed> $data */
    private function input(array $data, string $key, int $limit, bool $optional = false): string 
    {
        $raw = $data[$key] ?? ($optional ? '' : null);

        if (!is_string($raw) || strlen($raw) > 2 * $limit) {
            throw new RuntimeException('SOURCE_INPUT_INVALID');
        }

        $value = wp_unslash($raw);

        if (strlen($value) > $limit || str_contains($value, "\0") || preg_match('//u', $value) !== 1) {
            throw new RuntimeException('SOURCE_INPUT_INVALID');
        }

        return $value;
    }

    private function authorize(string $intent): string
    {
        $action = match ($intent) {
            'save' => ScriptSourceAdminWorkflow::ACTION,
            'sync' => ScriptImportWorkflow::SYNC_ACTION,
            'assistant' => self::ASSISTANT_ACTION,
            default => throw new RuntimeException('SOURCE_INTENT_INVALID')
        };

        $raw = $_POST['_wpnonce'] ?? null;
        $nonce = is_string($raw) && strlen($raw) <= 256 ? wp_unslash($raw) : '';

        try {
            (new AdminActionGuard())->authorize('POST',
                static fn(): bool => current_user_can('manage_options'),
                static fn(): bool => $nonce !== '' && strlen($nonce) <= 128 && in_array(wp_verify_nonce($nonce, $action), [1, 2], true)
            );
        } catch (RuntimeException) {
            wp_die(esc_html__('The request could not be verified.', 'filemaker-forms'), '', ['response' => 403]);
        }

        return $nonce;
    }

    private function requirePermission(): void
    {
        if (!current_user_can('manage_options') || is_multisite()) {
            wp_die(esc_html__('You cannot manage form sync here.', 'filemaker-forms'), '', ['response' => 403]);
        }
    }

    private function url(string $source = ''): string
    {
        return SettingsNavigation::url('sources').($source === '' ? '' : '&source='.rawurlencode($source));
    }
}