<?php

declare(strict_types=1);

use FileMakerForms\Forms\Validators\SubmissionOptionValidator;

it('accepts a valid radio option', function (): void {
    expect((new SubmissionOptionValidator())->validate('Oui', choiceInput(), 'radio'))->toBe('Oui');
});

it('rejects a modified radio option', function (): void {
    expect(fn () => (new SubmissionOptionValidator())->validate('HACKED', choiceInput(), 'radio'))
    ->toThrow(RuntimeException::class, 'Invalid form option submitted.');
});

it('accepts a valid select option', function (): void {
    expect((new SubmissionOptionValidator())->validate('Non', choiceInput(), 'select'))->toBe('Non');
});

it('rejects a modified select option', function (): void {
    expect(fn () => (new SubmissionOptionValidator())->validate('Something else', choiceInput(), 'select'))
    ->toThrow(RuntimeException::class, 'Invalid form option submitted.');
});

it('accepts several valid checkbox values', function (): void {
    expect((new SubmissionOptionValidator())->validate(['Oui', 'Non'], choiceInput(), 'checkbox'))->toBe(['Oui', 'Non']);
});

it('rejects one invalid value in a checkbox group', function (): void {
    expect(fn () => (new SubmissionOptionValidator())->validate(['Oui', 'HACKED'], choiceInput(), 'checkbox'))
    ->toThrow(RuntimeException::class, 'Invalid checkbox option submitted.');
});

it('allows an empty optional radio or select', function (string $type): void {
    expect((new SubmissionOptionValidator())->validate('', choiceInput(), $type))->toBe('');
})->with(['radio', 'select']);

it('normalizes an empty checkbox submission to an empty array', function (): void {
    expect((new SubmissionOptionValidator())->validate('', choiceInput(), 'checkbox'))->toBe([]);
});

it('does not modify unrelated field types', function (): void {
    expect((new SubmissionOptionValidator())->validate('hello', [], 'text'))->toBe('hello');
});