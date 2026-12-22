<?php

declare(strict_types=1);

use FileMakerForms\Forms\Validators\SubmissionFieldMultiplicityValidator;

it('accepts one scalar value per field', function (): void {
    $validator = new SubmissionFieldMultiplicityValidator();
    $validator->assertValid('399=one%40example.com&401=Oui', makeMultiplicityTestForm(), ['399', '401']);
    
    expect(true)->toBeTrue();
});

it('rejects a duplicated scalar input', function (): void {
    $validator = new SubmissionFieldMultiplicityValidator();
    
    expect(fn () => $validator->assertValid('399=one%40example.com&399=two%40example.com', makeMultiplicityTestForm(), ['399']))
    ->toThrow(RuntimeException::class, 'Duplicate submitted form field.');
});

it('rejects a duplicated radio field', function (): void {
    $validator = new SubmissionFieldMultiplicityValidator();
    
    expect(fn () => $validator->assertValid('401=Oui&401=Non', makeMultiplicityTestForm(), ['401']))
    ->toThrow(RuntimeException::class, 'Duplicate submitted form field.');
});

it('allows multiple checkbox values', function (): void {
    $validator = new SubmissionFieldMultiplicityValidator();
    $validator->assertValid('500%5B%5D=A&500%5B%5D=B', makeMultiplicityTestForm(), ['500']);
    
    expect(true)->toBeTrue();
});

it('ignores hidden field multiplicity', function (): void {
    $validator = new SubmissionFieldMultiplicityValidator();
    $validator->assertValid('600=attacker&600=attacker2', makeMultiplicityTestForm(), ['600']);
    
    expect(true)->toBeTrue();
});

it('ignores duplicate fields that are not part of the signed field list', function (): void {
    $validator = new SubmissionFieldMultiplicityValidator();
    $validator->assertValid('999=a&999=b&399=one%40example.com', makeMultiplicityTestForm(), ['399']);
    
    expect(true)->toBeTrue();
});