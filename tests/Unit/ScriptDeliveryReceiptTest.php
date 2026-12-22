<?php

declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\ScriptDeliveryReceipt;

it('requires request correlated acceptance and preserves partial write evidence', function(): void {
    $request = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';
    $parser = new ScriptDeliveryReceipt();

    expect($parser->parse(scriptDeliveryResultJson($request, 'accepted', '123'), $request))->toBe(['status' => 'delivered', 'code' => 'DELIVERY_CONFIRMED', 'record_id' => '123']);
    expect($parser->parse(scriptDeliveryResultJson($request, 'rejected'), $request)['status'])->toBe('rejected');
    expect($parser->parse(scriptDeliveryResultJson($request, 'rejected', '123'), $request)['status'])->toBe('script_issue');
    expect(fn() => $parser->parse(scriptDeliveryResultJson('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'), $request))->toThrow(ContractViolation::class, 'SCRIPT_RECEIPT_INVALID');
});

it('rejects duplicate receipt members', function(): void {
    expect(fn() => (new ScriptDeliveryReceipt())->parse('{"kind":"fm_forms.delivery_result","schema_version":1,"request_id":"x","status":"accepted","status":"rejected"}', 'x',))
        ->toThrow(ContractViolation::class, 'JSON_DUPLICATE_MEMBER');
});