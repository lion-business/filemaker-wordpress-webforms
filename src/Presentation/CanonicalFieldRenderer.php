<?php

declare(strict_types=1);

namespace FileMakerForms\Presentation;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;

defined('ABSPATH') || exit;

// Controls only: this does not authorize a placement or create a submission form.
final class CanonicalFieldRenderer
{
    /** @var array<string, array<string, mixed>> */
    private array $fields = [];
    /** @var array<string, true> */
    private array $usedIds = [];

    public function __construct(CanonicalFormRecord $record, string $locale, private string $selectText = 'Select...', private string $requiredText = 'Required') 
    {
        if (!$record->present || $record->state !== 'active') {
            throw new ContractViolation('FORM_UNAVAILABLE');
        }

        $data = (new VisibleFormProjection())->detail($record, $locale);

        foreach ($data['fields'] as $field) {
            $this->fields[$field['key']] = $field;
        }
    }

    public function render(string $key, string $renderId, bool $showLabel = true, bool $disabled = true): string 
    {
        if (!CanonicalFormRecord::isUuid($renderId)) {
            throw new ContractViolation('FORM_RENDER_ID_INVALID');
        }

        if (!isset($this->fields[$key])) {
            throw new ContractViolation('FORM_FIELD_UNAVAILABLE');
        }

        $id = "fm-$renderId-$key";

        if (isset($this->usedIds[$id])) {
            throw new ContractViolation('FORM_FIELD_DUPLICATE');
        }

        $field = $this->fields[$key];
        $type = $field['type'];
        $helpId = isset($field['help']) ? $id.'-help' : null;
        $labelClass = $showLabel ? 'filemaker-field__label' : 'screen-reader-text';
        $label = $this->escape($field['label']);

        if ($field['required']) {
            $label .= " <span aria-hidden=\"true\">*</span><span class=\"screen-reader-text\">{$this->escape($this->requiredText)}</span>";
        }

        $name = "values[$key]";

        if (in_array($type, ['radio', 'checkbox'], true)) {
            $html = '<fieldset'.$this->attributes(['class' => 'filemaker-field filemaker-field--'.$type, 'disabled' => $disabled, 'aria-describedby' => $helpId]).'><legend class="'.$labelClass.'">'.$label.'</legend><div class="filemaker-field__choices">';
            $selected = $field['default'] ?? ($type === 'checkbox' ? [] : '');

            foreach ($field['options'] as $index => $option) {
                $optionId = "$id-option-$index";
                $checked = $type === 'checkbox' ? in_array($option['value'], $selected, true) : $selected === $option['value'];
                $html .= '<label'.$this->attributes(['for' => $optionId, 'class' => 'filemaker-field__choice']).'><input'.$this->attributes([
                    'id' => $optionId,
                    'type' => $type,
                    'name' => $name.($type === 'checkbox' ? '[]' : ''),
                    'value' => $option['value'],
                    'checked' => $checked,
                    'disabled' => $disabled,
                    'required' => $type === 'radio' && $field['required'],
                    'aria-required' => $type === 'radio' && $field['required'] ? 'true' : null,
                ]).'><span>'.$this->escape($option['label']).'</span></label>';
            }

            $html .= "</div>{$this->help($field, $helpId)}</fieldset>";
        } else {
            $html = '<div'.$this->attributes(['class' => "filemaker-field filemaker-field--$type"]).'><label'.$this->attributes(['for' => $id, 'class' => $labelClass]).">$label</label>";
            $attributes = ['id' => $id, 'name' => $name, 'class' => 'filemaker-field__control', 'disabled' => $disabled, 'required' => $field['required'], 'aria-required' => $field['required'] ? 'true' : null, 'aria-describedby' => $helpId];
            $default = $this->scalar($field['default'] ?? '');

            if ($type === 'select') {
                $html .= "<select{$this->attributes($attributes)}><option{$this->attributes(['value' => '', 'selected' => $default === ''])}>{$this->escape($this->selectText)}</option>";

                foreach ($field['options'] as $option) {
                    $html .= "<option{$this->attributes(['value' => $option['value'], 'selected' => $default === $option['value']])}>{$this->escape($option['label'])}</option>";
                }
                $html .= '</select>';
            } else {
                $attributes['placeholder'] = $field['placeholder'] ?? null;
                $rules = $field['validation'] ?? [];

                foreach (['min_length', 'max_length'] as $rule) {
                    if (isset($rules[$rule])) {
                        $attributes['data-fm-'.str_replace('_', '-', $rule)] = $rules[$rule];
                    }
                }

                if ($type === 'textarea') {
                    $prefix = $default !== '' && ($default[0] === "\n" || $default[0] === "\r") ? "\n" : '';
                    $html .= "<textarea{$this->attributes($attributes)}>{$prefix}{$this->escape($default)}</textarea>";
                } else {
                    $attributes['type'] = match ($type) {
                        'phone' => 'tel',
                        'currency' => 'text',
                        'datetime' => 'datetime-local',
                        default => $type
                    };

                    if ($type === 'password') {
                        $attributes['autocomplete'] = 'new-password';
                    } else {
                        $attributes['value'] = $default;
                    }

                    if ($type === 'number') {
                        $attributes['step'] = $rules['step'] ?? 'any';

                        foreach (['min', 'max'] as $rule) {
                            $attributes[$rule] = $rules[$rule] ?? null;
                        }
                    } elseif ($type === 'currency') {
                        $attributes['inputmode'] = 'decimal';
                        $attributes['pattern'] = '-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?';
                    } elseif (in_array($type, ['time', 'datetime'], true)) {
                        $attributes['step'] = '1';
                    }

                    $html .= "<input{$this->attributes($attributes)}>";
                }
            }

            $html .= "{$this->help($field, $helpId)}</div>";
        }

        $this->usedIds[$id] = true;

        return $html;
    }

    /** @param array<string, mixed> $field */
    private function help(array $field, ?string $id): string
    {
        return $id === null ? '' : "<p{$this->attributes(['id' => $id])}>{$this->escape($field['help'])}</p>";
    }

    /** @param array<string, mixed> $values */
    private function attributes(array $values): string
    {
        $html = '';

        foreach ($values as $name => $value) {
            if ($value === null || $value === false) {
                continue;
            }

            $html .= " $name";

            if ($value !== true) {
                $html .= '="'.$this->escape($this->scalar($value)).'"';
            }
        }

        return $html;
    }

    private function scalar(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return json_encode($value, JSON_THROW_ON_ERROR);
        }

        throw new ContractViolation('FORM_DEFINITION_INVALID');
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
    }
}