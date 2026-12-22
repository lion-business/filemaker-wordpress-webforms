<?php

declare(strict_types=1);

namespace FileMakerForms\Contracts;

use FileMakerForms\Forms\Validators\PublicEmailValidator;
use stdClass;

defined('ABSPATH') || exit;

final class FieldDefinitionValidator
{
    public function validate(stdClass $field, string $path): void
    {
        $rules = $field->validation ?? new stdClass();

        if (in_array($field->type, ['number', 'currency'], true)) {
            $this->numeric($field, $rules, $path);
            return;
        }

        if (isset($rules->min_length, $rules->max_length) && $rules->min_length > $rules->max_length) {
            throw new ContractViolation('CONSTRAINT_RANGE_INVALID', "$path/validation");
        }

        $options = [];

        foreach ($field->options ?? [] as $index => $option) {
            $key = 'value:'.$option->value;

            if (isset($options[$key])) {
                throw new ContractViolation('FIELD_DUPLICATE_OPTION_VALUE', "$path/options/$index/value");
            }

            $options[$key] = true;
        }

        if (!property_exists($field, 'default')) {
            return;
        }

        $default = $field->default;

        if (in_array($field->type, ['select', 'radio', 'checkbox'], true)) {
            foreach (is_array($default) ? $default : [$default] as $value) {
                if (!isset($options['value:'.$value])) {
                    throw new ContractViolation('DEFAULT_OPTION_INVALID', "$path/default");
                }
            }

            return;
        }

        $length = preg_match_all('/./us', $default);

        if ($length === false || (isset($rules->min_length) && $length < $rules->min_length) || (isset($rules->max_length) && $length > $rules->max_length)) {
            throw new ContractViolation('DEFAULT_LENGTH_INVALID', "$path/default");
        }

        if ($default !== '' && !$this->format($field->type, $default)) {
            throw new ContractViolation('DEFAULT_FORMAT_INVALID', "$path/default");
        }
    }

    public function assertSafeNumber(int|float $number, string $path): void 
    {
        if (!is_finite((float) $number) || $number > 9007199254740991 || $number < -9007199254740991) {
            throw new ContractViolation('NUMBER_OUT_OF_RANGE', $path);
        }
    }

    private function numeric(stdClass $field, stdClass $rules, string $path): void 
    {
        $values = [];

        foreach (['min', 'max', 'step'] as $key) {
            if (property_exists($rules, $key)) {
                if ($field->type === 'number') {
                    $this->assertSafeNumber($rules->{$key}, "$path/validation/$key");

                    $values[$key] = DecimalMath::fromNumber($rules->{$key});
                } else {
                    $values[$key] = $rules->{$key};
                }
            }
        }

        if (isset($values['min'], $values['max']) && DecimalMath::compare($values['min'], $values['max']) > 0) {
            throw new ContractViolation('CONSTRAINT_RANGE_INVALID', "$path/validation");
        }

        if (isset($values['step']) && DecimalMath::compare($values['step'], '0') <= 0) {
            throw new ContractViolation('CONSTRAINT_STEP_INVALID', "$path/validation/step");
        }

        if (!property_exists($field, 'default')) {
            return;
        }

        if ($field->type === 'number') {
            $this->assertSafeNumber($field->default, "$path/default");

            $default = DecimalMath::fromNumber($field->default);
        } else {
            $default = $field->default;
        }

        if ((isset($values['min']) && DecimalMath::compare($default, $values['min']) < 0) || (isset($values['max']) && DecimalMath::compare($default, $values['max']) > 0)) {
            throw new ContractViolation('DEFAULT_OUT_OF_RANGE', "$path/default");
        }

        if (isset($values['step']) && !DecimalMath::onStep($default, $values['min'] ?? '0', $values['step'])) {
            throw new ContractViolation('DEFAULT_STEP_MISMATCH', "$path/default");
        }
    }

    private function format(string $type, string $value): bool
    {
        return match ($type) {
            'email' => trim($value) === $value && (new PublicEmailValidator())->isValid($value),
            'url' => $this->url($value),
            'date' => $this->date($value),
            'time' => preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?$/D', $value) === 1,
            'datetime' => $this->datetime($value),
            default => true
        };
    }

    private function date(string $value): bool
    {
        return preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private function datetime(string $value): bool
    {
        $parts = explode('T', $value);

        return count($parts) === 2 && $this->date($parts[0]) && $this->format('time', $parts[1]);
    }

    private function url(string $value): bool
    {
        $parts = parse_url($value);

        return filter_var($value, FILTER_VALIDATE_URL) !== false && is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) && !isset($parts['user'])
            && !isset($parts['pass']) && preg_match('/[\x00-\x20\x7f]/', $value) === 0;
    }
}