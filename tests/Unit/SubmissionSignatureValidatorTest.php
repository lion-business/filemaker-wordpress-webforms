<?php

declare(strict_types=1);

it('accepts a correctly signed field list', function (): void {
    $form = makeSignatureTestForm();
    $validator = signatureValidator();
    $json = '["398","399"]';
    $signature = $validator->signFields($form, $json);
    
    expect($validator->verifiedFieldKeys($form, $json, $signature))->toBe(['398', '399']);
});

it('rejects a modified field list', function (): void {
    $form = makeSignatureTestForm();
    $validator = signatureValidator();
    $signature = $validator->signFields($form, '["399"]');
    
    expect(fn () => $validator->verifiedFieldKeys($form, '["399","401"]', $signature))
    ->toThrow(RuntimeException::class, 'The submitted form structure was modified.');
});

it('rejects a malformed field signature', function (): void {
    expect(fn () => signatureValidator()->verifiedFieldKeys(makeSignatureTestForm(), '["399"]', 'not-a-signature'))
    ->toThrow(RuntimeException::class, 'Invalid form field signature.');
});

it('rejects an unknown field even with a valid signature', function (): void {
    $form = makeSignatureTestForm();
    $validator = signatureValidator();
    $json = '["999"]';
    $signature = $validator->signFields($form, $json);
    
    expect(fn () => $validator->verifiedFieldKeys($form, $json, $signature))
    ->toThrow(RuntimeException::class, 'Unknown FileMaker form field.');
});

it('removes duplicate signed field keys', function (): void {
    $form = makeSignatureTestForm();
    $validator = signatureValidator();
    $json = '["399","399","398"]';
    $signature = $validator->signFields($form, $json);
    
    expect($validator->verifiedFieldKeys($form, $json, $signature))->toBe(['399', '398']);
});

it('accepts a correctly signed form instance', function (): void {
    $form = makeSignatureTestForm();
    $validator = signatureValidator();
    $instance = 'abcdef1234567890abcdef12';
    $signature = $validator->signInstance($form, $instance);
    
    expect($validator->verifyInstance($form, $instance, $signature))->toBe($instance);
});

it('rejects a modified form instance', function (): void {
    $form = makeSignatureTestForm();
    $validator = signatureValidator();
    $signature = $validator->signInstance($form, 'abcdef1234567890abcdef12');
    
    expect(fn () => $validator->verifyInstance($form, '111111111111111111111111', $signature))
    ->toThrow(RuntimeException::class, 'The submitted form instance was modified.');
});


it('rejects a malformed form instance', function (): void {
    expect(fn () => signatureValidator()->verifyInstance(makeSignatureTestForm(), 'broken', str_repeat('a', 64)))
    ->toThrow(RuntimeException::class, 'Invalid form instance.');
});

it('accepts a correctly signed result target', function (): void {
    $form = makeSignatureTestForm();
    $validator = signatureValidator();
    $instance = 'abcdef1234567890abcdef12';
    $signature = $validator->signResultInstance($form, $instance);
    
    expect($validator->verifyResultInstance($form, $instance, $signature))->toBe($instance);
});

it('rejects a modified result target', function (): void {
    $form = makeSignatureTestForm();
    $validator = signatureValidator();
    $signature = $validator->signResultInstance($form, 'abcdef1234567890abcdef12');
    
    expect(fn () => $validator->verifyResultInstance($form, '111111111111111111111111', $signature))
    ->toThrow(RuntimeException::class, 'The result target was modified.');
});