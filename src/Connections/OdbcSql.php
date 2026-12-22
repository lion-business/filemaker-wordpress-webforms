<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use InvalidArgumentException;
use stdClass;

defined('ABSPATH') || exit;

final class OdbcSql
{
    public static function identifier(string $name): string
    {
        if (trim($name) === '' || strlen($name) > 255 || preg_match('//u', $name) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $name) !== 0) {
            throw new InvalidArgumentException('ODBC_IDENTIFIER_INVALID');
        }

        return '"'.str_replace('"', '""', $name).'"';
    }

    /**
     * @param array<string, string> $mapping
     * @return array{sql: string, parameters: list<string>}
     */
    public function insert(string $table, array $mapping, stdClass $values): array 
    {
        $columns = [];
        $parameters = [];

        foreach ($mapping as $key => $destination) {
            if (!property_exists($values, $key)) {
                continue;
            }

            $value = $values->{$key};

            if (is_array($value)) {
                foreach ($value as $item) {
                    if (!is_string($item)) {
                        throw new InvalidArgumentException('TARGET_VALUE_INVALID');
                    }
                }

                $value = implode("\r", $value);
            }

            if ((!is_string($value) && !is_int($value) && !is_float($value)) || (is_float($value) && !is_finite($value))) {
                throw new InvalidArgumentException('TARGET_VALUE_INVALID');
            }

            $columns[] = self::identifier($destination);
            $parameters[] = (string) $value;
        }

        if ($columns === [] || count($columns) > 2000) {
            throw new InvalidArgumentException('TARGET_MAPPING_REQUIRED');
        }

        return ['sql' => 'INSERT INTO '.self::identifier($table).' ('.implode(',', $columns).') VALUES ('.implode(',', array_fill(0, count($columns), '?')).')', 'parameters' => $parameters];
    }
}