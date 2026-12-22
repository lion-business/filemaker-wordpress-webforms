<?php

declare(strict_types=1);

use FileMakerForms\Forms\SubmissionHiddenValueResolver;

it('uses the synchronized default value', function (): void {
    expect((new SubmissionHiddenValueResolver())->resolve(['type' => 'hidden', 'default' => 'campaign-a']))->toBe('campaign-a');
});

it('supports numeric synchronized defaults', function (): void {
    expect((new SubmissionHiddenValueResolver())->resolve(['type' => 'hidden', 'default' => 123]))->toBe('123');
});

it('returns an empty value when no default exists', function (): void {
    expect((new SubmissionHiddenValueResolver())->resolve(['type' => 'hidden']))->toBe('');
});

it('rejects non scalar defaults by returning an empty trusted value', function (): void {
    expect((new SubmissionHiddenValueResolver())->resolve(['type' => 'hidden', 'default' => ['hacked']]))->toBe('');
});