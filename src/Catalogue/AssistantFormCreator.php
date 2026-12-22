<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Contracts\CanonicalCatalogueValidator;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\FieldDefaultValue;
use FileMakerForms\Contracts\StrictJsonDecoder;
use FileMakerForms\Editor\WordPressEditorCatalogue;
use RuntimeException;
use stdClass;

defined('ABSPATH') || exit;

final class AssistantFormCreator
{
    public const TYPES = ['text', 'textarea', 'email', 'number', 'date', 'time', 'select', 'radio', 'checkbox'];

    public function __construct(private readonly CatalogueConnection $db, private readonly CatalogueTables $tables) 
    {}

    /**
     * @return list<array{
     *     name: string,
     *     type: string,
     *     required: bool,
     *     max_length: string,
     *     choices: string
     * }>
     */
    public function fields(stdClass $metadata): array
    {
        $items = $metadata->fieldMetaData ?? null;

        if (!is_array($items) || !array_is_list($items)) {
            throw new ContractViolation('ASSISTANT_FIELD_METADATA_INVALID');
        }

        $lists = [];
        $valueLists = $metadata->valueLists ?? [];

        if (is_array($valueLists)) {
            foreach ($valueLists as $list) {
                if ($list instanceof stdClass && is_string($list->name ?? null) && is_array($list->values ?? null)) {
                    $lists[$list->name] = $this->choiceLines($list->values);
                }
            }
        }

        $fields = [];
        $seen = [];

        foreach ($items as $item) {
            if (!$item instanceof stdClass) {
                continue;
            }

            $name = $item->name ?? null;
            $result = $item->result ?? null;

            if (!is_string($name) || trim($name) === '' || strlen($name) > 255 || isset($seen[$name]) || ($item->type ?? null) !== 'normal' || ($item->global ?? false) === true
                || ($item->maxRepeat ?? 1) !== 1 || !in_array($result, ['text', 'number', 'date', 'time'], true)) {
                continue;
            }

            $seen[$name] = true;
            $listName = $item->valueList ?? null;
            $choices = is_string($listName) ? ($lists[$listName] ?? '') : '';

            $type = match ($result) {
                'number' => 'number',
                'date' => 'date',
                'time' => 'time',
                default => 'text'
            };

            if ($choices !== '') {
                $type = match ($item->displayType ?? null) {
                    'radioButtonSet' => 'radio',
                    'checkboxSet' => 'checkbox',
                    default => 'select'
                };
            }

            $maxLength = $item->maxCharacters ?? null;
            $fields[] = [
                'name' => $name,
                'type' => $type,
                'required' => ($item->notEmpty ?? false) === true,
                'max_length' => $type === 'text' && is_int($maxLength) && $maxLength > 0 ? (string) $maxLength : '',
                'choices' => $choices
            ];
        }

        return $fields;
    }

    /**
     * @param array<array-key, mixed> $rows Unslashed Assistant field settings
     */
    public function create(int $siteId, string $connectionId, int $revision, string $database, string $layout, stdClass $metadata, string $name, array $rows, ?string $formId = null, ?int $expectedRevision = null, string $connector = 'data_api'): string 
    {
        if (!in_array($connector, ['data_api', 'odata', 'odbc'], true)) {
            throw new ContractViolation('CONNECTION_CONNECTOR_MISMATCH');
        }

        $current = $formId === null ? null : $this->load($formId);
        $previous = $current['record'] ?? null;

        if ($current !== null && ($current['record']->revision !== $expectedRevision || $current['connection'] !== $connectionId || $current['database'] !== $database || $current['layout'] !== $layout)) {
            throw new ContractViolation('ASSISTANT_FORM_CHANGED');
        }

        $formRevision = ($previous->revision ?? 0) + 1;
        $available = array_column($this->fields($metadata), null, 'name');
        $locale = 'en_US';
        $fields = [];
        $seen = [];
        $fieldMap = new stdClass();

        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new ContractViolation('ASSISTANT_FIELD_INVALID');
            }

            if (($row['include'] ?? null) !== '1') {
                continue;
            }

            $remote = $row['field'] ?? null;
            $label = $row['label'] ?? null;
            $type = $row['type'] ?? null;
            $maxLength = $row['max_length'] ?? '';
            $choices = $row['choices'] ?? '';

            if (!is_string($remote) || !isset($available[$remote]) || isset($seen[$remote]) || !is_string($label) || !is_string($type) || !in_array($type, self::TYPES, true)
                || !is_string($maxLength) || !is_string($choices) || strlen($choices) > 16000) {
                throw new ContractViolation('ASSISTANT_FIELD_INVALID');
            }

            $seen[$remote] = true;
            $key = 'field_'.substr(hash('sha256', $remote), 0, 24);
            $field = (object) ['key' => $key, 'type' => $type, 'label' => (object) [$locale => trim($label)], 'required' => ($row['required'] ?? null) === '1'];

            if (in_array($type, ['text', 'textarea', 'email'], true) && $maxLength !== '') {
                if (preg_match('/^[1-9][0-9]{0,5}$/D', $maxLength) !== 1) {
                    throw new ContractViolation('ASSISTANT_FIELD_LENGTH_INVALID');
                }

                $field->validation = (object) ['max_length' => (int) $maxLength];
            }

            if (in_array($type, ['select', 'radio', 'checkbox'], true)) {
                $field->options = [];

                foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $choices)) as $line) {
                    if (trim($line) === '') {
                        continue;
                    }

                    $parts = explode("\t", $line, 2);
                    $value = $parts[0];
                    $field->options[] = (object) ['value' => $value, 'label' => (object) [$locale => $parts[1] ?? $value]];
                }
            }

            if (($row['default_enabled'] ?? null) === '1') {
                $default = $row['default_value'] ?? '';

                if (!is_string($default) || strlen($default) > 16000) {
                    throw new ContractViolation('ASSISTANT_FIELD_INVALID');
                }

                $field->default = FieldDefaultValue::fromText($type, $default);
            }

            $fields[] = $field;
            $fieldMap->{$key} = $remote;
        }

        if ($fields === []) {
            throw new ContractViolation('ASSISTANT_FIELDS_REQUIRED');
        }

        $name = trim($name);
        $draft = (object) ['key' => $previous->key ?? 'form', 'revision' => $formRevision, 'default_locale' => $locale, 'name' => (object) [$locale => $name], 'fields' => $fields];
        $catalogue = (new CanonicalCatalogueValidator())->validate(CanonicalDefinitionJson::encode((object) ['kind' => 'fm_forms.catalogue', 'schema_version' => 1, 'forms' => [$draft]]));

        $sourceId = $previous->sourceId ?? wp_generate_uuid4();
        $record = new CanonicalFormRecord($previous->id ?? wp_generate_uuid4(), $sourceId, $previous->key ?? 'form', $formRevision, CanonicalDefinitionJson::encode($catalogue->forms[0]), $previous->state ?? 'draft');
        $configuration = CanonicalDefinitionJson::encode((object) ['connection_id' => $connectionId, 'database' => $database, 'layout' => $layout, 'fields' => $fieldMap]);

        ConnectionSchema::verify($this->db, $this->tables->prefix);

        $connections = ConnectionSchema::table($this->tables->prefix);
        $store = new WordPressCatalogueStore($this->db, $this->tables);

        return $store->transaction(function() use($siteId, $connectionId, $revision, $connections, $sourceId, $name, $configuration, $store, $record, $previous, $connector): string {
            $generation = null;

            if ($previous !== null) {
                $generation = $store->lockSource($sourceId);
                $existing = $store->formsForImport($sourceId, [$previous->key]);
                $locked = $existing[$previous->key] ?? null;

                if ($locked === null || !$locked->present || $locked->id !== $previous->id || $locked->revision !== $previous->revision || $locked->state !== $previous->state || $locked->definitionJson !== $previous->definitionJson) {
                    throw new ContractViolation('ASSISTANT_FORM_CHANGED');
                }
            }

            $connection = $this->db->rows($this->db->sql("SELECT revision FROM `{$connections}` WHERE site_id=%d AND id=%s AND connector=%s AND auth_mode='basic' AND enabled=1 AND secret_box<>'' FOR UPDATE",
                $siteId, $connectionId, $connector));

            if (count($connection) !== 1 || (int) $connection[0]['revision'] !== $revision) {
                throw new ContractViolation('CONNECTION_CHANGED');
            }

            if ($generation !== null) {
                $saved = $this->db->update($this->tables->sources,[ 'name' => $name, 'configuration_json' => $configuration,], ['id' => $sourceId, 'method' => 'assistant'], ['%s', '%s'], ['%s', '%s']);

                if ($saved === false) {
                    throw new RuntimeException('ASSISTANT_SOURCE_SAVE_FAILED');
                }

                $store->save($record);
                $store->setGeneration($sourceId, $generation + 1);

                return $record->id;
            }

            $inserted = $this->db->insert($this->tables->sources, ['id' => $sourceId, 'name' => $name, 'format' => 'canonical', 'generation' => 1, 'method' => 'assistant', 'configuration_json' => $configuration], ['%s', '%s', '%s', '%d', '%s', '%s']);

            if ($inserted !== 1) {
                throw new RuntimeException('ASSISTANT_SOURCE_SAVE_FAILED');
            }

            $store->lockSource($sourceId);
            $store->save($record);

            return $record->id;
        });
    }

    /**
     * @return array{
     *     record: CanonicalFormRecord,
     *     connection: string,
     *     database: string,
     *     layout: string,
     *     field_map: stdClass
     * }
     */
    public function load(string $formId): array
    {
        $record = (new WordPressEditorCatalogue($this->db, $this->tables))->find($formId);
    
        if ($record === null) {
            throw new ContractViolation('ASSISTANT_FORM_NOT_FOUND');
        }
    
        $table = $this->tables->sources;
        $raw = $this->db->scalar($this->db->sql("SELECT configuration_json FROM `{$table}` WHERE id=%s AND method='assistant'", $record->sourceId));
    
        if ($raw === null) {
            throw new ContractViolation('ASSISTANT_FORM_NOT_FOUND');
        }
    
        $configuration = (new StrictJsonDecoder())->decode($raw);
    
        if (!$configuration instanceof stdClass || !is_string($configuration->connection_id ?? null) || !is_string($configuration->database ?? null) || !is_string($configuration->layout ?? null) || !(($configuration->fields ?? null) instanceof stdClass)) {
            throw new ContractViolation('ASSISTANT_CONFIGURATION_INVALID');
        }
    
        return ['record' => $record, 'connection' => $configuration->connection_id, 'database' => $configuration->database, 'layout' => $configuration->layout, 'field_map' => $configuration->fields];
    }

    /** @param array<array-key, mixed> $values */
    private function choiceLines(array $values): string
    {
        $lines = [];
        $seen = [];

        foreach ($values as $item) {
            if (!$item instanceof stdClass) {
                continue;
            }

            $value = $item->value ?? null;
            $label = $item->displayValue ?? $value;

            if (!is_string($value) || $value === '' || !is_string($label) || trim($label) === '' || isset($seen[$value]) || preg_match('/[\r\n\t]/', $value.$label) !== 0) {
                continue;
            }

            $seen[$value] = true;
            $lines[] = $value === $label ? $value : $value."\t".$label;
        }

        return implode("\n", $lines);
    }
}