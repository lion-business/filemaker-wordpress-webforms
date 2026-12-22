<?php

declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\LocalInboxPolicy;

it('requires an explicit supported retention choice', function(): void {
    expect(fn() => new LocalInboxPolicy(null))->toThrow(ContractViolation::class, 'INBOX_RETENTION_REQUIRED');
    expect(fn() => new LocalInboxPolicy(1))->toThrow(InvalidArgumentException::class);

    foreach ([0, 30, 90, 365] as $days) {
        expect((new LocalInboxPolicy($days))->expiresAt(1000))->toBe($days === 0 ? 0 : 1000 + $days * 86400);
    }

    expect(fn() => (new LocalInboxPolicy(365))->expiresAt(0))->toThrow(InvalidArgumentException::class);
    expect(fn() => (new LocalInboxPolicy(365))->expiresAt(LocalInboxPolicy::MAX_CLOCK + 1))->toThrow(InvalidArgumentException::class);
});

it('freezes historical context without visitor credentials', function(): void {
    $entry = inboxTestEntry();
    $payload = json_decode($entry->payloadJson, false, 64, JSON_THROW_ON_ERROR);

    expect($payload->definition->name->en_US)->toBe('Contact');
    expect($payload->submission->values->email)->toBe('private@example.com');
    expect($payload->context->page)->toBe(42);
    expect($payload->context->revision)->toBe(1);
    expect($payload->source_id)->toBe(editorProjectionRecord()->sourceId);
    expect($entry->expiresAt)->toBe($entry->receivedAt + 90 * 86400);
    expect(strlen($entry->bindingDigest))->toBe(64);
    expect($entry->payloadJson)->not->toContain('fm_context', '_wpnonce', 'visitorScope', 'directPeer');

    $form = editorProjectionRecord(state: 'active');
    $form->definitionJson = '{}';

    expect($payload->definition->name->en_US)->toBe('Contact');
});

it('keeps duplicate identity stable across prospective retention changes', function(): void {
    $first = inboxTestEntry();
    $later = inboxTestEntry(['now' => $first->receivedAt + 1, 'policy' => new LocalInboxPolicy(30)]);

    expect($later->bindingDigest)->toBe($first->bindingDigest);
    expect($later->expiresAt)->not->toBe($first->expiresAt);

    expect(inboxTestEntry(['secret' => str_repeat('x', 32)])->bindingDigest)->not->toBe($first->bindingDigest);
    expect(inboxTestEntry(['envelope' => inboxTestEnvelope(['values' => (object) ['email' => 'changed@example.com']])])->bindingDigest)->not->toBe($first->bindingDigest);
});

it('rejects optional unplaced password fields', function(): void {
    $definition = sourceImportDefinition();
    $definition->fields[] = (object) ['key' => 'password', 'type' => 'password', 'label' => (object) ['en_US' => 'Password']];
    $form = editorProjectionRecord($definition, state: 'active');

    expect(fn() => inboxTestEntry(['form' => $form, 'context' => contextTestPlacement($form)]))->toThrow(ContractViolation::class, 'INBOX_PASSWORD_FIELD_UNSUPPORTED');
});

it('rejects stale or unavailable forms', function(): void {
    expect(fn() => inboxTestEntry(['form' => editorProjectionRecord(state: 'disabled')]))->toThrow(ContractViolation::class, 'FORM_UNAVAILABLE');

    $definition = sourceImportDefinition(revision: 2);
    $form = editorProjectionRecord($definition, state: 'active');

    expect(fn() => inboxTestEntry(['form' => $form]))->toThrow(ContractViolation::class, 'PLACEMENT_INVALID');
    expect(fn() => inboxTestEntry(['deployedKeys' => []]))->toThrow(ContractViolation::class, 'PLACEMENT_INVALID');
});

it('rechecks envelope identity date and answer validation', function(): void {
    expect(fn() => inboxTestEntry([
        'envelope' => inboxTestEnvelope([
            'form' => (object) [
                'id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                'key' => 'contact',
                'revision' => 1
            ]
        ])
    ]))->toThrow(ContractViolation::class, 'INBOX_SUBMISSION_CONTEXT_INVALID');

    expect(fn() => inboxTestEntry(['envelope' => inboxTestEnvelope(['submitted_at' => '2026-11-18T08:00:00Z'])]))->toThrow(ContractViolation::class, 'INBOX_SUBMISSION_CONTEXT_INVALID');
    expect(fn() => inboxTestEntry(['envelope' => inboxTestEnvelope(['values' => (object) ['email' => 'invalid']])]))->toThrow(ContractViolation::class, 'FIELD_FORMAT_INVALID');
});

it('preserves exact typed values and hostile text as data', function(): void {
    $definition = sourceImportDefinition();
    $definition->fields[] = (object) ['key' => 'amount', 'type' => 'currency', 'label' => (object) ['en_US' => 'Amount']];
    $definition->fields[] = (object) ['key' => 'message', 'type' => 'textarea', 'label' => (object) ['en_US' => '<script>label</script>']];
    $definition->fields[] = (object) ['key' => 'choices', 'type' => 'checkbox', 'label' => (object) ['en_US' => 'Choices'], 'options' => [(object) ['value' => 'a', 'label' => (object) ['en_US' => 'A']]]];
    
    $form = editorProjectionRecord($definition, state: 'active');
    $keys = ['email', 'amount', 'message', 'choices'];
    $values = (object) ['email' => 'private@example.com', 'amount' => '123.4500', 'message' => '<script>alert(1)</script> &amp;', 'choices' => ['a']];
    $entry = inboxTestEntry([
        'form' => $form,
        'context' => contextTestPlacement($form, ['deployedKeys' => $keys]),
        'deployedKeys' => $keys,
        'envelope' => inboxTestEnvelope(['values' => $values])
    ]);

    $payload = json_decode($entry->payloadJson, false, 64, JSON_THROW_ON_ERROR);

    expect($payload->submission->values)->toEqual($values);
    expect($payload->definition->fields[2]->label->en_US)->toBe('<script>label</script>');
});

it('rejects forged server-owned hidden values', function(): void {
    $definition = sourceImportDefinition();
    $definition->fields[] = (object) ['key' => 'campaign', 'type' => 'hidden', 'label' => (object) ['en_US' => 'Campaign'], 'default' => 'trusted'];
    $form = editorProjectionRecord($definition, state: 'active');

    expect(fn() => inboxTestEntry([
        'form' => $form,
        'context' => contextTestPlacement($form),
        'envelope' => inboxTestEnvelope(['values' => (object) ['email' => 'private@example.com', 'campaign' => 'forged']])
    ]))->toThrow(ContractViolation::class, 'INBOX_SUBMISSION_VALUES_INVALID');
});

it('rejects duplicate members in the saved definition', function(): void {
    $form = editorProjectionRecord(state: 'active');
    $form->definitionJson = str_replace('"revision":1', '"revision":1,"revision":1', $form->definitionJson);

    expect(fn() => inboxTestEntry(['form' => $form, 'context' => contextTestPlacement($form)]))->toThrow(ContractViolation::class, 'JSON_DUPLICATE_MEMBER');
});