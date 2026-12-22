<?php

namespace FileMakerForms\Forms\Validators;

use RuntimeException;

defined('ABSPATH') || exit;

class SubmissionValueValidator
{
    public function validate(mixed $value, array $input, string $type): void 
    {
        $required = !empty($input['required']);
        
        if ($required && $this->isEmpty($value)) {
            throw new RuntimeException('Required field missing.');
        }

        if ($this->isEmpty($value)) {
            return;
        }

        if (is_array($value)) {
            if ($type !== 'checkbox') {
                throw new RuntimeException('Invalid submitted value.');
            }

            return;
        }

        if (!is_scalar($value)) {
            throw new RuntimeException('Invalid submitted value.');
        }

        $value = (string) $value;

        switch ($type) {
            case 'email':
                if (!(new PublicEmailValidator())->isValid($value)) {
                    throw new RuntimeException('Invalid email address.');
                }
            break;
            case 'url':
                if (!$this->isHttpUrl($value)) {
                    throw new RuntimeException('Invalid URL.');
                }
            break;
            case 'number':
            case 'currency':
                if (!is_numeric($value)) {
                    throw new RuntimeException('Invalid numeric value.');
                }
                
                if (isset($input['min']) && is_numeric($input['min']) && (float) $value < (float) $input['min']) {
                    throw new RuntimeException('Numeric value is below the allowed minimum.');
                }

                if (isset($input['max']) && is_numeric($input['max']) && (float) $value > (float) $input['max']) {
                    throw new RuntimeException('Numeric value is above the allowed maximum.');
                }
            break;
            case 'date':
                if (!$this->isDate($value)) {
                    throw new RuntimeException('Invalid date.');
                }
            break;
            case 'time':
                if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $value)) {
                    throw new RuntimeException('Invalid time.');
                }
            break;
            case 'datetime':
                if (!$this->isDateTime($value)) {
                    throw new RuntimeException('Invalid date and time.');
                }
            break;
        }

        $validation = is_array($input['validation'] ?? null) ? $input['validation'] : [];
        $length = function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);

        if (isset($validation['min_length']) && is_numeric($validation['min_length']) && $length < (int) $validation['min_length']) {
            throw new RuntimeException('Submitted value is shorter than allowed.');
        }

        if (isset($validation['max_length']) && is_numeric($validation['max_length']) && $length > (int) $validation['max_length']) {
            throw new RuntimeException('Submitted value is longer than allowed.');
        }
    }

    private function isEmpty(mixed $value): bool 
    {
        if (is_array($value)) {
            return $value === [];
        }

        if ($value === null) {
            return true;
        }

        return trim((string) $value) === '';
    }

    private function isHttpUrl(string $value): bool 
    {
        $parts = parse_url($value);

        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ( $parts['scheme'] ?? ''));

        return in_array($scheme, ['http', 'https'], true) && !empty($parts['host']);
    }

    private function isDate(string $value): bool 
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches)) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    private function isDateTime(string $value): bool 
    {
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})T(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $value, $matches)) {
            return false;
        }

        return $this->isDate($matches[1]);
    }
}