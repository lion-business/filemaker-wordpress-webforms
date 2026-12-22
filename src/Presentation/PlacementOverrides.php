<?php

declare(strict_types=1);

namespace FileMakerForms\Presentation;

use FileMakerForms\Catalogue\CanonicalDefinitionJson;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\CanonicalCatalogueValidator;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\FieldDefaultValue;
use stdClass;

defined('ABSPATH') || exit;

final class PlacementOverrides
{
    private const CHOICES = ['select', 'radio', 'checkbox'];

    /**
     * @param array<string, mixed> $block
     */
    public function apply(CanonicalFormRecord $form, array $block): CanonicalFormRecord
    {
        $attributes = $block['attrs'] ?? [];

        if (!is_array($attributes)) {
            throw new ContractViolation('PLACEMENT_ATTRIBUTES_INVALID');
        }

        self::validateFormAttributes($attributes);

        $inputs = [];
        $nodes = 0;
        $this->inputs($block, $inputs, 0, $nodes);

        $definition = json_decode($form->definitionJson, false, 64, JSON_THROW_ON_ERROR);

        if (!$definition instanceof stdClass || !is_array($definition->fields ?? null) || !is_string($definition->default_locale ?? null)) {
            throw new ContractViolation('FORM_DEFINITION_INVALID');
        }

        $changed = false;

        foreach ($definition->fields as $field) {
            if (!$field instanceof stdClass || !is_string($field->key ?? null) || !is_string($field->type ?? null)) {
                throw new ContractViolation('FORM_DEFINITION_INVALID');
            }

            $settings = $inputs[$field->key] ?? null;

            if ($settings === null) {
                continue;
            }

            $type = $settings['inputType'] ?? '';
            $mode = $settings['defaultMode'] ?? 'inherit';
            $text = $settings['defaultValue'] ?? '';

            if (!is_string($type) || !is_string($mode) || !in_array($mode, ['inherit', 'replace', 'clear'], true) || !is_string($text) || strlen($text) > 20000 || preg_match('//u', $text) !== 1 || str_contains($text, "\0")) {
                throw new ContractViolation('PLACEMENT_ATTRIBUTES_INVALID');
            }

            if ($type !== '') {
                if (!in_array($field->type, self::CHOICES, true) || !in_array($type, self::CHOICES, true)) {
                    throw new ContractViolation('PLACEMENT_INPUT_TYPE_INVALID');
                }

                if ($type !== $field->type && property_exists($field, 'default')) {
                    if ($type === 'checkbox') {
                        $field->default = $field->default === '' ? [] : [$field->default];

                    } elseif (is_array($field->default)) {
                        if (count($field->default) === 1) {
                            $field->default = $field->default[0];

                        } else {
                            unset($field->default);

                        }
                    }
                }

                $field->type = $type;
                $changed = true;
            }

            if ($mode === 'clear') {
                unset($field->default);
                $changed = true;

            } elseif ($mode === 'replace') {
                $changed = true;

                try {
                    $field->default = FieldDefaultValue::fromText($field->type, $text);

                } catch (ContractViolation) {
                    unset($field->default);

                }
            }

            if (($type !== '' || $mode === 'replace') && property_exists($field, 'default') && !$this->validDefault($field, $definition->default_locale)) {
                unset($field->default);
            }
        }

        if (!$changed) {
            return $form;
        }

        $catalogue = (new CanonicalCatalogueValidator())->validate(CanonicalDefinitionJson::encode((object) ['kind' => 'fm_forms.catalogue', 'schema_version' => 1, 'forms' => [$definition]]));
        $effective = clone $form;
        $effective->definitionJson = CanonicalDefinitionJson::encode($catalogue->forms[0]);

        return $effective;
    }

    /**
     * @param array<array-key, mixed> $attributes
     */
    public static function validateFormAttributes(array $attributes): void
    {
        if (array_key_exists('honeypotEnabled', $attributes) && !is_bool($attributes['honeypotEnabled'])) {
            throw new ContractViolation('PLACEMENT_ATTRIBUTES_INVALID');
        }

        foreach (['successMessage', 'rejectedMessage', 'errorMessage', 'honeypotLabel'] as $key) {
            $value = $attributes[$key] ?? '';

            if (!is_string($value) || strlen($value) > 2000 || preg_match('//u', $value) !== 1 || str_contains($value, "\0")) {
                throw new ContractViolation('PLACEMENT_ATTRIBUTES_INVALID');
            }
        }
    }

    /** @param array<array-key, mixed> $attributes */
    public static function message(array $attributes, string $state): string
    {
        self::validateFormAttributes($attributes);

        $key = match ($state) {
            'accepted' => 'successMessage',
            'rejected' => 'rejectedMessage',
            default => 'errorMessage'
        };

        if (($attributes[$key] ?? '') !== '') {
            return $attributes[$key];
        }

        return match ($state) {
            'accepted' => __('Your answers have been received.', 'filemaker-forms'),
            'rejected' => __('Your submission was not accepted.', 'filemaker-forms'),
            'pending' => __('Your submission is still being processed. Check its status before submitting again.', 'filemaker-forms'),
            'unknown' => __('The result could not be confirmed. Check its status before submitting again.', 'filemaker-forms'),
            default => __('Your submission could not be completed. Review the form and try again.', 'filemaker-forms')
        };
    }

    private function validDefault(stdClass $field, string $locale): bool
    {
        try {
            (new CanonicalCatalogueValidator())->validate(CanonicalDefinitionJson::encode((object) [
                'kind' => 'fm_forms.catalogue',
                'schema_version' => 1,
                'forms' => [(object) [
                    'key' => 'placement',
                    'revision' => 1,
                    'default_locale' => $locale,
                    'name' => (object) [$locale => 'Placement'],
                    'fields' => [$field]
                ]],
            ]));

            return true;
            
        } catch (ContractViolation) {
            return false;
        }
    }

    /**
     * @param array<array-key, mixed> $block
     * @param array<string, array<array-key, mixed>> $inputs
     */
    private function inputs(array $block, array &$inputs, int $depth, int &$nodes): void
    {
        if ($depth > 34 || ++$nodes > 2001) {
            throw new ContractViolation('PLACEMENT_STRUCTURE_TOO_LARGE');
        }

        $attributes = $block['attrs'] ?? [];

        if (!is_array($attributes)) {
            throw new ContractViolation('PLACEMENT_ATTRIBUTES_INVALID');
        }

        if (($block['blockName'] ?? null) === 'filemaker/input') {
            $key = $attributes['inputKey'] ?? null;

            if (!is_string($key)) {
                throw new ContractViolation('PLACEMENT_FIELD_UNASSIGNED');
            }

            $inputs[$key] = $attributes;
        }

        $children = $block['innerBlocks'] ?? [];

        if (!is_array($children)) {
            throw new ContractViolation('PLACEMENT_STRUCTURE_INVALID');
        }

        foreach ($children as $child) {
            if (!is_array($child)) {
                throw new ContractViolation('PLACEMENT_STRUCTURE_INVALID');
            }

            $this->inputs($child, $inputs, $depth + 1, $nodes);
        }
    }
}