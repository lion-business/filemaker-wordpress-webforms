<?php

declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\LocalInboxEligibility;
use FileMakerForms\Submission\LocalInboxPolicy;
use FileMakerForms\Submission\LocalSubmissionRoute;

it('requires valid trusted route metadata', function(): void {
    $id = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
    $policy = new LocalInboxPolicy(90);
    $route = new LocalSubmissionRoute(1, $id, 2, $policy);

    expect($route->destinationId)->toBe($id);
    expect($route->revision)->toBe(2);
    expect($route->policy)->toBe($policy);

    foreach ([[0, $id, 1], [1, 'forged', 1], [1, $id, 0]] as [$site, $destination, $revision]) {
        expect(fn() => new LocalSubmissionRoute($site, $destination, $revision, $policy))->toThrow(InvalidArgumentException::class);
    }
});

it('checks local eligibility before issuing submission credentials', function(): void {
    $eligibility = new LocalInboxEligibility();

    expect($eligibility->validate(editorProjectionRecord(state: 'active'))->key)->toBe('contact');
    expect(fn() => $eligibility->validate(editorProjectionRecord(state: 'draft')))->toThrow(ContractViolation::class, 'FORM_UNAVAILABLE');
    expect(fn() => $eligibility->validate(editorProjectionRecord(state: 'disabled')))->toThrow(ContractViolation::class, 'FORM_UNAVAILABLE');

    $definition = sourceImportDefinition();
    $definition->fields[] = (object) ['key' => 'password', 'type' => 'password', 'label' => (object) ['en_US' => 'Password']];

    expect(fn() => $eligibility->validate(editorProjectionRecord($definition, state: 'active')))->toThrow(ContractViolation::class, 'INBOX_PASSWORD_FIELD_UNSUPPORTED');
});