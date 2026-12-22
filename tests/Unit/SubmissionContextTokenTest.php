<?php
declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\SubmissionContextToken;

it('accepts its issued context until the exact expiry boundary', function(): void {
    $tokens = new SubmissionContextToken(str_repeat('k', 32));
    $context = contextTestPlacement();
    $scope = str_repeat('s', 32);
    $token = $tokens->issue($context, $scope, 1000);

    $tokens->verify($token, $context, $scope, 1000);
    $tokens->verify($token, $context, $scope, 1899);

    expect(strlen($token))->toBeLessThan(4096);
    expect($token)->not->toContain($scope);
});

it('rejects expired or future contexts', function(int $now): void {
    $tokens = new SubmissionContextToken(str_repeat('k', 32));
    $context = contextTestPlacement();
    $scope = str_repeat('s', 32);
    $token = $tokens->issue($context, $scope, 1000);

    expect(fn() => $tokens->verify($token, $context, $scope, $now))->toThrow(ContractViolation::class, 'SUBMISSION_CONTEXT_INVALID');
})->with([999, 1900, 1901]);

it('rejects changes to any server-owned placement binding', function(array $changes): void {
    $tokens = new SubmissionContextToken(str_repeat('k', 32));
    $scope = str_repeat('s', 32);
    $token = $tokens->issue(contextTestPlacement(), $scope, 1000);
    $changed = contextTestPlacement(null, $changes);

    expect(fn() => $tokens->verify($token, $changed, $scope, 1001))->toThrow(ContractViolation::class, 'SUBMISSION_CONTEXT_INVALID');
})->with([
    [['siteId' => 2]],
    [['placementId' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd']],
    [['pageId' => 43]],
    [['placementRevision' => 2]],
    [['deployedKeys' => []]],
    [['deployedKeys' => ['email', 'name']]]
]);

it('rejects changed form identity revision or definition', function(array $changes): void {
    $tokens = new SubmissionContextToken(str_repeat('k', 32));
    $scope = str_repeat('s', 32);
    $token = $tokens->issue(contextTestPlacement(), $scope, 1000);
    $changed = contextTestPlacement(contextTestForm($changes));

    expect(fn() => $tokens->verify($token, $changed, $scope, 1001))->toThrow(ContractViolation::class, 'SUBMISSION_CONTEXT_INVALID');
})->with([
    [['id' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd']],
    [['revision' => 2]],
    [['definitionJson' => '{"changed":true}']]
]);

it('rejects another visitor scope or signing secret', function(): void {
    $tokens = new SubmissionContextToken(str_repeat('k', 32));
    $context = contextTestPlacement();
    $scope = str_repeat('s', 32);
    $token = $tokens->issue($context, $scope, 1000);

    expect(fn() => $tokens->verify($token, $context, str_repeat('t', 32), 1001))->toThrow(ContractViolation::class, 'SUBMISSION_CONTEXT_INVALID');
    expect(fn() => (new SubmissionContextToken(str_repeat('z', 32)))->verify($token, $context, $scope, 1001))->toThrow(ContractViolation::class, 'SUBMISSION_CONTEXT_INVALID');
});

it('rejects tampered truncated padded or wrong-purpose tokens', function(string $change): void {
    $tokens = new SubmissionContextToken(str_repeat('k', 32));
    $context = contextTestPlacement();
    $scope = str_repeat('s', 32);
    $token = $tokens->issue($context, $scope, 1000);
    $parts = explode('.', $token);

    $bad = match ($change) {
        'signature' => $parts[0].'.'.$parts[1].'.'.str_repeat('0', 64),
        'payload' => $parts[0].'.A'.substr($parts[1], 1).'.'.$parts[2],
        'truncated' => substr($token, 0, -1),
        'padded' => $parts[0].'.'.$parts[1].'=.'.$parts[2],
        'purpose' => 'receipt.'.substr($token, 3),
        'oversize' => str_repeat('x', 4097),
        'newline' => $token."\n"
    };

    expect(fn() => $tokens->verify($bad, $context, $scope, 1001))->toThrow(ContractViolation::class, 'SUBMISSION_CONTEXT_INVALID');
})->with(['signature', 'payload', 'truncated', 'padded', 'purpose', 'oversize', 'newline']);

it('rejects authenticated malformed claim types and lifetime extensions', function(array $changes): void {
    $tokens = new SubmissionContextToken(str_repeat('k', 32));
    $context = contextTestPlacement();
    $scope = str_repeat('s', 32);
    $valid = $tokens->issue($context, $scope, 1000);
    $encoded = explode('.', $valid)[1];
    $payload = json_decode(base64_decode(strtr($encoded, '-_', '+/'), true), true, 32, JSON_THROW_ON_ERROR);

    $payload = array_replace($payload, $changes);
    $token = contextTestSignedPayload($payload);

    expect(fn() => $tokens->verify($token, $context, $scope, 1001))->toThrow(ContractViolation::class, 'SUBMISSION_CONTEXT_INVALID');
})->with([
    [['issued' => '1000']],
    [['expires' => '1900']],
    [['issued' => 0]],
    [['expires' => 1901]],
    [['context' => []]],
    [['audience' => []]],
    [['extra' => true]]
]);

it('binds nonce actions to context and visitor scope', function(): void {
    $tokens = new SubmissionContextToken(str_repeat('k', 32));
    $scope = str_repeat('s', 32);
    $action = $tokens->nonceAction(contextTestPlacement(), $scope);

    expect($action)->toStartWith('filemaker_forms_submit_v2:');
    expect($action)->not->toContain($scope);
    expect($action)->not->toBe($tokens->nonceAction(contextTestPlacement(null, ['placementRevision' => 2]), $scope));
    expect($action)->not->toBe($tokens->nonceAction(contextTestPlacement(), str_repeat('t', 32)));
});

it('rejects unsafe trusted configuration', function(): void {
    expect(fn() => new SubmissionContextToken('short'))->toThrow(InvalidArgumentException::class);

    $tokens = new SubmissionContextToken(str_repeat('k', 32));

    expect(fn() => $tokens->issue(contextTestPlacement(), '', 1000))->toThrow(InvalidArgumentException::class);
    expect(fn() => $tokens->issue(contextTestPlacement(), str_repeat('s', 513), 1000))->toThrow(InvalidArgumentException::class);
    expect(fn() => $tokens->issue(contextTestPlacement(), str_repeat('s', 32), 0))->toThrow(InvalidArgumentException::class);
});

it('rejects malformed trusted placements', function(array $changes): void {
    expect(fn() => contextTestPlacement(null, $changes))->toThrow(InvalidArgumentException::class);
})->with([
    [['siteId' => 0]],
    [['pageId' => 0]],
    [['placementRevision' => 0]],
    [['placementId' => 'not-a-uuid']],
    [['deployedKeys' => ['x' => 'email']]],
    [['deployedKeys' => [1]]],
    [['deployedKeys' => ['email', 'email']]],
    [['deployedKeys' => ['fm_target']]]
]);