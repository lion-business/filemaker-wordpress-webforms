<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\WordPressCatalogueStore;
use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Connections\ConnectionSecretCipher;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Editor\WordPressEditorCatalogue;
use FileMakerForms\Submission\DataApiFormTarget;
use FileMakerForms\Submission\DataApiFormTargetStore;
use FileMakerForms\Submission\FileMakerDeliveryService;
use FileMakerForms\Submission\FileMakerJournal;
use FileMakerForms\Submission\LocalFormsWorkflow;
use FileMakerForms\Submission\LocalRoutingStore;
use FileMakerForms\Submission\SubmissionTables;

beforeEach(function(): void {
    $this->db = new CatalogueConnection();
    $this->tables = new CatalogueTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->site = get_current_blog_id();
    $this->now = time();
    $this->secret = str_repeat('k', 32);

    CatalogueSchema::install($this->db, $this->tables);
    ConnectionSchema::install($this->db, $this->tables->prefix);

    $connections = new ConnectionStore($this->db, $this->tables->prefix, static fn(): ConnectionSecretCipher => new ConnectionSecretCipher(str_repeat('k', 32)));

    $this->connection = $connections->save($this->site, null, 0, 'Delivery test', 'https://fm.example.test', true, 'replace', 'api', 'test-password');

    $this->form = contextTestForm();
    $catalogue = new WordPressCatalogueStore($this->db, $this->tables);
    $catalogue->createSource($this->form->sourceId, 'Delivery test');
    editorRestSave($catalogue, $this->form);

    $this->targets = new DataApiFormTargetStore($this->db, $this->tables);
    $this->targets->install();

    $this->target = new DataApiFormTarget($this->connection['id'], 'Destination file', 'Incoming', 'layout', ['email' => 'Email']);
    $this->targets->save($this->site, $this->form->id, $this->form->revision, 0, $this->connection['revision'], $this->target);

    $this->journal = new FileMakerJournal($this->db, $this->tables, $this->secret);
    $this->journal->install();
    $this->requestId = wp_generate_uuid4();
    $this->envelope = inboxTestEnvelope([
        'request_id' => $this->requestId,
        'form' => (object) ['id' => $this->form->id, 'key' => $this->form->key, 'revision' => $this->form->revision],
        'submitted_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now)
    ]);
});

afterEach(function(): void {
    try {
        foreach ([$this->journal->table(), $this->targets->table(), $this->tables->legacyMap, $this->tables->forms, $this->tables->sources, ConnectionSchema::table($this->tables->prefix)] as $table) {
            $this->db->run("DROP TABLE IF EXISTS `{$table}`");
        }
    } finally {
        $this->db->close();
    }
});

it('keeps visitor success separate from delivery and resends the original envelope', function(): void {
    $sent = [];

    $service = new FileMakerDeliveryService($this->db, $this->tables, $this->secret, function(int $site, DataApiFormTarget $target, int $revision, string $envelope) use(&$sent): array {
        $sent[] = $envelope;

        return ['status' => count($sent) === 1 ? 'not_sent' : 'delivered', 'code' => count($sent) === 1 ? 'DELIVERY_NOT_STARTED' : 'DELIVERY_CONFIRMED', 'record_id' => count($sent) === 1 ? '' : '123'];
    });

    $outcome = $service->accept($this->site, $this->form, $this->envelope, 1, $this->now);

    expect($outcome->state)->toBe('accepted');
    expect($this->journal->find($this->site, $this->requestId)['state'])->toBe('not_sent');

    $service->resend($this->site, $this->requestId, $this->now + 1);
    $row = $this->journal->find($this->site, $this->requestId);

    expect($sent)->toBe([$this->envelope, $this->envelope]);
    expect($row['state'])->toBe('delivered');
    expect($row['payload_json'])->toBe('');
    expect($row['record_id'])->toBe('123');
    expect((int) $row['attempts'])->toBe(2);
    expect(json_decode($row['attempt_history'], true, 64, JSON_THROW_ON_ERROR))->toHaveCount(2);

    expect(fn() => $service->resend($this->site, $this->requestId, $this->now + 2))->toThrow(ContractViolation::class, 'JOURNAL_RESEND_UNAVAILABLE');
});

it('blocks concurrent claims and keeps unknown outcomes ineligible for resend', function(): void {
    $service = new FileMakerDeliveryService($this->db, $this->tables, $this->secret, function(): array {
        expect(fn() => $this->journal->claim($this->site, $this->requestId, $this->now))->toThrow(ContractViolation::class, 'JOURNAL_RESEND_UNAVAILABLE');

        return ['status' => 'outcome_unknown', 'code' => 'REMOTE_OUTCOME_UNKNOWN', 'record_id' => ''];
    });

    $service->accept($this->site, $this->form, $this->envelope, 1, $this->now);

    expect(fn() => $service->resend($this->site, $this->requestId, $this->now + 1))->toThrow(ContractViolation::class, 'JOURNAL_RESEND_UNAVAILABLE');
    expect($this->journal->find($this->site, $this->requestId)['payload_json'])->not->toBe('');
});

it('expires answers after seven days and metadata after ninety days', function(): void {
    $service = new FileMakerDeliveryService($this->db, $this->tables, $this->secret, static fn(): array => ['status' => 'not_sent', 'code' => 'DELIVERY_NOT_STARTED', 'record_id' => '']);
    $service->accept($this->site, $this->form, $this->envelope, 1, $this->now);
    $this->journal->cleanup($this->now + FileMakerJournal::ANSWER_SECONDS);

    expect($this->journal->find($this->site, $this->requestId)['payload_json'])->toBe('');
    expect(fn() => $service->resend($this->site, $this->requestId, $this->now + FileMakerJournal::ANSWER_SECONDS))->toThrow(ContractViolation::class, 'JOURNAL_RESEND_UNAVAILABLE');

    $this->journal->cleanup($this->now + FileMakerJournal::METADATA_SECONDS);

    expect($this->journal->find($this->site, $this->requestId))->toBeNull();
});

it('does not resend after the target changes', function(): void {
    $calls = 0;

    $service = new FileMakerDeliveryService($this->db, $this->tables, $this->secret, static function() use(&$calls): array {
        $calls++;

        return ['status' => 'not_sent', 'code' => 'DELIVERY_NOT_STARTED', 'record_id' => ''];
    });
    $service->accept($this->site, $this->form, $this->envelope, 1, $this->now);

    $this->targets->save($this->site, $this->form->id, $this->form->revision, 1, $this->connection['revision'], $this->target);

    expect(fn() => $service->resend($this->site, $this->requestId, $this->now + 1))->toThrow(ContractViolation::class, 'TARGET_CHANGED');
    expect($calls)->toBe(1);
});

it('makes no remote call when the journal save fails', function(): void {
    $calls = 0;

    $service = new FileMakerDeliveryService($this->db, $this->tables, $this->secret, static function() use(&$calls): array {
        $calls++;

        return ['status' => 'delivered', 'code' => 'DELIVERY_CONFIRMED', 'record_id' => '123'];
    });

    $table = $this->journal->table();
    $this->db->run("DROP TABLE `{$table}`");

    expect(fn() => $service->accept($this->site, $this->form, $this->envelope, 1, $this->now))->toThrow(RuntimeException::class);
    expect($calls)->toBe(0);
});

it('describes the saved destination in the forms list without contacting FileMaker', function(): void {
    $http = 0;
    $spy = static function($pre) use(&$http) {
        $http++;
        return new WP_Error('unexpected_http');
    };

    add_filter('pre_http_request', $spy);

    try {
        $workflow = new LocalFormsWorkflow(new WordPressCatalogueStore($this->db, $this->tables), new WordPressEditorCatalogue($this->db, $this->tables),
            new LocalRoutingStore($this->db, new SubmissionTables($this->tables->prefix)), $this->site, new FileMakerDeliveryService($this->db, $this->tables, $this->secret));

        expect($workflow->page()['rows'][0]['destination_status'])->toBe('Destination file / Incoming');
        expect($http)->toBe(0);
        
    } finally {
        remove_filter('pre_http_request', $spy);
    }
});

it('filters journal rows before pagination and scopes form choices to retained site history', function(): void {
    $other = clone $this->form;
    $other->id = wp_generate_uuid4();

    $firstId = wp_generate_uuid4();
    $secondId = wp_generate_uuid4();
    $oldId = wp_generate_uuid4();

    $receive = function(int $site, string $id, CanonicalFormRecord $form, string $name, int $at): void {
        $envelope = inboxTestEnvelope([
            'request_id' => $id,
            'form' => (object) ['id' => $form->id, 'key' => $form->key, 'revision' => $form->revision],
            'submitted_at' => gmdate('Y-m-d\TH:i:s\Z', $at)
        ]);

        $this->journal->receive($site, $id, $form, $name, $envelope, ['email' => 'Email'], 1, 1, $at);
    };

    $receive($this->site, $firstId, $this->form, 'Contact', $this->now);
    $claimed = $this->journal->claim($this->site, $firstId, $this->now);
    $this->journal->finish($this->site, $firstId, (int) $claimed['attempts'], ['status' => 'not_sent', 'code' => 'CONNECTION_FAILED', 'record_id' => ''], $this->now);

    $receive($this->site, $secondId, $other, 'Other form', $this->now - 3600);
    $receive($this->site, $oldId, $this->form, 'Contact', $this->now - 10 * DAY_IN_SECONDS);
    $receive($this->site + 1, wp_generate_uuid4(), $other, 'Other site', $this->now);

    $expired = clone $this->form;
    $expired->id = wp_generate_uuid4();

    $receive($this->site, wp_generate_uuid4(), $expired, 'Expired', $this->now - FileMakerJournal::METADATA_SECONDS - 1);
    $rows = $this->journal->listing($this->site, 1, $this->now, $this->form->id, 'not_sent', $this->now - 7 * DAY_IN_SECONDS);

    expect(array_column($rows, 'request_id'))->toBe([$firstId]);
    expect(array_column($this->journal->listing($this->site, 1, $this->now, '', 'pending', $this->now - 7 * DAY_IN_SECONDS), 'request_id'))->toBe([$secondId]);
    expect(array_column($this->journal->listing($this->site, 1, $this->now), 'request_id'))->toBe([$firstId, $secondId, $oldId]);
    expect(array_column($this->journal->forms($this->site, $this->now), 'form_name'))->toBe(['Contact', 'Other form']);

    for ($i = 1; $i <= 26; $i++) {
        $receive($this->site, wp_generate_uuid4(), $other, 'Other form', $this->now - 3600 - $i);
    }

    expect($this->journal->listing($this->site, 2, $this->now, $this->form->id, 'not_sent'))->toBe([]);
    expect(count($this->journal->listing($this->site, 2, $this->now, $other->id, 'pending')))->toBe(2);
    expect(fn() => $this->journal->listing($this->site, 1, $this->now, '', 'invalid'))->toThrow(ContractViolation::class, 'JOURNAL_QUERY_INVALID');
});