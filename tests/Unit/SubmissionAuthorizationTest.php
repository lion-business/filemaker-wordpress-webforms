<?php
declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\ParsedSubmission;
use FileMakerForms\Submission\SubmissionAuthorization;
use FileMakerForms\Submission\SubmissionContextToken;

it('authorizes current active placements with page access and the scoped nonce', function(): void {
    $tokens = new SubmissionContextToken(str_repeat('k', 32));
    $form = contextTestForm();
    $context = contextTestPlacement($form);
    $scope = str_repeat('s', 32);
    $request = contextTestRequest($tokens, $context, $scope, 1000);
    $events = [];

    (new SubmissionAuthorization($tokens))->authorize('POST', $request, $form, $context, $scope, 1001, function(int $page) use(&$events): bool {
        $events[] = ['page', $page];
        return true;
    }, function(string $nonce, string $action) use(&$events): bool {
        $events[] = ['nonce', $nonce, $action];
        return true;
    });

    expect($events)->toBe([['page', 42], ['nonce', 'nonce-token', $tokens->nonceAction($context, $scope)]]);
});

it('rejects non-POST requests before calling access or nonce checks', function(): void {
    $tokens = new SubmissionContextToken(str_repeat('k', 32));
    $context = contextTestPlacement();
    $scope = str_repeat('s', 32);
    $request = contextTestRequest($tokens, $context, $scope, 1000);
    $events = [];

    $pageCheck = function(int $page) use(&$events): bool {
        $events[] = 'page';
        return true;
    };

    $nonceCheck = function(string $nonce, string $action) use(&$events): bool {
        $events[] = 'nonce';
        return true;
    };

    expect(fn() => (new SubmissionAuthorization($tokens))->authorize('GET', $request, contextTestForm(), $context, $scope, 1001, $pageCheck, $nonceCheck))->toThrow(ContractViolation::class, 'SUBMISSION_METHOD_INVALID');
    expect($events)->toBe([]);
});

it('rejects unavailable or stale forms before access callbacks', function(array $changes): void {
    $tokens = new SubmissionContextToken(str_repeat('k', 32));
    $context = contextTestPlacement();
    $scope = str_repeat('s', 32);
    $request = contextTestRequest($tokens, $context, $scope, 1000);
    $form = contextTestForm($changes);
    $events = [];

    $pageCheck = function(int $page) use(&$events): bool {
        $events[] = 'page';
        return true;
    };

    $nonceCheck = function(string $nonce, string $action) use(&$events): bool {
        $events[] = 'nonce';
        return true;
    };

    expect(fn() => (new SubmissionAuthorization($tokens))->authorize('POST', $request, $form, $context, $scope, 1001, $pageCheck, $nonceCheck))->toThrow(ContractViolation::class, 'SUBMISSION_UNAVAILABLE');
    expect($events)->toBe([]);
})->with([
    [['state' => 'draft']],
    [['state' => 'disabled']],
    [['state' => 'draft', 'present' => false]],
    [['revision' => 2]],
    [['id' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd']],
    [['definitionJson' => '{"changed":true}']]
]);

it('rejects a forged context before page and nonce checks', function(): void {
    $tokens = new SubmissionContextToken(str_repeat('k', 32));
    $context = contextTestPlacement();
    $scope = str_repeat('s', 32);

    $request = new ParsedSubmission('json', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'forged', 'nonce-token', new stdClass());
    $events = [];

    $pageCheck = function(int $page) use(&$events): bool {
        $events[] = 'page';
        return true;
    };

    $nonceCheck = function(string $nonce, string $action) use(&$events): bool {
        $events[] = 'nonce';
        return true;
    };

    expect(fn() => (new SubmissionAuthorization($tokens))->authorize('POST', $request, contextTestForm(), $context, $scope, 1001, $pageCheck, $nonceCheck))->toThrow(ContractViolation::class, 'SUBMISSION_CONTEXT_INVALID');
    expect($events)->toBe([]);
});

it('denies a signed request when page access has been revoked', function(): void {
    $tokens = new SubmissionContextToken(str_repeat('k', 32));
    $context = contextTestPlacement();
    $scope = str_repeat('s', 32);
    $request = contextTestRequest($tokens, $context, $scope, 1000);
    $nonceCalls = 0;

    $nonceCheck = function(string $nonce, string $action) use(&$nonceCalls): bool {
        $nonceCalls++;
        return true;
    };

    expect(fn() => (new SubmissionAuthorization($tokens))->authorize('POST', $request, contextTestForm(), $context, $scope, 1001, fn(int $page): bool => false, $nonceCheck))->toThrow(ContractViolation::class, 'SUBMISSION_UNAVAILABLE');
    expect($nonceCalls)->toBe(0);
});

it('denies a signed accessible request when nonce verification fails', function(): void {
    $tokens = new SubmissionContextToken(str_repeat('k', 32));
    $context = contextTestPlacement();
    $scope = str_repeat('s', 32);
    $request = contextTestRequest($tokens, $context, $scope, 1000);

    expect(fn() => (new SubmissionAuthorization($tokens))->authorize('POST', $request, contextTestForm(), $context, $scope, 1001, fn(int $page): bool => true, fn(string $nonce, string $action): bool => false))
        ->toThrow(ContractViolation::class, 'SUBMISSION_NONCE_INVALID');
});