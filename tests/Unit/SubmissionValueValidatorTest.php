<?php

declare(strict_types=1);

it('rejects an empty required field', function (): void {
    expect(fn () => valueValidator()->validate('', ['required' => true], 'text'))
    ->toThrow(RuntimeException::class, 'Required field missing.');
});

it('allows an empty optional field', function (): void {
    valueValidator()->validate('', ['required' => false], 'text');
    expect(true)->toBeTrue();
});


it('rejects an empty required checkbox group', function (): void {
    expect(fn () => valueValidator()->validate([], ['required' => true], 'checkbox'))
    ->toThrow(RuntimeException::class, 'Required field missing.');
});

it('accepts a populated required checkbox group', function (): void {
    valueValidator()->validate(['A'], ['required' => true], 'checkbox');
    expect(true)->toBeTrue();
});

it('rejects arrays for scalar fields', function (): void {
    expect(fn () => valueValidator()->validate(['hacked'], [], 'text'))
    ->toThrow(RuntimeException::class, 'Invalid submitted value.');
});

it('accepts a valid number within range', function (): void {
    valueValidator()->validate('25', ['min' => 10, 'max' => 30], 'number');
    expect(true)->toBeTrue();
});

it('rejects a number below minimum', function (): void {
    expect(fn () => valueValidator()->validate('5', ['min' => 10], 'number'))
    ->toThrow(RuntimeException::class, 'Numeric value is below the allowed minimum.');
});

it('rejects a number above maximum', function (): void {
    expect(fn () => valueValidator()->validate('50', ['max' => 30], 'number'))
    ->toThrow(RuntimeException::class, 'Numeric value is above the allowed maximum.');
});

it('rejects non numeric data for number fields', function (): void {
    expect(fn () => valueValidator()->validate('abc', [], 'number'))
    ->toThrow(RuntimeException::class, 'Invalid numeric value.');
});

it('accepts a valid public email', function (): void {
    valueValidator()->validate('person@example.ch', [], 'email');
    expect(true)->toBeTrue();
});

it('rejects the numeric tld email regression', function (): void {
    expect(fn () => valueValidator()->validate('bbb@134.56', [], 'email'))
    ->toThrow(RuntimeException::class, 'Invalid email address.');
});

it('accepts http and https URLs', function (string $url): void {
    valueValidator()->validate($url, [], 'url');
    expect(true)->toBeTrue();
}
)->with([
    'http' => 'http://example.com',
    'https' => 'https://example.com/path'
]);

it('rejects non http URLs', function (): void {
    expect(fn () => valueValidator()->validate('javascript:alert(1)', [], 'url'))
    ->toThrow(RuntimeException::class, 'Invalid URL.');
});

it('accepts a valid calendar date', function (): void {
    valueValidator()->validate('2028-02-29', [], 'date');
    expect(true)->toBeTrue();
});

it('rejects an impossible calendar date', function (): void {
    expect(fn () => valueValidator()->validate('2026-02-30', [], 'date'))
    ->toThrow(RuntimeException::class, 'Invalid date.');
});

it('accepts valid time', function (): void {
    valueValidator()->validate('23:59', [], 'time');
    expect(true)->toBeTrue();
});

it('rejects invalid time', function (): void {
    expect(fn () => valueValidator()->validate('25:00', [], 'time'))
    ->toThrow(RuntimeException::class, 'Invalid time.');
});

it('accepts valid datetime', function (): void {
    valueValidator()->validate('2028-02-29T14:30', [], 'datetime');
    expect(true)->toBeTrue();
});

it('rejects datetime with impossible date', function (): void {
    expect(fn () => valueValidator()->validate('2026-02-30T14:30', [], 'datetime'))
    ->toThrow(RuntimeException::class, 'Invalid date and time.');
});

it('enforces minimum length', function (): void {
    expect(fn () => valueValidator()->validate('abc', ['validation' => ['min_length' => 5]], 'text'))
    ->toThrow(RuntimeException::class, 'Submitted value is shorter than allowed.');
});

it('enforces maximum length', function (): void {
    expect(fn () => valueValidator()->validate('abcdef', ['validation' => ['max_length' => 5]], 'text'))
    ->toThrow(RuntimeException::class, 'Submitted value is longer than allowed.');
});