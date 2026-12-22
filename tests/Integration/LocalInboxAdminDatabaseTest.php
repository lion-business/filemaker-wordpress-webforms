<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Submission\LocalInboxBootstrap;
use FileMakerForms\Submission\LocalInboxReader;
use FileMakerForms\Submission\LocalInboxSchema;
use FileMakerForms\Submission\LocalInboxStore;
use FileMakerForms\Submission\SubmissionTables;

beforeEach(function(): void {
    $this->tables = new SubmissionTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();

    LocalInboxBootstrap::install($this->db, $this->tables);

    $this->store = new LocalInboxStore($this->db, $this->tables);
    $this->reader = new LocalInboxReader($this->db, $this->tables);
});

afterEach(function(): void {
    if (isset($this->tables, $this->db) && str_starts_with($this->tables->prefix, 'fmwt_')) {
        $table = LocalInboxSchema::table($this->tables);

        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
    }
});

it('paginates deterministically without overlapping equal-time entries', function(): void {
    for ($number = 1; $number <= 26; $number++) {
        $this->store->save(inboxAdminEntry($number));
    }

    $first = $this->reader->listing(1, 1, 'stored', '', '', '', 1794902400);
    $second = $this->reader->listing(1, 2, 'stored', '', '', '', 1794902400);

    expect($first['items'])->toHaveCount(25);
    expect($first['more'])->toBeTrue();

    expect($second['items'])->toHaveCount(1);
    expect($second['more'])->toBeFalse();

    expect(array_intersect(array_column($first['items'], 'request_id'), array_column($second['items'], 'request_id')))->toBe([]);
    expect($first['items'][0]['request_id'])->toBe(inboxAdminEntry(26)->requestId);
});

it('filters by saved form and inclusive UTC dates', function(): void {
    $first = inboxAdminEntry(1);

    $this->store->save($first);
    $this->store->save(inboxAdminEntry(2, ['now' => 1794988800]));

    $form = editorRestRecord(2, state: 'active');
    $other = inboxAdminEntry(3, [
        'form' => $form,
        'context' => contextTestPlacement($form),
        'envelope' => inboxTestEnvelope([
            'request_id' => 'e0000000-0000-4000-8000-000000000003',
            'form' => (object) ['id' => $form->id, 'key' => $form->key, 'revision' => $form->revision]
        ])
    ]);

    $this->store->save($other);

    $items = $this->reader->listing(1, 1, 'stored', editorProjectionRecord()->id, '2026-11-17', '2026-11-17', 1794988800)['items'];

    expect(array_column($items, 'request_id'))->toBe([$first->requestId]);
});

it('excludes expired entries and different sites', function(): void {
    $entry = inboxAdminEntry();

    $this->store->save($entry);

    expect($this->reader->detail(2, $entry->requestId, $entry->receivedAt))->toBeNull();
    expect($this->reader->listing(2, 1, 'stored', '', '', '', $entry->receivedAt)['items'])->toBe([]);
    expect($this->reader->detail(1, $entry->requestId, $entry->expiresAt))->toBeNull();
    expect($this->reader->listing(1, 1, 'stored', '', '', '', $entry->expiresAt)['items'])->toBe([]);
});

it('reads historical labels and exposes no erased answers', function(): void {
    $definition = sourceImportDefinition(name: 'Original name');
    $form = editorProjectionRecord($definition, state: 'active');
    $entry = inboxAdminEntry(1, ['form' => $form, 'context' => contextTestPlacement($form)]);

    $this->store->save($entry);

    $form->definitionJson = '{}';
    $detail = $this->reader->detail(1, $entry->requestId, $entry->receivedAt);

    expect($detail['summary']['name'])->toBe('Original name');
    expect($detail['answers'][0]['value'])->toBe('private@example.com');

    $this->reader->erase(1, $entry->requestId, $entry->receivedAt + 1);
    
    $detail = $this->reader->detail(1, $entry->requestId, $entry->receivedAt + 1);

    expect($detail['answers'])->toBe([]);
    expect($detail['summary']['name'])->toBe('');
    expect($this->reader->listing(1, 1, 'stored', '', '', '', $entry->receivedAt + 1)['items'])->toBe([]);
    expect($this->reader->listing(1, 1, 'erased', '', '', '', $entry->receivedAt + 1)['items'])->toHaveCount(1);

    LocalInboxBootstrap::install($this->db, $this->tables);

    expect($this->reader->detail(1, $entry->requestId, $entry->receivedAt + 1)['answers'])->toBe([]);
});

it('rejects invalid filters dates statuses and identities', function(): void {
    foreach ([[1, 0, 'stored', '', '', ''], [1, 1, 'other', '', '', ''], [1, 1, 'stored', 'forged', '', ''], [1, 1, 'stored', '', '2026-02-30', ''], [1, 1, 'stored', '', '2026-11-18', '2026-11-17']] as $arguments) {
        expect(fn() => $this->reader->listing(...[...$arguments, 1794902400]))->toThrow(InvalidArgumentException::class);
    }
});