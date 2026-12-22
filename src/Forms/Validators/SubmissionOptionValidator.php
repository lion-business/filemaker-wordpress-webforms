<?php

namespace FileMakerForms\Forms\Validators;

use RuntimeException;

defined('ABSPATH') || exit;

class SubmissionOptionValidator
{
    public function validate(mixed $value, array $input, string $type): mixed 
    {
        if (!in_array($type, ['select', 'radio', 'checkbox'], true)) {
            return $value;
        }

        $options = is_array($input['options'] ?? null) ? $input['options'] : [];
        $allowed = [];

        foreach ($options as $option) {
            if (!is_array($option) || !array_key_exists('value', $option) || !is_scalar($option['value'])) {
                continue;
            }

            $allowed[] = (string) $option['value'];
        }

        if ($type === 'checkbox') {
            if ($value === '') {
                return [];
            }

            if (!is_array($value)) {
                throw new RuntimeException('Invalid checkbox value.');
            }

            foreach ($value as $item) {
                if (!is_scalar($item) || !in_array((string) $item, $allowed, true)) {
                    throw new RuntimeException('Invalid checkbox option submitted.');
                }
            }

            return array_values($value);
        }

        if ($value === '') {
            return '';
        }

        if (!is_scalar($value) || !in_array((string) $value, $allowed, true)) {
            throw new RuntimeException('Invalid form option submitted.');
        }

        return $value;
    }
}