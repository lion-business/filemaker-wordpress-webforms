<?php

declare(strict_types=1);

use FileMakerForms\Contracts\DecimalMath;

it('compares decimals without floating point conversion', function(string $left, string $right, int $expected): void {
    expect(DecimalMath::compare($left, $right))->toBe($expected);
    expect(DecimalMath::compare($right, $left))->toBe(-$expected);
})->with([
    ['10.00', '10', 0],
    ['-0.000', '0', 0],
    ['-1.01', '-1', -1],
    ['0.00001', '0.00002', -1],
    ['100', '99.999', 1],
    ['-0.01', '0.01', -1],
    ['999999999999999999999999999999.01', '999999999999999999999999999999.02', -1]
]);

it('checks exact steps including negative bases and large amounts', function(string $value, string $base, string $step, bool $expected): void {
    expect(DecimalMath::onStep($value, $base, $step))->toBe($expected);
})->with([
    ['0.30', '0', '0.10', true],
    ['0.31', '0', '0.10', false],
    ['0.15', '0.05', '0.10', true],
    ['0.10', '0.05', '0.10', false],
    ['-0.10', '0', '0.05', true],
    ['0.10', '-0.10', '0.20', true],
    ['-0.15', '-0.10', '0.10', false],
    ['0', '0', '0.01', true],
    ['999999999999999999999999999999.03', '0', '0.02', false],
    ['999999999999999999999999999999.04', '0', '0.02', true]
]);

it('rejects unsupported decimal spelling', function(string $value): void {
    expect(fn() => DecimalMath::compare($value, '0'))->toThrow(InvalidArgumentException::class);
})->with(['+1', '01', '1e2', '1,00', '.1', '1.', '', str_repeat('1', 513)]);

it('rejects nonpositive decimal steps', function(string $step): void {
    expect(fn() => DecimalMath::onStep('1', '0', $step))->toThrow(InvalidArgumentException::class);
})->with(['0', '-0.00', '-0.01']);

it('expands numeric exponent notation for exact step comparison', function(int|float $number, string $expected): void {
    $decimal = DecimalMath::fromNumber($number);

    expect($decimal)->not->toContain('e');
    expect(DecimalMath::compare($decimal, $expected))->toBe(0);
})->with([
    [0.3, '0.3'],
    [5e-7, '0.0000005'],
    [-1e-7, '-0.0000001'],
    [1e16, '10000000000000000'],
    [1e-100, '0.'.str_repeat('0', 99).'1']
]);

it('rejects a nonfinite PHP number', function(): void {
    expect(fn() => DecimalMath::fromNumber(INF))->toThrow(InvalidArgumentException::class);
});