<?php

declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\DataApiFormTarget;

it('accepts a layout mapping and detects removed form fields', function(): void {
    $target = new DataApiFormTarget('11111111-1111-4111-8111-111111111111', 'Contact database', 'Web contact', 'layout', ['email' => 'Contact::Email']);

    $target->assertMatches(['email', 'message']);

    expect($target->mapping)->toBe(['email' => 'Contact::Email']);

    expect(fn() => $target->assertMatches(['message']))->toThrow(ContractViolation::class, 'TARGET_NEEDS_REMAPPING');
});

it('preserves the fixed parameter for layout and script', function(): void {
    $target = new DataApiFormTarget('11111111-1111-4111-8111-111111111111', 'Contact database', 'Web contact', 'layout_script', ['email' => 'Email'], 'Process contact', 'Website contact');

    expect($target->script)->toBe('Process contact');
    expect($target->scriptParameter)->toBe('Website contact');
});

it('rejects ambiguous or unsupported target settings', function(string $mode, array $mapping, string $script, string $parameter, string $reason): void {
    expect(fn() => new DataApiFormTarget('11111111-1111-4111-8111-111111111111', 'Contact database', 'Web contact', $mode, $mapping, $script, $parameter))->toThrow(ContractViolation::class, $reason);
})->with([
    'empty mapping' => ['layout', [], '', '', 'TARGET_MAPPING_REQUIRED'],
    'duplicate destination' => ['layout', ['email' => 'Email', 'other_email' => 'Email'], '', '', 'TARGET_MAPPING_DUPLICATE'],
    'script on layout target' => ['layout', ['email' => 'Email'], 'Process', '', 'TARGET_SCRIPT_UNEXPECTED'],
    'parameter on layout target' => ['layout', ['email' => 'Email'], '', 'Fixed text', 'TARGET_SCRIPT_UNEXPECTED'],
    'missing script' => ['layout_script', ['email' => 'Email'], '', '', 'TARGET_SCRIPT_REQUIRED'],
    'script only still gated' => ['script', ['email' => 'Email'], 'Process', '', 'TARGET_MODE_INVALID']
]);

it('rejects malformed connection and destination names', function(): void {
    expect(fn() => new DataApiFormTarget('not-a-uuid', 'Contact database', 'Web contact', 'layout', ['email' => 'Email']))->toThrow(ContractViolation::class, 'TARGET_CONNECTION_INVALID');
    expect(fn() => new DataApiFormTarget('11111111-1111-4111-8111-111111111111', 'Contact database', "Web\0contact", 'layout', ['email' => 'Email']))->toThrow(ContractViolation::class, 'TARGET_CONTEXT_INVALID');
});

it('accepts all submission fields as the script payload', function(): void {
    $target = new DataApiFormTarget('11111111-1111-4111-8111-111111111111', 'Contact database', 'Web contact', 'layout_script', ['email' => 'Email'], 'Process contact', '', 'all_fields');

    expect($target->scriptPayload)->toBe('all_fields');
    expect($target->scriptParameter)->toBe('');
});

it('defaults existing script configurations to manual text', function(): void {
    $target = new DataApiFormTarget('11111111-1111-4111-8111-111111111111', 'Contact database', 'Web contact', 'layout_script', ['email' => 'Email'], 'Process contact', 'Website contact');

    expect($target->scriptPayload)->toBe('manual');
    expect($target->scriptParameter)->toBe('Website contact');
});

it('rejects invalid script payload combinations', function(string $mode, string $payload, string $parameter, string $reason): void {
    expect(fn() => new DataApiFormTarget('11111111-1111-4111-8111-111111111111', 'Contact database', 'Web contact', $mode, ['email' => 'Email'], $mode === 'layout' ? '' : 'Process contact', $parameter,
        $payload))->toThrow(ContractViolation::class, $reason);
})->with([
    'unknown payload' => ['layout_script', 'unknown', '', 'TARGET_PAYLOAD_INVALID'],
    'manual text mixed with JSON' => ['layout_script', 'all_fields', 'Manual text', 'TARGET_PARAMETER_UNEXPECTED'],
    'JSON without a script' => ['layout', 'all_fields', '', 'TARGET_SCRIPT_UNEXPECTED']
]);