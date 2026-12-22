<?php

declare(strict_types=1);

namespace FileMakerForms\Contracts;

use stdClass;

defined('ABSPATH') || exit;

final class CanonicalCatalogueValidator
{
    public function validate(string $json, bool $allowEmpty = false): stdClass
    {
        $document = (new CanonicalStructureValidator())->validate($json, 'catalogue');

        if (!$allowEmpty && $document->forms === []) {
            throw new ContractViolation('CATALOGUE_EMPTY', '/forms');
        }

        $formKeys = [];
        $fieldValidator = new FieldDefinitionValidator();

        foreach ($document->forms as $index => $form) {
            $path = "/forms/$index";

            $this->unique($formKeys, $form->key, 'CATALOGUE_DUPLICATE_FORM_KEY', "$path/key");

            $fieldValidator->assertSafeNumber($form->revision, "$path/revision");

            foreach (['name', 'description'] as $property) {
                if (isset($form->{$property})) {
                    $this->locale($form->{$property}, $form->default_locale, "$path/$property");
                }
            }

            foreach ($form->messages ?? new stdClass() as $name => $text) {
                $this->locale($text, $form->default_locale, "$path/messages/$name");
            }

            $fieldKeys = [];

            foreach ($form->fields as $fieldIndex => $field) {
                $fieldPath = $path.'/fields/'.$fieldIndex;

                $this->unique($fieldKeys, $field->key, 'FORM_DUPLICATE_FIELD_KEY', "$fieldPath/key");

                foreach (['label', 'help', 'placeholder'] as $property) {
                    if (isset($field->{$property})) {
                        $this->locale($field->{$property}, $form->default_locale, "$fieldPath/$property");
                    }
                }

                foreach ($field->options ?? [] as $optionIndex => $option) {
                    $this->locale($option->label, $form->default_locale, "$fieldPath/options/$optionIndex/label");
                }

                $fieldValidator->validate($field, $fieldPath);
                $field->required ??= false;
            }
        }

        return $document;
    }

    /** @param array<string, true> $seen */
    private function unique(array &$seen, string $key, string $code, string $path): void 
    {
        if (isset($seen[$key])) {
            throw new ContractViolation($code, $path);
        }

        $seen[$key] = true;
    }

    private function locale(stdClass $text, string $locale, string $path): void 
    {
        if (!property_exists($text, $locale)) {
            throw new ContractViolation('TEXT_DEFAULT_LOCALE_MISSING', $path);
        }
    }
}