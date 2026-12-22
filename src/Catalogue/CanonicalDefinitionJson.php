<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use stdClass;

defined('ABSPATH') || exit;

final class CanonicalDefinitionJson
{
    public static function encode(stdClass $definition): string
    {
        return json_encode(self::ordered($definition), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function ordered(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);

            $result = new stdClass();

            foreach ($properties as $key => $item) {
                $result->{$key} = self::ordered($item);
            }

            return $result;
        }

        if (is_array($value)) {
            return array_map(self::ordered(...), $value);
        }

        return is_float($value) && $value == 0.0 ? 0 : $value;
    }
}