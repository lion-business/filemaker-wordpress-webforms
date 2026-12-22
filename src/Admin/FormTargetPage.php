<?php

declare(strict_types=1);

namespace FileMakerForms\Admin;

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Connections\ConnectionDiscovery;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Editor\WordPressEditorCatalogue;
use FileMakerForms\Submission\DataApiFormTarget;
use FileMakerForms\Submission\DataApiFormTargetStore;
use stdClass;
use Throwable;

defined('ABSPATH') || exit;

final class FormTargetPage
{
    public const ACTION = 'filemaker_forms_target_configuration';

    public function render(): void
    {
        if (!current_user_can('manage_options') || is_multisite()) {
            wp_die(esc_html__('You cannot configure submission targets here.', 'filemaker-forms'), '', ['response' => 403]);
        }

        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if (!in_array($method, ['GET', 'POST'], true)) {
            wp_die('', '', ['response' => 405]);
        }

        if ($method === 'POST') {
            $nonce = $_POST['_wpnonce'] ?? null;

            if (!is_string($nonce) || strlen($nonce) > 128 || !in_array(wp_verify_nonce(wp_unslash($nonce), self::ACTION), [1, 2], true)) {
                wp_die(esc_html__('The destination request could not be verified.', 'filemaker-forms'), '', ['response' => 403]);
            }
        }

        $db = null;

        try {
            if ($_FILES !== []) {
                throw new ContractViolation('TARGET_UPLOAD_UNSUPPORTED');
            }

            global $wpdb;

            $formId = $this->text($_GET, 'target_form', 36);
            $db = new CatalogueConnection();
            $tables = new CatalogueTables($wpdb->prefix);
            $record = (new WordPressEditorCatalogue($db, $tables))->find($formId);

            if ($record === null) {
                throw new ContractViolation('TARGET_FORM_CHANGED');
            }

            $definition = json_decode($record->definitionJson, false, 32, JSON_THROW_ON_ERROR);

            if (!$definition instanceof stdClass || !is_array($definition->fields ?? null)) {
                throw new ContractViolation('TARGET_FORM_INVALID');
            }

            $targets = new DataApiFormTargetStore($db, $tables);
            $targets->install();
            $siteId = get_current_blog_id();
            $saved = $targets->find($siteId, $formId);
            $savedTarget = $saved['target'] ?? null;
            $connections = new ConnectionStore($db, $tables->prefix);
            $discovery = new ConnectionDiscovery($connections);
            $options = [];
            $after = null;

            do {
                $page = $connections->page($siteId, $after);

                foreach ($page['items'] as $connection) {
                    if (in_array($connection['connector'], ['data_api', 'odata', 'odbc'], true) && $connection['enabled'] && $connection['has_credentials']) {
                        $options[] = $connection;
                    }
                }

                $after = $page['next'];
            } while ($after !== null);

            $connectionId = $method === 'POST' ? $this->text($_POST, 'connection', 36) : ($savedTarget->connectionId ?? '');
            $database = $method === 'POST' ? $this->text($_POST, 'database', 255) : ($savedTarget->database ?? '');
            $layout = $method === 'POST' ? $this->text($_POST, 'layout', 255) : ($savedTarget->layout ?? '');
            $mode = $savedTarget->mode ?? 'layout';
            $script = $savedTarget->script ?? '';
            $scriptParameter = $savedTarget->scriptParameter ?? '';
            $scriptPayload = $savedTarget->scriptPayload ?? 'manual';

            if ($method === 'POST' && array_key_exists('target_mode', $_POST)) {
                $mode = $this->text($_POST, 'target_mode', 16);
                $script = $this->text($_POST, 'script', 255);
                $scriptParameter = $this->text($_POST, 'script_parameter', 2048);
                $scriptPayload = $this->text($_POST, 'script_payload', 16);
            }

            if (!in_array($mode, ['layout', 'layout_script', 'table', 'odata_script'], true)) {
                throw new ContractViolation('TARGET_MODE_INVALID');
            }

            if (!in_array($scriptPayload, ['manual', 'all_fields'], true)) {
                throw new ContractViolation('TARGET_PAYLOAD_INVALID');
            }

            $files = [];
            $layouts = [];
            $remoteFields = [];
            $scripts = [];
            $mapping = $savedTarget->mapping ?? [];
            $notice = '';
            $connection = null;

            foreach ($options as $option) {
                if ($option['id'] === $connectionId) {
                    $connection = $option;

                    break;
                }
            }

            $isOData = $connection !== null && $connection['connector'] === 'odata';
            $isTableConnector = $connection !== null && in_array($connection['connector'], ['odata', 'odbc'], true);

            if ($method === 'POST') {
                if ($connection === null) {
                    throw new ContractViolation('TARGET_CONNECTION_CHANGED');
                }

                $step = $this->text($_POST, 'target_step', 12);

                if (!in_array($step, ['files', 'layouts', 'fields', 'script', 'save'], true)) {
                    throw new ContractViolation('TARGET_STEP_INVALID');
                }

                if (in_array($step, ['files', 'layouts'], true) || ($step === 'fields' && !array_key_exists('target_mode', $_POST))) {
                    $mode = $isTableConnector ? 'table' : 'layout';
                    $script = '';
                    $scriptParameter = '';
                    $scriptPayload = 'manual';
                }

                if ($step === 'script') {
                    if (!$isOData || $database === '') {
                        throw new ContractViolation('TARGET_MODE_INVALID');
                    }

                    $mode = 'odata_script';
                }

                $allowedModes = match ($connection['connector']) {
                    'odbc' => ['table'],
                    'odata' => ['table', 'odata_script'],
                    default => ['layout', 'layout_script']
                };

                if (!in_array($mode, $allowedModes, true)) {
                    throw new ContractViolation('TARGET_CONNECTOR_MISMATCH');
                }

                if ($mode === 'odata_script') {
                    $layout = '';
                    $mapping = [];
                    $scriptParameter = '';
                    $scriptPayload = 'all_fields';
                }

                if ($step === 'files') {
                    $database = '';
                    $layout = '';
                    $files = $discovery->files($siteId, $connectionId, $connection['revision']);

                } elseif ($step === 'layouts' || ($mode === 'table' && $layout === '' && $step === 'fields')) {
                    $layout = '';
                    $layouts = $discovery->layouts($siteId, $connectionId, $connection['revision'], $database);

                } elseif ($mode !== 'odata_script') {
                    $metadata = $discovery->layoutMetadata($siteId, $connectionId, $connection['revision'], $database, $layout);

                    if (!is_array($metadata->fieldMetaData ?? null)) {
                        throw new ContractViolation('TARGET_METADATA_INVALID');
                    }

                    foreach ($metadata->fieldMetaData as $field) {
                        if ($field instanceof stdClass && is_string($field->name ?? null) && ($field->type ?? null) === 'normal' && ($field->global ?? false) !== true && ($field->maxRepeat ?? 1) === 1) {
                            $remoteFields[] = $field->name;
                        }
                    }

                    $scripts = $discovery->scripts($siteId, $connectionId, $connection['revision'], $database);
                }

                if ($step === 'save') {
                    if ($this->text($_POST, 'mapping_complete', 1) !== '1') {
                        throw new ContractViolation('TARGET_MAPPING_INCOMPLETE');
                    }

                    if ($mode === 'layout_script' && !in_array($script, $scripts, true)) {
                        throw new ContractViolation('TARGET_SCRIPT_UNAVAILABLE');
                    }

                    $mapping = [];

                    if ($mode !== 'odata_script') {
                        foreach ($definition->fields as $index => $field) {
                            $destination = $this->text($_POST, 'map_'.$index, 255);

                            if ($destination === '') {
                                continue;
                            }

                            if (!in_array($destination, $remoteFields, true)) {
                                throw new ContractViolation('TARGET_NEEDS_REMAPPING');
                            }

                            $mapping[$field->key] = $destination;
                        }
                    }

                    $target = new DataApiFormTarget($connectionId, $database, $layout, $mode, $mapping, in_array($mode, ['layout_script', 'odata_script'], true) ? $script : '',
                        $mode === 'layout_script' && $scriptPayload === 'manual' ? $scriptParameter : '', $mode === 'odata_script' ? 'all_fields' : ($mode === 'layout_script' ? $scriptPayload : 'manual'));
                    
                    $targets->save($siteId, $formId, $this->number('form_revision'), $this->number('target_revision'), $this->number('connection_revision'), $target);

                    $saved = $targets->find($siteId, $formId);
                    $notice = __('Destination saved.', 'filemaker-forms');
                }
            }

            $url = add_query_arg('target_form', $formId, SettingsNavigation::url('forms'));
            $formName = (new \FileMakerForms\Presentation\VisibleFormProjection())->summary($record, get_locale())['name'];

            require __DIR__.'/Views/form-target.php';
            
        } catch (Throwable $error) {
            $reason = $error instanceof ContractViolation ? $error->reason : $error->getMessage();
            $code = preg_match('/^[A-Z][A-Z0-9_]{1,100}$/D', $reason) === 1 ? $reason : ($error instanceof \Error ? 'TARGET_PHP_ERROR' : 'TARGET_OPERATION_FAILED');

            echo '<div class="notice notice-error" role="alert"><p>';
            echo esc_html__('The destination could not be loaded or saved.', 'filemaker-forms');
            echo ' ';
            echo esc_html('Error: '.$code);
            echo '</p></div>';
        } finally {
            $db?->close();
        }
    }

    /** @param array<array-key, mixed> $input */
    private function text(array $input, string $key, int $limit): string
    {
        $value = $input[$key] ?? '';

        if (!is_string($value) || strlen($value) > $limit * 2) {
            throw new ContractViolation('TARGET_INPUT_INVALID');
        }

        $value = wp_unslash($value);

        if (strlen($value) > $limit || str_contains($value, "\0") || preg_match('//u', $value) !== 1) {
            throw new ContractViolation('TARGET_INPUT_INVALID');
        }

        return $value;
    }

    private function number(string $key): int
    {
        $value = $this->text($_POST, $key, 16);

        if (preg_match('/^(?:0|[1-9][0-9]{0,15})$/D', $value) !== 1 || (int) $value > 9007199254740991) {
            throw new ContractViolation('TARGET_REVISION_INVALID');
        }

        return (int) $value;
    }
}