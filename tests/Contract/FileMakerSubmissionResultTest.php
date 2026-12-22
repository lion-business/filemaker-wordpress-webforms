<?php

declare(strict_types=1);

use FileMakerForms\Forms\FileMakerRejectedException;
use FileMakerForms\Forms\FileMakerSubmissionResult;

it('accepts a successful FileMaker result', function (): void {
    $validator = new FileMakerSubmissionResult();
    $validator->assertAccepted([
        'response' => [
            'scriptResult' => '{"success":true,"code":"OK"}'
        ]
    ]);
    
    expect(true)->toBeTrue();
});

it('converts a FileMaker business rejection into a rejection exception', function (): void {
    $validator = new FileMakerSubmissionResult();
    
    try {
        $validator->assertAccepted([
            'response' => [
                'scriptResult' => '{"success":false,"code":"TEST_REJECTED","message":"Test rejected"}'
            ]
        ]);
        
        it()->fail('Expected FileMakerRejectedException was not thrown.');

    } catch (FileMakerRejectedException $e) {
        expect($e->fileMakerCode())->toBe('TEST_REJECTED')->and($e->getMessage())->toBe('Test rejected');
    }
});

it('treats a missing script result as a technical error', function (): void {
    $validator = new FileMakerSubmissionResult();
    
    expect(fn () => $validator->assertAccepted(['response' => []]))
    ->toThrow(RuntimeException::class, 'The FileMaker validation script returned no result.');
});

it('treats invalid json as a technical error', function (): void {
    $validator = new FileMakerSubmissionResult();
    
    expect(fn () => $validator->assertAccepted([
        'response' => [
            'scriptResult' => 'this is not json'
        ]
    ]))->toThrow(RuntimeException::class, 'The FileMaker validation script returned invalid JSON.');
});

it('requires success to be a boolean', function (): void {
    $validator = new FileMakerSubmissionResult();
    
    expect(fn () => $validator->assertAccepted([
        'response' => [
            'scriptResult' => '{"success":"false"}'
        ]
    ]))->toThrow(RuntimeException::class, 'The FileMaker validation script returned an invalid result.');
});

it('rejects a result with no success property', function (): void {
    $validator = new FileMakerSubmissionResult();
    
    expect(fn () => $validator->assertAccepted([
        'response' => [
            'scriptResult' => '{"code":"OK"}'
        ]
    ]))->toThrow(RuntimeException::class, 'The FileMaker validation script returned an invalid result.');
});

it('uses safe defaults when rejection metadata is missing', function (): void {
    $validator = new FileMakerSubmissionResult();
    
    try {
        $validator->assertAccepted([
            'response' => [
                'scriptResult' => '{"success":false}'
            ]
        ]);
        
        it()->fail('Expected FileMakerRejectedException was not thrown.');
    } catch (FileMakerRejectedException $e) {
        expect($e->fileMakerCode())->toBe('REJECTED')->and($e->getMessage())->toBe('FileMaker rejected the submission.');
    }
});