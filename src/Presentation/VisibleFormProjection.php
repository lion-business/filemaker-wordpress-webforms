<?php

declare(strict_types=1);

namespace FileMakerForms\Presentation;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\CanonicalCatalogueValidator;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use stdClass;

defined('ABSPATH') || exit;

/**
 * @phpstan-type Summary array{id: string, key: string, revision: int, state: string, name: string, description: string, locale: string, default_locale: string}
 */
final class VisibleFormProjection
{
    /** @return Summary */
    public function summary(CanonicalFormRecord $record, string $locale): array
    {
        $definition = $this->definition($record);

        return $this->describe($record, $definition, $locale);
    }

    /** @return array{id: string, key: string, revision: int, state: string, name: string, description: string, locale: string, default_locale: string, fields: list<array<string, mixed>>} */
    public function detail(CanonicalFormRecord $record, string $locale): array
    {
        $definition = $this->definition($record);
        $result = $this->describe($record, $definition, $locale);
        $fields = [];

        foreach ($definition->fields as $field) {
            if ($field->type === 'hidden') {
                continue;
            }

            $fields[] = $this->field($field, $locale, $definition->default_locale);
        }

        return [...$result, 'fields' => $fields];
    }

    private function definition(CanonicalFormRecord $record): stdClass
    {
        if (!$record->present) {
            throw new ContractViolation('EDITOR_FORM_UNAVAILABLE');
        }

        $prefix = '{"kind":"fm_forms.catalogue","schema_version":1,"forms":[';
        $suffix = ']}';

        if (strlen($record->definitionJson) > StrictJsonDecoder::MAX_BYTES - strlen($prefix.$suffix)) {
            throw new ContractViolation('FORM_DEFINITION_INVALID');
        }

        $catalogue = (new CanonicalCatalogueValidator())->validate($prefix.$record->definitionJson.$suffix);

        if (count($catalogue->forms) !== 1) {
            throw new ContractViolation('FORM_DEFINITION_INVALID');
        }

        $definition = $catalogue->forms[0];

        if ($definition->key !== $record->key || $definition->revision !== $record->revision) {
            throw new ContractViolation('FORM_DEFINITION_INVALID');
        }

        return $definition;
    }

    /** @return Summary */
    private function describe(CanonicalFormRecord $record, stdClass $definition, string $locale): array 
    {
        $this->assertLocale($locale);
        $default = $definition->default_locale;

        return [
            'id' => $record->id,
            'key' => $record->key,
            'revision' => $record->revision,
            'state' => $record->state,
            'name' => $this->text($definition->name, $locale, $default),
            'description' => isset($definition->description) ? $this->text($definition->description, $locale, $default) : '',
            'locale' => $locale,
            'default_locale' => $default
        ];
    }

    /** @return array<string, mixed> */
    private function field(stdClass $field, string $locale, string $default): array
    {
        $result = ['key' => $field->key, 'type' => $field->type, 'label' => $this->text($field->label, $locale, $default), 'required' => $field->required];

        foreach (['help', 'placeholder'] as $name) {
            if (isset($field->{$name})) {
                $result[$name] = $this->text($field->{$name}, $locale, $default);
            }
        }

        if (isset($field->options)) {
            $options = [];

            foreach ($field->options as $option) {
                $options[] = ['value' => $option->value, 'label' => $this->text($option->label, $locale, $default)];
            }

            $result['options'] = $options;
        }

        if (isset($field->validation)) {
            $result['validation'] = get_object_vars($field->validation);
        }

        if ($field->type !== 'password' && property_exists($field, 'default')) {
            $result['default'] = $field->default;
        }

        return $result;
    }

    private function assertLocale(string $locale): void
    {
        if (strlen($locale) > 64 || preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?(?:_[a-z0-9]+)?$/D', $locale) !== 1) {
            throw new ContractViolation('EDITOR_LOCALE_INVALID');
        }
    }

    private function text(stdClass $translations, string $locale, string $default): string 
    {
        $parts = explode('_', $locale);
        $regional = isset($parts[1]) && preg_match('/^[A-Z]{2}$/D', $parts[1]) === 1 ? $parts[0].'_'.$parts[1] : $parts[0];

        foreach (array_unique([$locale, $regional, $parts[0], $default]) as $candidate) {
            if (property_exists($translations, $candidate)) {
                return $translations->{$candidate};
            }
        }

        throw new ContractViolation('FORM_DEFINITION_INVALID');
    }
}