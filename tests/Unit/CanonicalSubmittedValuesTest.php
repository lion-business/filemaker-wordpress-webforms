<?php
declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\CanonicalSubmittedValues;
use FileMakerForms\Submission\PublicSubmissionParser;

it('requires actual submitted values instead of falling back to configured defaults', function(): void {
    $form = submissionTestDefinition([['key' => 'email', 'type' => 'email', 'required' => true, 'default' => 'default@example.com']]);

    expect(fn() => (new CanonicalSubmittedValues())->validate($form, parsedSubmissionValues(new stdClass()), ['email']))->toThrow(ContractViolation::class, 'FIELD_REQUIRED');
});

it('uses server-owned hidden values and normalizes missing optional inputs', function(): void {
    $form = submissionTestDefinition([
        ['key' => 'source', 'type' => 'hidden', 'default' => 'trusted'],
        ['key' => 'quantity', 'type' => 'number'],
        ['key' => 'money', 'type' => 'currency'],
        ['key' => 'choice', 'type' => 'checkbox', 'options' => [['value' => 'a', 'label' => ['en_US' => 'A']]]],
        ['key' => 'text'],
        ['key' => 'unplaced']
    ]);

    $values = (new CanonicalSubmittedValues())->validate($form, parsedSubmissionValues((object) ['source' => 'forged']), ['quantity', 'money', 'choice', 'text']);

    expect($values->source)->toBe('trusted');
    expect($values->quantity)->toBeNull();
    expect($values->money)->toBeNull();
    expect($values->choice)->toBe([]);
    expect($values->text)->toBe('');
    expect(property_exists($values, 'unplaced'))->toBeFalse();
});

it('rejects fields outside the trusted placement and incomplete required placements', function(): void {
    $form = submissionTestDefinition([['key' => 'placed'], ['key' => 'unplaced']]);

    expect(fn() => (new CanonicalSubmittedValues())->validate($form, parsedSubmissionValues((object) ['unplaced' => 'private']), ['placed']))->toThrow(ContractViolation::class, 'SUBMISSION_FIELD_NOT_DEPLOYED');

    $required = submissionTestDefinition([['key' => 'email', 'type' => 'email', 'required' => true]]);

    expect(fn() => (new CanonicalSubmittedValues())->validate($required, parsedSubmissionValues(new stdClass()), []))->toThrow(ContractViolation::class, 'PLACEMENT_REQUIRED_FIELD_MISSING');
});

it('accepts valid typed values without changing money or password strings', function(): void {
    $form = submissionTestDefinition([
        [
            'key' => 'quantity',
            'type' => 'number',
            'required' => true,
            'validation' => ['min' => 0, 'step' => 0.1],
        ],
        [
            'key' => 'money',
            'type' => 'currency',
            'validation' => ['step' => '0.01'],
        ],
        ['key' => 'password', 'type' => 'password']
    ]);

    $values = (new CanonicalSubmittedValues())->validate($form, parsedSubmissionValues((object) ['quantity' => 0, 'money' => '10.00', 'password' => '  exact password  ']), ['quantity', 'money', 'password']);

    expect($values->quantity)->toBe(0);
    expect($values->money)->toBe('10.00');
    expect($values->password)->toBe('  exact password  ');
    expect(property_exists($form->fields[2], 'default'))->toBeFalse();
});

it('rejects invalid submitted types formats options and numeric constraints', function(array $field, mixed $value, string $reason): void {
    $field['key'] = 'value';
    $form = submissionTestDefinition([$field]);

    expect(fn() => (new CanonicalSubmittedValues())->validate($form, parsedSubmissionValues((object) ['value' => $value]), ['value']))->toThrow(ContractViolation::class, $reason);
})->with([
    [['type' => 'number'], '1', 'FIELD_TYPE_INVALID'],
    [['type' => 'currency'], 1, 'FIELD_TYPE_INVALID'],
    [['type' => 'currency'], '1e2', 'FIELD_CURRENCY_INVALID'],
    [['type' => 'currency', 'validation' => ['step' => '0.02']], '999999999999999999999999.03', 'FIELD_STEP_INVALID'],
    [['type' => 'number', 'validation' => ['min' => 1]], 0, 'FIELD_OUT_OF_RANGE'],
    [['type' => 'number'], 9007199254740992, 'FIELD_NUMBER_INVALID'],
    [['type' => 'number', 'validation' => ['step' => 0.1]], 0.31, 'FIELD_STEP_INVALID'],
    [['type' => 'date'], '2023-02-29', 'FIELD_FORMAT_INVALID'],
    [['type' => 'datetime'], '2024-02-29T12:00Z', 'FIELD_FORMAT_INVALID'],
    [['type' => 'email'], ' person@example.com ', 'FIELD_FORMAT_INVALID'],
    [['type' => 'url'], 'javascript:alert(1)', 'FIELD_FORMAT_INVALID'],
    [['type' => 'text', 'validation' => ['max_length' => 1]], 'é🙂', 'FIELD_LENGTH_INVALID'],
    [['type' => 'text', 'required' => true], '  ', 'FIELD_REQUIRED'],
    [['type' => 'checkbox', 'options' => [['value' => 'a', 'label' => ['en_US' => 'A']]]], 'a', 'FIELD_TYPE_INVALID'],
    [['type' => 'checkbox', 'options' => [['value' => 'a', 'label' => ['en_US' => 'A']]]], ['b'], 'FIELD_OPTION_INVALID']
]);

it('converts HTML numbers explicitly while retaining currency strings', function(): void {
    $form = submissionTestDefinition([
        ['key' => 'quantity', 'type' => 'number'],
        ['key' => 'money', 'type' => 'currency']
    ]);

    $request = (new PublicSubmissionParser())->parse(submissionFormBody(['values[quantity]=.5', 'values[money]=10.00']), 'application/x-www-form-urlencoded');
    $values = (new CanonicalSubmittedValues())->validate($form, $request, ['quantity', 'money']);

    expect($values->quantity)->toBe(0.5);
    expect($values->money)->toBe('10.00');
});

it('returns a stable diagnostic without including the rejected value', function(): void {
    $form = submissionTestDefinition([['key' => 'email', 'type' => 'email']]);

    try {
        (new CanonicalSubmittedValues())->validate($form, parsedSubmissionValues((object) ['email' => 'private invalid email']), ['email']);

        test()->fail('Expected rejection.');
    } catch (ContractViolation $e) {
        expect($e->details())->toBe([
            'code' => 'FIELD_FORMAT_INVALID',
            'path' => '/values/email',
            'offset' => null
        ]);

        expect($e->getMessage())->not->toContain('private');
        expect($e->getPrevious())->toBeNull();
    }
});

it('rejects array-shaped hidden input rather than treating it as field authority', function(): void {
    $form = submissionTestDefinition([['key' => 'source', 'type' => 'hidden', 'default' => 'trusted']]);

    expect(fn() => (new CanonicalSubmittedValues())->validate($form, parsedSubmissionValues((object) ['source' => ['forged']]), []))->toThrow(ContractViolation::class, 'FIELD_TYPE_INVALID');
});

it('uses the canonical character limit for translated choice values', function(): void {
    $option = str_repeat('é', 255);
    $form = submissionTestDefinition([[
        'key' => 'choice',
        'type' => 'checkbox',
        'options' => [[
            'value' => $option,
            'label' => ['en_US' => 'Choice']
        ]]
    ]]);

    $result = (new CanonicalSubmittedValues())->validate($form, parsedSubmissionValues((object) ['choice' => [$option]]), ['choice']);

    expect($result->choice)->toBe([$option]);
});