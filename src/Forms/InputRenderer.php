<?php

namespace FileMakerForms\Forms;

defined('ABSPATH') || exit;


class InputRenderer
{
    public function render(array $input, int $formId, bool $showLabel = true): string 
    {
        $key = isset($input['key']) && is_scalar($input['key']) ? trim((string) $input['key']) : '';

        if ($key === '') {
            return '';
        }

        $type = sanitize_key((string) ($input['type'] ?? 'text'));
 
        if ($type === 'file') {
            return '';
        }
        
        $label = sanitize_text_field((string) ($input['label'] ?? $key));
        $placeholder = sanitize_text_field((string) ($input['placeholder'] ?? ''));
        $required = !empty($input['required']);
        $default = $input['default'] ?? '';
        $fieldId = $this->fieldId($formId, $key);

        if ($type === 'hidden') {
            $value = is_scalar($default) ? (string) $default : '';
            return '<input type="hidden" name="'.esc_attr($key).'" value="'.esc_attr($value).'">';
        }

        if (in_array($type, ['radio', 'checkbox'], true)) {
            return $this->renderChoices($input, $formId, $key, $type, $label, $required, $default, $showLabel);
        }

        $labelClass = $showLabel ? 'filemaker-field__label' : 'screen-reader-text';
        $html = '<div class="filemaker-field filemaker-field--'.esc_attr($type).'">';
        $html .= '<label class="'.esc_attr($labelClass).'" for="'.esc_attr($fieldId).'">';
        $html .= esc_html($label);

        if ($required) {
            $html .= ' <span class="filemaker-field__required" aria-hidden="true">*</span>';
        }

        $html .= '</label>';

        switch ($type) {
            case 'textarea': $html .= $this->renderTextarea($input, $key, $fieldId, $placeholder, $required, $default); break;
            case 'select': $html .= $this->renderSelect($input, $key, $fieldId, $required, $default); break;
            default: $html .= $this->renderInput($input, $key, $fieldId, $type, $placeholder, $required, $default); break;
        }

        $html .= '</div>';

        return $html;
    }

    private function renderInput(array $input, string $key, string $fieldId, string $type, string $placeholder, bool $required, mixed $default): string 
    {
        $htmlType = match ($type) {
            'phone' => 'tel',
            'currency' => 'number',
            'datetime' => 'datetime-local',
            default => $type
        };

        $allowedTypes = ['text', 'email', 'tel', 'url', 'number', 'date', 'datetime-local', 'time', 'password', 'file'];

        if (!in_array($htmlType, $allowedTypes, true)) {
            $htmlType = 'text';
        }

        $attributes = [
            'type="'.esc_attr($htmlType).'"',
            'id="'.esc_attr($fieldId).'"',
            'name="'.esc_attr($key).'"',
            'class="filemaker-field__control"'
        ];

        if ($placeholder !== '' && $htmlType !== 'file') {
            $attributes[] = 'placeholder="'.esc_attr($placeholder).'"';
        }

        if ($required) {
            $attributes[] = 'required';
            $attributes[] = 'aria-required="true"';
        }

        if ($htmlType !== 'password' && $htmlType !== 'file' && is_scalar($default)) {
            $attributes[] = 'value="'.esc_attr((string) $default).'"';
        }

        if (in_array($type, ['number', 'currency'], true)) {
            if (isset($input['min']) && is_numeric($input['min'])) {
                $attributes[] = 'min="'.esc_attr((string) $input['min']).'"';
            }

            if (isset($input['max']) && is_numeric($input['max'])) {
                $attributes[] = 'max="'.esc_attr((string) $input['max']).'"';
            }

            if (isset($input['step']) && is_numeric($input['step'])) {
                $attributes[] = 'step="'.esc_attr((string) $input['step']).'"';
            }
        }

        $validation =is_array($input['validation'] ?? null) ? $input['validation'] : [];

        if (isset($validation['min_length']) && is_numeric($validation['min_length'])) {
            $attributes[] = 'minlength="'.esc_attr((string) (int) $validation['min_length']).'"';
        }

        if (isset($validation['max_length']) && is_numeric($validation['max_length'])) {
            $attributes[] = 'maxlength="'.esc_attr((string) (int) $validation['max_length']).'"';
        }

        return '<input '.implode(' ', $attributes).'>';
    }

    private function renderTextarea(array $input, string $key, string $fieldId, string $placeholder, bool $required, mixed $default): string 
    {
        $attributes = [
            'id="'.esc_attr($fieldId).'"',
            'name="'.esc_attr($key).'"',
            'class="filemaker-field__control"'
        ];

        if ($placeholder !== '') {
            $attributes[] = 'placeholder="'.esc_attr($placeholder).'"';
        }

        if ($required) {
            $attributes[] = 'required';
            $attributes[] = 'aria-required="true"';
        }

        $validation = is_array($input['validation'] ?? null) ? $input['validation'] : [];

        if (isset($validation['min_length']) && is_numeric($validation['min_length'])) {
            $attributes[] = 'minlength="'.esc_attr((string) (int) $validation['min_length']).'"';
        }

        if (isset($validation['max_length']) && is_numeric($validation['max_length'])) {
            $attributes[] = 'maxlength="'.esc_attr((string) (int) $validation['max_length']).'"';
        }

        $value = is_scalar($default) ? (string) $default : '';

        return '<textarea '.implode(' ', $attributes).'>'.esc_textarea($value).'</textarea>';
    }

    private function renderSelect(array $input, string $key, string $fieldId, bool $required, mixed $default): string 
    {
        $options = is_array($input['options'] ?? null) ? $input['options'] : [];
        $selectedValue = is_scalar($default) ? (string) $default : '';
        $attributes = [
            'id="'.esc_attr($fieldId).'"',
            'name="'.esc_attr($key).'"',
            'class="filemaker-field__control"'
        ];

        if ($required) {
            $attributes[] = 'required';
            $attributes[] = 'aria-required="true"';
        }

        $html = '<select '.implode(' ', $attributes).'>';
        $html .= '<option value="">'.esc_html('Veuillez sélectionner...').'</option>';

        foreach ($options as $option) {
            if (!is_array($option)) {
                continue;
            }

            $value = isset($option['value']) && is_scalar($option['value']) ? (string) $option['value'] : '';
            $optionLabel = isset($option['label']) && is_scalar($option['label']) ? (string) $option['label'] : $value;
            $html .= '<option value="'.esc_attr($value).'" '.selected($selectedValue, $value, false).'>'.esc_html($optionLabel).'</option>';
        }

        $html .= '</select>';

        return $html;
    }

    private function renderChoices(array $input, int $formId, string $key, string $type, string $label, bool $required, mixed $default, bool $showLabel): string 
    {
        $options = is_array($input['options'] ?? null) ? $input['options'] : [];
        $legendClass = $showLabel ? 'filemaker-field__label' : 'screen-reader-text';
        $html = '<fieldset class="filemaker-field filemaker-field--'.esc_attr($type).'">';
        $html .= '<legend class="'.esc_attr($legendClass).'">'.esc_html($label);

        if ($required) {
            $html .= ' <span class="filemaker-field__required" aria-hidden="true">*</span>';
        }

        $html .= '</legend>';
        $html .= '<div class="filemaker-field__choices">';

        $defaultValues = is_array($default) ? array_map('strval', $default) : [(string) $default];

        foreach ($options as $index => $option) {
            if (!is_array($option)) {
                continue;
            }

            $value = isset($option['value']) && is_scalar($option['value']) ? (string) $option['value'] : '';
            $optionLabel = isset($option['label']) && is_scalar($option['label']) ? (string) $option['label'] : $value;
            $optionId = wp_unique_id("fm-$formId-".sanitize_key($key)."-option-");
            $name = $type === 'checkbox' ? $key . '[]' : $key;
            $checked = in_array($value, $defaultValues, true);

            $html .= '<label class="filemaker-field__choice" for="'.esc_attr($optionId).'">';
            $html .= '<input class="filemaker-field__choice-control" id="'.esc_attr($optionId).'" type="'.esc_attr($type).'" name="'.esc_attr($name).'" value="'.esc_attr($value).'"';

            if ($type === 'radio' && $required) {
                $html .= ' required aria-required="true"';
            }

            if ($checked) {
                $html .= ' checked';
            }

            $html .= '>';
            $html .= '<span>'.esc_html($optionLabel).'</span>';
            $html .= '</label>';
        }

        $html .= '</div>';
        $html .= '</fieldset>';

        return $html;
    }

    private function fieldId(int $formId, string $key): string 
    {
        $safeKey = sanitize_key($key);

        if ($safeKey === '') {
            $safeKey = 'field';
        }
        
        return wp_unique_id("fm-$formId-$safeKey-");
    }
}