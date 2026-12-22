<?php

namespace FileMakerForms\Sync;

use FileMakerForms\Sync\Contracts\FormCatalogSourceContract;
use FileMakerForms\Sync\DTOs\FormSyncResult;
use FileMakerForms\Sync\Validators\FormCatalogValidator;
use RuntimeException;

defined('ABSPATH') || exit;

class FormSynchronizer
{
    private const MAX_FORMS = 100;
    private const MAX_INPUTS_PER_FORM = 200;
    private const MAX_OPTIONS_PER_INPUT = 200;
    private const ALLOWED_TYPES = [
        'text',
        'email',
        'phone',
        'url',
        'textarea',
        'select',
        'radio',
        'checkbox',
        'number',
        'currency',
        'date',
        'datetime',
        'time',
        'password',
        'hidden',
        'file'
    ];
    private FormCatalogSourceContract $source;
    private FormCatalogPersister $persister;

    public function __construct(?FormCatalogSourceContract $source = null, ?FormCatalogPersister $persister = null) 
    {
        $this->source = $source ?? new FileMakerFormCatalogSource();
        $this->persister = $persister ?? new FormCatalogPersister(new WordPressFormStore());
    }

    public function sync(): FormSyncResult
    {
        $payload = $this->source->fetch();
        $forms = $this->normalizeResponse($payload);

        if ($forms === [] && !apply_filters('filemaker_forms_allow_empty_sync', false)) {
            throw new RuntimeException('FileMaker returned an empty forms catalog. Sync aborted to protect the existing catalog.');
        }

        $normalizedForms = [];

        foreach ($forms as $rawForm) {
            $normalizedForms[] = $this->normalizeForm($rawForm);
        }

        $allowEmpty = (bool) apply_filters('filemaker_forms_allow_empty_sync', false);

        (new FormCatalogValidator())->assertValid($normalizedForms, $allowEmpty);
        
        return $this->persister->persist($normalizedForms);
    }

    private function normalizeResponse(array $response): array
        {
            if (array_key_exists('success', $response) && $response['success'] === false) {
                throw new RuntimeException(__('FileMaker reported an unsuccessful forms response.', 'filemaker-forms'));
            }

            if (array_key_exists('forms', $response)) {
                if (!is_array($response['forms'])) {
                    throw new RuntimeException(__('Invalid FileMaker forms response.', 'filemaker-forms'));
                }

                return $response['forms'];
            }

            if (array_is_list($response)) {
                return $response;
            }

            if (array_key_exists('filemaker_id', $response) || array_key_exists('form_key', $response)) {
                return [$response];
            }

            throw new RuntimeException(__('Invalid FileMaker forms response.', 'filemaker-forms'));
        }

    private function normalizeForm(array $form): array 
    {
        $filemakerId = isset($form['filemaker_id']) ? absint($form['filemaker_id']) : 0;
        if ($filemakerId <= 0) {
            throw new RuntimeException(__('A synchronized form has an invalid FileMaker ID.', 'filemaker-forms'));
        }

        $formKey = sanitize_text_field((string) ( $form['form_key'] ?? ''));
        if ($formKey === '') {
            throw new RuntimeException(__('A synchronized form has no form key.', 'filemaker-forms'));
        }

        $name = sanitize_text_field((string) ($form['name'] ?? $formKey));
        if ($name === '') {
            $name = $formKey;
        }

        $version = isset($form['version']) ? max(1, absint($form['version'])) : 1;
        $schemaVersion = isset($form['schema_version']) ? max(1, absint($form['schema_version'])) : 1;
        $introduction = sanitize_textarea_field((string) ($form['introduction'] ?? ''));

        $inputs = $form['inputs'] ?? [];
        if (!is_array($inputs)) {
            throw new RuntimeException(__("Form [{$formKey}] contains an invalid inputs value.", 'filemaker-forms'));
        }

        if (count($inputs) > self::MAX_INPUTS_PER_FORM) {
            throw new RuntimeException(__("Form [{$formKey}] contains too many inputs.", 'filemaker-forms'));
        }

        $normalizedInputs = [];

        foreach (array_values($inputs) as $input) {
            if (!is_array($input)) {
                throw new RuntimeException(__("Form [{$formKey}] contains an invalid input.", 'filemaker-forms'));
            }

            $normalizedInputs[] = $this->validateAndNormalizeInput($input, $formKey);
        }

        return [
            'filemaker_id' => $filemakerId,
            'form_key' => $formKey,
            'name' => $name,
            'version' => $version,
            'schema_version' => $schemaVersion,
            'introduction' => $introduction,
            'inputs' => $normalizedInputs
        ];
    }

    private function validateAndNormalizeInput(array $input, string $formKey): array 
    {
        $rawKey = $input['key'] ?? null;

        if ((!is_int($rawKey) && !is_string($rawKey)) || trim((string) $rawKey) === '') {
            throw new RuntimeException(__("An input in form [{$formKey}] has an invalid key.", 'filemaker-forms'));
        }

        $key = sanitize_text_field((string) $rawKey);
        $type = sanitize_key((string) ($input['type'] ?? 'text'));

        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            throw new RuntimeException(__("Input [{$key}] in form [{$formKey}] has an unsupported type.", 'filemaker-forms'));
        }

        $label = sanitize_text_field((string) ($input['label'] ?? ''));
        if ($label === '') {
            $label = $key;
        }

        $placeholder = isset($input['placeholder']) && is_scalar($input['placeholder']) ? sanitize_text_field((string) $input['placeholder']) : null;
        $required = !empty($input['required']);
        $default = $this->normalizeDefault($input['default'] ?? null);
        $options = $this->normalizeOptions($input['options'] ?? [], $formKey, $key);
        $normalized = [
            'key' => $key,
            'label' => $label,
            'type' => $type,
            'required' => $required,
            'placeholder' => $placeholder,
            'default' => $default
        ];

        if ($options !== []) {
            $normalized['options'] = $options;
        }

        foreach (['min', 'max', 'step'] as $numericAttribute) {
            if (isset($input[$numericAttribute]) && is_numeric($input[$numericAttribute])) {
                $normalized[$numericAttribute] = (string) $input[$numericAttribute];
            }
        }

        if (isset($input['validation']) && is_array($input['validation'])) {
            $validation = [];

            if (isset($input['validation']['min_length']) && is_numeric($input['validation']['min_length'])) {
                $validation['min_length'] = max(0, absint($input['validation']['min_length']));
            }

            if (isset($input['validation']['max_length']) && is_numeric($input['validation']['max_length'])) {
                $validation['max_length'] = max(0, absint($input['validation']['max_length']));
            }

            if ($validation !== []) {
                $normalized['validation'] = $validation;
            }
        }

        return $normalized;
    }

    private function normalizeOptions(mixed $options, string $formKey, string $inputKey): array 
    {
        if ($options === null) {
            return [];
        }

        if (!is_array($options)) {
            throw new RuntimeException(__("Options for input [{$inputKey}] in form [{$formKey}] are invalid.", 'filemaker-forms'));
        }

        if (count($options) > self::MAX_OPTIONS_PER_INPUT) {
            throw new RuntimeException(__("Input [{$inputKey}] contains too many options.", 'filemaker-forms'));
        }

        $normalized = [];

        foreach (array_values($options) as $option) {
            if (!is_array($option)) {
                continue;
            }

            if (!array_key_exists('value', $option)) {
                continue;
            }

            $value = sanitize_text_field((string) $option['value']);
            $label = sanitize_text_field((string) ($option['label'] ?? $value));

            $normalized[] = ['value' => $value, 'label' => $label];
        }

        return $normalized;
    }

    private function normalizeDefault(mixed $default): mixed 
    {
        if ($default === null) {
            return null;
        }

        if (is_bool($default)) {
            return $default;
        }

        if (is_int($default) || is_float($default)) {
            return $default;
        }

        if (is_string($default)) {
            return sanitize_text_field($default);
        }

        if (is_array($default)) {
            return array_values(array_map(fn($value): string => sanitize_text_field((string) $value), array_filter($default, fn($value): bool => is_scalar($value))));
        }

        return null;
    }

    private function looksLikeForm(array $value): bool 
    {
        return array_key_exists('filemaker_id', $value) && array_key_exists('form_key', $value) && array_key_exists('inputs', $value);
    }

    private function isList(array $value): bool 
    {
        if (function_exists('array_is_list')) {
            return array_is_list($value);
        }

        $expected = 0;

        foreach ($value as $key => $_) {
            if ($key !== $expected) {
                return false;
            }

            $expected++;
        }

        return true;
    }
}