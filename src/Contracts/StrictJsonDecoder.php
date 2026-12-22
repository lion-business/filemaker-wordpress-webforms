<?php

declare(strict_types=1);

namespace FileMakerForms\Contracts;

use InvalidArgumentException;
use JsonException;

defined('ABSPATH') || exit;

final class StrictJsonDecoder
{
    public const MAX_BYTES = 1048576;
    public const MAX_DEPTH = 32;
    public const MAX_STRING_BYTES = 20000;
    private int $maxStringBytes = self::MAX_STRING_BYTES;

    public function decode(string $json, int $maxBytes = self::MAX_BYTES, int $maxStringBytes = self::MAX_STRING_BYTES): mixed 
    {
        if ($maxBytes < 1 || $maxBytes > self::MAX_BYTES || $maxStringBytes < 1 || $maxStringBytes > self::MAX_BYTES) {
            throw new InvalidArgumentException('Invalid trusted JSON limits.');
        }

        $this->maxStringBytes = $maxStringBytes;

        if (strlen($json) > $maxBytes) {
            throw new ContractViolation('JSON_TOO_LARGE');
        }

        try {
            $document = json_decode($json, false, self::MAX_DEPTH + 1, JSON_THROW_ON_ERROR);

        } catch (JsonException $e) {
            throw new ContractViolation($e->getCode() === JSON_ERROR_DEPTH ? 'JSON_TOO_DEEP' : 'JSON_INVALID');

        }

        $offset = 0;
        $this->scanValue($json, $offset);

        return $document;
    }

    private function scanValue(string $json, int &$offset): void
    {
        $this->whitespace($json, $offset);
        $token = $json[$offset];

        if ($token === '{') {
            $offset++;
            $seen = [];
            $this->whitespace($json, $offset);

            if ($json[$offset] === '}') {
                $offset++;
                return;
            }

            while (true) {
                $this->whitespace($json, $offset);
                $keyOffset = $offset;
                $key = 'key:'.$this->scanString($json, $offset);

                if (isset($seen[$key])) {
                    throw new ContractViolation('JSON_DUPLICATE_MEMBER', '', $keyOffset);
                }

                $seen[$key] = true;
                $this->whitespace($json, $offset);

                $offset++;

                $this->scanValue($json, $offset);
                $this->whitespace($json, $offset);

                if ($json[$offset++] === '}') {
                    return;
                }
            }
        }

        if ($token === '[') {
            $offset++;
            $this->whitespace($json, $offset);

            if ($json[$offset] === ']') {
                $offset++;
                return;
            }

            while (true) {
                $this->scanValue($json, $offset);
                $this->whitespace($json, $offset);

                if ($json[$offset++] === ']') {
                    return;
                }
            }
        }

        if ($token === '"') {
            $this->scanString($json, $offset);
            return;
        }

        $start = $offset;
        $offset += strcspn($json, ",]} \t\r\n", $offset);
        $literal = substr($json, $start, $offset - $start);

        if (!in_array($literal, ['true', 'false', 'null'], true) && !is_finite((float) $literal)) {
            throw new ContractViolation('JSON_NON_FINITE_NUMBER', '', $start);
        }
    }

    private function scanString(string $json, int &$offset): string
    {
        $start = $offset++;

        while ($json[$offset] !== '"') {
            $offset += $json[$offset] === '\\' ? 2 : 1;
        }

        $offset++;

        /** @var string $value */
        $value = json_decode(substr($json, $start, $offset - $start), false, 2, JSON_THROW_ON_ERROR);

        if (strlen($value) > $this->maxStringBytes) {
            throw new ContractViolation('JSON_STRING_TOO_LARGE', '', $start);
        }

        return $value;
    }

    private function whitespace(string $json, int &$offset): void
    {
        $offset += strspn($json, " \t\r\n", $offset);
    }
}