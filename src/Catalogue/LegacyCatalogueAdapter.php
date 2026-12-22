<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use FileMakerForms\Contracts\CanonicalCatalogueValidator;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use stdClass;

defined('ABSPATH') || exit;

final class LegacyCatalogueAdapter
{
    /**
     * @param list<array<string, mixed>> $rows
     * @return array{
     *   json: string,
     *   bindings: list<array{legacy_id: int, key: string, mapping: stdClass}>
     * }
     */
    public function convert(array $rows, string $locale): array
    {
        $converted = $this->convertRows($rows, $locale, true);
        $bindings = [];

        foreach ($converted['bindings'] as $binding) {
            if (!is_int($binding['legacy_id'])) {
                throw new ContractViolation('LEGACY_ID_INVALID');
            }

            $bindings[] = ['legacy_id' => $binding['legacy_id'], 'key' => $binding['key'], 'mapping' => $binding['mapping']];
        }

        return ['json' => $converted['json'], 'bindings' => $bindings];
    }

    /**
     * @param array<array-key, mixed> $definitions
     * @return array{json: string, mappings: stdClass}
     */
    public function convertExternal(array $definitions, string $locale): array
    {
        if (!array_is_list($definitions) || count($definitions) > 100) {
            throw new ContractViolation('LEGACY_CONFIGURATION_INVALID');
        }

        $rows = [];
        $seen = [];

        foreach ($definitions as $definition) {
            if (!$definition instanceof stdClass) {
                throw new ContractViolation('LEGACY_FORM_REVIEW_REQUIRED');
            }

            $externalId = $this->positiveId($definition->filemaker_id ?? null);

            if (isset($seen[$externalId])) {
                throw new ContractViolation('LEGACY_DUPLICATE_EXTERNAL_ID');
            }

            $seen[$externalId] = true;
            $rows[] = ['filemaker_id' => $externalId, 'form_key' => $definition->form_key ?? null, 'version' => $definition->version ?? null, 'schema_json' => CanonicalDefinitionJson::encode($definition)];
        }

        $converted = $this->convertRows($rows, $locale, false);
        $mappings = new stdClass();

        foreach ($converted['bindings'] as $binding) {
            $mappings->{$binding['key']} = $binding['mapping'];
        }

        return ['json' => $converted['json'], 'mappings' => $mappings];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{
     *     json: string,
     *     bindings: list<array{
     *         legacy_id: int|null,
     *         key: string,
     *         mapping: stdClass
     *     }>
     * }
     */
    private function convertRows(array $rows, string $locale, bool $cached): array
    {
        if (preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D', $locale) !== 1 || count($rows) > 100) {
            throw new ContractViolation('LEGACY_CONFIGURATION_INVALID');
        }

        $forms = $bindings = [];

        foreach ($rows as $row) {
            $id = $cached ? $this->positiveId($row['id'] ?? null) : null;
            $externalId = $this->positiveId($row['filemaker_id'] ?? null);
            $raw = (new StrictJsonDecoder())->decode((string) ($row['schema_json'] ?? ''));

            if (!$raw instanceof stdClass || (isset($raw->schema_version) && $raw->schema_version !== 1) || (string) ($raw->filemaker_id ?? '') !== (string) $externalId || !is_string($raw->form_key ?? null)
                || $raw->form_key !== ($row['form_key'] ?? null) || !is_array($raw->inputs ?? null) || !is_string($raw->name ?? null) || !is_int($raw->version ?? null) || (string) $raw->version !== (string) ($row['version'] ?? '')) {
                throw new ContractViolation('LEGACY_FORM_REVIEW_REQUIRED');
            }

            if (array_diff(array_keys(get_object_vars($raw)), ['filemaker_id', 'form_key', 'name', 'version', 'schema_version', 'introduction', 'inputs']) !== []) {
                throw new ContractViolation('LEGACY_FORM_REVIEW_REQUIRED');
            }

            $key = $this->safeKey($raw->form_key) ? $raw->form_key : 'form_'.$externalId;
            $fields = $fieldMap = [];

            foreach ($raw->inputs as $input) {
                if (!$input instanceof stdClass || (!is_string($input->key ?? null) && !is_int($input->key ?? null)) || !is_string($input->type ?? null) || !is_string($input->label ?? null)) {
                    throw new ContractViolation('LEGACY_FIELD_REVIEW_REQUIRED');
                }

                $oldKey = (string) $input->key;

                if (array_diff(array_keys(get_object_vars($input)), ['key', 'type', 'label', 'required', 'placeholder', 'default', 'options', 'min', 'max', 'step', 'validation']) !== []
                    || (isset($input->validation) && (!$input->validation instanceof stdClass || array_diff(array_keys(get_object_vars($input->validation)), ['min_length', 'max_length']) !== []))
                    || (!in_array($input->type, ['select', 'radio', 'checkbox'], true) && isset($input->options) && $input->options !== [])) {
                    throw new ContractViolation('LEGACY_FIELD_REVIEW_REQUIRED');
                }

                $fieldKey = $this->safeKey($oldKey) ? $oldKey : (ctype_digit($oldKey) ? 'field_'.$oldKey : 'field_'.substr(hash('sha256', $oldKey), 0, 12));
                $field = (object) [
                    'key' => $fieldKey,
                    'type' => $input->type,
                    'label' => (object) [$locale => $input->label]
                ];

                if (property_exists($input, 'required')) {
                    $field->required = $input->required;
                }

                if (isset($input->placeholder) && $input->placeholder !== '') {
                    $field->placeholder = (object) [$locale => $input->placeholder];
                }

                if (isset($input->default)) {
                    $field->default = $this->numberValue($input->type, $input->default);
                }

                if (in_array($input->type, ['select', 'radio', 'checkbox'], true)) {
                    if (!is_array($input->options ?? null)) {
                        throw new ContractViolation('LEGACY_FIELD_REVIEW_REQUIRED');
                    }

                    $field->options = [];

                    foreach ($input->options as $option) {
                        if (!$option instanceof stdClass || !is_string($option->value ?? null) || !is_string($option->label ?? null)) {
                            throw new ContractViolation('LEGACY_FIELD_REVIEW_REQUIRED');
                        }

                        $field->options[] = (object) [
                            'value' => $option->value,
                            'label' => (object) [$locale => $option->label]
                        ];
                    }
                }

                $rules = [];

                foreach (['min', 'max', 'step'] as $rule) {
                    if (isset($input->{$rule})) {
                        $rules[$rule] = $this->numberValue($input->type, $input->{$rule});
                    }
                }

                foreach (['min_length', 'max_length'] as $rule) {
                    if (isset($input->validation->{$rule})) {
                        $rules[$rule] = $input->validation->{$rule};
                    }
                }

                if ($rules !== []) {
                    $field->validation = (object) $rules;
                }

                $fields[] = $field;
                $fieldMap[] = (object) ['key' => $fieldKey, 'legacy_key' => $oldKey];
            }

            $form = (object) [
                'key' => $key,
                'revision' => $raw->version,
                'default_locale' => $locale,
                'name' => (object) [$locale => $raw->name],
                'fields' => $fields
            ];

            if (isset($raw->introduction) && $raw->introduction !== '') {
                $form->description = (object) [$locale => $raw->introduction];
            }

            $forms[] = $form;
            $bindings[] = [
                'legacy_id' => $id,
                'key' => $key,
                'mapping' => (object) [
                    'external_id' => (string) $externalId,
                    'legacy_form_key' => $raw->form_key,
                    'fields' => $fieldMap
                ]
            ];
        }

        $json = json_encode((object) ['kind' => 'fm_forms.catalogue', 'schema_version' => 1, 'forms' => $forms], JSON_THROW_ON_ERROR);
        $validated = (new CanonicalCatalogueValidator())->validate($json);

        return ['json' => CanonicalDefinitionJson::encode($validated), 'bindings' => $bindings];
    }

    private function safeKey(string $key): bool
    {
        return strlen($key) <= 64 && preg_match('/^(?!fm_)(?!wp_)[a-z][a-z0-9_]*$/D', $key) === 1 && !in_array($key, ['action', 'submit', 'reset'], true);
    }

    private function positiveId(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value)) || preg_match('/^[1-9][0-9]{0,15}$/D', (string) $value) !== 1 || (int) $value > 9007199254740991) {
            throw new ContractViolation('LEGACY_ID_INVALID');
        }

        return (int) $value;
    }

    private function numberValue(string $type, mixed $value): mixed 
    {
        if ($type === 'currency' && !is_string($value)) {
            throw new ContractViolation('LEGACY_CURRENCY_REVIEW_REQUIRED');
        }

        if ($type === 'number' && is_string($value)) {
            if (preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?$/D', $value) !== 1) {
                throw new ContractViolation('LEGACY_NUMBER_REVIEW_REQUIRED');
            }

            $number = json_decode($value, false, 2, JSON_THROW_ON_ERROR);

            if ((!is_int($number) && !is_float($number)) || !is_finite((float) $number)) {
                throw new ContractViolation('LEGACY_NUMBER_REVIEW_REQUIRED');
            }

            return $number;
        }

        return $value;
    }
}