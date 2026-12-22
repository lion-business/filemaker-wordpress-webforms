<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\FieldDefinitionValidator;
use stdClass;

defined('ABSPATH') || exit;

final class CanonicalSubmittedValues
{
    /**
     * Definition and deployed keys must come from authoritative server state.
     * This validates values/composition, not publication or context authentication.
     *
     * @param array<array-key, mixed> $deployedKeys
     */
    public function validate(stdClass $definition, ParsedSubmission $request, array $deployedKeys): stdClass 
    {
        if (!in_array($request->encoding, ['json', 'html'], true) || !array_is_list($deployedKeys) || count($deployedKeys) > 200) {
            throw new ContractViolation('PLACEMENT_INVALID');
        }

        $fields = [];

        foreach ($definition->fields as $field) {
            $fields[$field->key] = $field;
        }

        $deployed = [];

        foreach ($deployedKeys as $key) {
            if (!is_string($key) || !isset($fields[$key]) || isset($deployed[$key])) {
                throw new ContractViolation('PLACEMENT_INVALID');
            }

            $deployed[$key] = true;
        }

        foreach ($fields as $key => $field) {
            if ($field->type !== 'hidden' && ($field->required ?? false) && !isset($deployed[$key])) {
                throw new ContractViolation('PLACEMENT_REQUIRED_FIELD_MISSING');
            }
        }

        foreach (get_object_vars($request->values) as $key => $value) {
            if (!isset($fields[$key]) || (!isset($deployed[$key]) && $fields[$key]->type !== 'hidden')) {
                throw new ContractViolation('SUBMISSION_FIELD_NOT_DEPLOYED', '/values');
            }
        }

        $result = new stdClass();

        foreach ($fields as $key => $field) {
            $path = "/values/$key";
            $exists = property_exists($request->values, $key);

            if ($field->type === 'hidden') {
                if ($exists && !is_string($request->values->{$key})) {
                    throw new ContractViolation('FIELD_TYPE_INVALID', $path);
                }

                $value = $field->default;
            } elseif (!isset($deployed[$key])) {
                continue;
            } elseif (!$exists) {
                $value = match ($field->type) {
                    'checkbox' => [],
                    'number', 'currency' => null,
                    default => ''
                };
            } else {
                $value = $this->typed($field, $request->values->{$key}, $request->encoding, $path);
            }

            $empty = $value === '' || $value === null || $value === [];
            $blankRequiredText = is_string($value) && $field->type !== 'password' && trim($value) === '';

            if (($field->required ?? false) && ($empty || $blankRequiredText)) {
                throw new ContractViolation('FIELD_REQUIRED', $path);
            }

            if (!$empty) {
                $candidate = clone $field;
                $candidate->default = $value;

                try {
                    (new FieldDefinitionValidator())->validate($candidate, $path);

                } catch (ContractViolation $e) {
                    $code = match ($e->reason) {
                        'DEFAULT_OPTION_INVALID' => 'FIELD_OPTION_INVALID',
                        'DEFAULT_FORMAT_INVALID' => 'FIELD_FORMAT_INVALID',
                        'DEFAULT_LENGTH_INVALID' => 'FIELD_LENGTH_INVALID',
                        'DEFAULT_OUT_OF_RANGE' => 'FIELD_OUT_OF_RANGE',
                        'DEFAULT_STEP_MISMATCH' => 'FIELD_STEP_INVALID',
                        'NUMBER_OUT_OF_RANGE' => 'FIELD_NUMBER_INVALID',
                        default => 'FORM_DEFINITION_INVALID'
                    };

                    throw new ContractViolation($code, $path);
                }
            }

            $result->{$key} = $value;
        }

        if (strlen(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) > PublicSubmissionParser::MAX_BYTES) {
            throw new ContractViolation('SUBMISSION_VALUES_TOO_LARGE');
        }

        return $result;
    }

    private function typed(stdClass $field, mixed $value, string $encoding, string $path): mixed 
    {
        if ($field->type === 'number') {
            if ($encoding === 'html') {
                if (!is_string($value)) {
                    throw new ContractViolation('FIELD_TYPE_INVALID', $path);
                }

                if ($value === '') {
                    return null;
                }

                if (strlen($value) > 128 || preg_match('/^-?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/D', $value) !== 1) {
                    throw new ContractViolation('FIELD_NUMBER_INVALID', $path);
                }

                $value = (float) $value;

                if (is_finite($value) && abs($value) <= 9007199254740991 && floor($value) === $value) {
                    $value = (int) $value;
                }
            }

            if ($value !== null && !is_int($value) && !is_float($value)) {
                throw new ContractViolation('FIELD_TYPE_INVALID', $path);
            }

            if (is_float($value) && !is_finite($value)) {
                throw new ContractViolation('FIELD_NUMBER_INVALID', $path);
            }

            return $value;
        }

        if ($field->type === 'currency') {
            if ($encoding === 'html' && $value === '') {
                return null;
            }

            if ($value === null) {
                return null;
            }

            if (!is_string($value)) {
                throw new ContractViolation('FIELD_TYPE_INVALID', $path);
            }

            if (strlen($value) > 64 || preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $value) !== 1) {
                throw new ContractViolation('FIELD_CURRENCY_INVALID', $path);
            }

            return $value;
        }

        if ($field->type === 'checkbox') {
            if (!is_array($value) || !array_is_list($value) || count($value) > 100) {
                throw new ContractViolation('FIELD_TYPE_INVALID', $path);
            }

            $seen = [];

            foreach ($value as $item) {
                if (!is_string($item) || !$this->text($item, 20000) || preg_match_all('/./us', $item) > 255 || isset($seen['value:'.$item])) {
                    throw new ContractViolation('FIELD_TYPE_INVALID', $path);
                }

                $seen['value:'.$item] = true;
            }

            return $value;
        }

        if (!is_string($value) || !$this->text($value, 20000)) {
            throw new ContractViolation('FIELD_TYPE_INVALID', $path);
        }

        return $value;
    }

    private function text(string $value, int $limit): bool
    {
        return strlen($value) <= $limit && preg_match('//u', $value) === 1 && !str_contains($value, "\0");
    }
}