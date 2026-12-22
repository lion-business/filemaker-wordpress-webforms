<?php

declare(strict_types=1);

namespace FileMakerForms\Contracts;

use JsonException;

defined('ABSPATH') || exit;

final class FieldDefaultValue
{
    /** @return string|int|float|list<string> */
    public static function fromText(string $type, string $text): string|int|float|array
    {
        if (strlen($text) > 20000 || preg_match('//u', $text) !== 1 || str_contains($text, "\0")) {
            throw new ContractViolation('DEFAULT_FORMAT_INVALID');
        }

        if ($type === 'checkbox') {
            $text = str_replace(["\r\n", "\r"], "\n", $text);

            return $text === '' ? [] : explode("\n", $text);
        }

        if ($type !== 'number') {
            return $text;
        }

        if (preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?$/D', $text) !== 1) {
            throw new ContractViolation('DEFAULT_FORMAT_INVALID');
        }

        try {
            $number = json_decode($text, false, 2, JSON_THROW_ON_ERROR);

        } catch (JsonException) {
            throw new ContractViolation('DEFAULT_FORMAT_INVALID');
        }

        if ((!is_int($number) && !is_float($number)) || (is_float($number) && !is_finite($number))) {
            throw new ContractViolation('DEFAULT_FORMAT_INVALID');
        }

        return $number;
    }
}