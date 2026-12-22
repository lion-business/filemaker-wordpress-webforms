<?php

declare(strict_types=1);

namespace FileMakerForms\Contracts;

use InvalidArgumentException;

defined('ABSPATH') || exit;

final class DecimalMath
{
    public static function compare(string $left, string $right): int
    {
        [$a, $b] = self::align([$left, $right]);

        if ($a[0] !== $b[0]) {
            return $a[0] <=> $b[0];
        }

        return $a[0] * self::unsignedCompare($a[1], $b[1]);
    }

    public static function onStep(string $value, string $base, string $step): bool 
    {
        if (self::compare($step, '0') <= 0) {
            throw new InvalidArgumentException('Step must be positive.');
        }

        [$a, $b, $s] = self::align([$value, $base, $step]);

        if ($a[0] !== $b[0]) {
            $distance = self::add($a[1], $b[1]);
        } elseif (self::unsignedCompare($a[1], $b[1]) >= 0) {
            $distance = self::subtract($a[1], $b[1]);
        } else {
            $distance = self::subtract($b[1], $a[1]);
        }

        $remainder = '0';

        foreach (str_split($distance) as $digit) {
            $remainder = self::trim($remainder.$digit);

            while (self::unsignedCompare($remainder, $s[1]) >= 0) {
                $remainder = self::subtract($remainder, $s[1]);
            }
        }

        return $remainder === '0';
    }

    // Currency strings never pass through this method.
    public static function fromNumber(int|float $number): string
    {
        if (!is_finite((float) $number)) {
            throw new InvalidArgumentException('Number must be finite.');
        }

        $literal = strtolower(json_encode($number, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));

        if (!str_contains($literal, 'e')) {
            return $literal;
        }

        [$mantissa, $exponent] = explode('e', $literal);
        $negative = str_starts_with($mantissa, '-');
        $mantissa = ltrim($mantissa, '-');

        [$whole, $fraction] = array_pad(explode('.', $mantissa), 2, '');
        $digits = $whole.$fraction;
        $point = strlen($whole) + (int) $exponent;

        if ($point <= 0) {
            $decimal = '0.'.str_repeat('0', -$point).$digits;
        } elseif ($point >= strlen($digits)) {
            $decimal = $digits.str_repeat('0', $point - strlen($digits));
        } else {
            $decimal = substr($digits, 0, $point).'.'.substr($digits, $point);
        }

        return ($negative ? '-' : '').$decimal;
    }

    /**
     * @param list<string> $values
     * @return list<array{int, string}>
     */
    private static function align(array $values): array
    {
        $parts = [];
        $scale = 0;

        foreach ($values as $value) {
            if (strlen($value) > 512 || preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $value) !== 1) {
                throw new InvalidArgumentException('Invalid decimal representation.');
            }

            $sign = str_starts_with($value, '-') ? -1 : 1;
            [$whole, $fraction] = array_pad(explode('.', ltrim($value, '-')), 2, '');
            $digits = self::trim($whole.$fraction);

            $parts[] = [$digits === '0' ? 1 : $sign, $digits, strlen($fraction)];

            $scale = max($scale, strlen($fraction));
        }

        $aligned = [];

        foreach ($parts as $part) {
            $aligned[] = [$part[0], self::trim($part[1].str_repeat('0', $scale - $part[2]))];
        }

        return $aligned;
    }

    private static function unsignedCompare(string $left, string $right): int 
    {
        return (strlen($left) <=> strlen($right)) ?: (strcmp($left, $right) <=> 0);
    }

    private static function add(string $left, string $right): string 
    {
        $i = strlen($left) - 1;
        $j = strlen($right) - 1;
        $carry = 0;
        $result = '';

        while ($i >= 0 || $j >= 0 || $carry !== 0) {
            $sum = ($i >= 0 ? (int) $left[$i--] : 0) + ($j >= 0 ? (int) $right[$j--] : 0) + $carry;
            $result = (string) ($sum % 10).$result;
            $carry = intdiv($sum, 10);
        }

        return self::trim($result);
    }

    private static function subtract(string $left, string $right): string 
    {
        $j = strlen($right) - 1;
        $borrow = 0;
        $result = '';

        for ($i = strlen($left) - 1; $i >= 0; $i--) {
            $digit = (int) $left[$i] - ($j >= 0 ? (int) $right[$j--] : 0) - $borrow;
            $borrow = $digit < 0 ? 1 : 0;

            $result = (string) ($digit + ($borrow ? 10 : 0)).$result;
        }

        return self::trim($result);
    }

    private static function trim(string $digits): string
    {
        return ltrim($digits, '0') ?: '0';
    }
}