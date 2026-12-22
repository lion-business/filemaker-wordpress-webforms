<?php
declare(strict_types=1);

use FileMakerForms\Contracts\CanonicalStructureValidator;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\SubmissionContextToken;
use FileMakerForms\Submission\SubmissionOutcome;
use FileMakerForms\Submission\SubmissionReceiptToken;

it('creates only contract-valid normalized outcomes', function(string $evidence, string $state, string $confirmation): void {
    $outcome = SubmissionOutcome::fromEvidence($evidence);
    $document = $outcome->contract('eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee');

    (new CanonicalStructureValidator())->validate(json_encode($document, JSON_THROW_ON_ERROR), 'result');

    expect($document->status)->toBe($state);
    expect($document->confirmation)->toBe($confirmation);
})->with([
    ['local_storage', 'accepted', 'local_storage'],
    ['remote_write', 'accepted', 'remote_write'],
    ['business_acceptance', 'accepted', 'business_acceptance'],
    ['business_rejection', 'rejected', 'business_rejection'],
    ['not_delivered', 'error', 'none'],
    ['unconfirmed', 'unknown', 'none']
]);

it('rejects arbitrary remote messages as outcome evidence', function(): void {
    expect(fn() => SubmissionOutcome::fromEvidence('success password=private'))->toThrow(InvalidArgumentException::class);
});

it('authenticates receipt lookup identity through the last valid second', function(): void {
    $tokens = new SubmissionReceiptToken(str_repeat('k', 32));
    $token = $tokens->issue(1, 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', str_repeat('s', 64), 1000);

    expect($tokens->verify($token, 1, str_repeat('s', 64), 1899))->toBe('eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee');
    expect($token)->not->toContain('private@example.com', str_repeat('s', 64));
});

it('rejects expired future wrong-site wrong-visitor and modified receipts', function(string $change): void {
    $tokens = new SubmissionReceiptToken(str_repeat('k', 32));
    $scope = str_repeat('s', 64);
    $token = $tokens->issue(1, 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', $scope, 1000);
    $bad = match ($change) {
        'signature' => substr($token, 0, -64).str_repeat('0', 64),
        'purpose' => 'r1'.substr($token, 2),
        'newline' => $token."\n",
        default => $token
    };

    expect(fn() => $tokens->verify($bad, $change === 'site' ? 2 : 1, $change === 'visitor' ? str_repeat('t', 64) : $scope, match ($change) {
        'expiry' => 1900,
        'future' => 999,
        default => 1001
    }))->toThrow(ContractViolation::class, 'SUBMISSION_RECEIPT_INVALID');
})->with(['expiry', 'future', 'site', 'visitor', 'signature', 'purpose', 'newline']);

it('rejects render tokens as result receipts and receipts after secret rotation', function(): void {
    $scope = str_repeat('s', 64);
    $tokens = new SubmissionReceiptToken(str_repeat('k', 32));
    $render = (new SubmissionContextToken(str_repeat('k', 32)))->issue(contextTestPlacement(), $scope, 1000);

    expect(fn() => $tokens->verify($render, 1, $scope, 1001))->toThrow(ContractViolation::class, 'SUBMISSION_RECEIPT_INVALID');

    $receipt = $tokens->issue(1, 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', $scope, 1000);

    expect(fn() => (new SubmissionReceiptToken(str_repeat('z', 32)))->verify($receipt, 1, $scope, 1001))->toThrow(ContractViolation::class, 'SUBMISSION_RECEIPT_INVALID');
});