<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\WordPressCatalogueStore;
use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Connections\ConnectionSecretCipher;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Connections\OdbcDiscovery;
use FileMakerForms\Connections\OdbcSettings;
use FileMakerForms\Connections\OdbcTransport;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\DataApiFormTarget;
use FileMakerForms\Submission\DataApiFormTargetStore;
use FileMakerForms\Submission\FileMakerDeliveryService;
use FileMakerForms\Submission\FileMakerJournal;
use FileMakerForms\Submission\OdbcRecordDelivery;

beforeEach(function(): void {
    $this->db = new CatalogueConnection();
    $this->tables = new CatalogueTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->site = get_current_blog_id();
    $this->now = time();
    $this->secret = str_repeat('k', 32);

    CatalogueSchema::install($this->db, $this->tables);
    ConnectionSchema::install($this->db, $this->tables->prefix);

    $this->connections = new ConnectionStore($this->db, $this->tables->prefix, static fn(): ConnectionSecretCipher => new ConnectionSecretCipher(str_repeat('k', 32)));
    $this->connection = $this->connections->save($this->site, null, 0, 'ODBC test', (new OdbcSettings('FM_Test', 'Test File'))->toJson(), true, 'replace', 'test-user', 'test-password', 'odbc');

    $this->pdo = new RecordingOdbcPdo();
    $this->transport = new OdbcTransport(fn(string $dsn, string $user, string $password): PDO => $this->pdo);

    $this->form = contextTestForm();
    $catalogue = new WordPressCatalogueStore($this->db, $this->tables);
    $catalogue->createSource($this->form->sourceId, 'ODBC test');
    editorRestSave($catalogue, $this->form);

    $this->targets = new DataApiFormTargetStore($this->db, $this->tables);
    $this->targets->install();
    $this->target = new DataApiFormTarget($this->connection['id'], 'Test File', 'Incoming', 'table', ['email' => 'Email']);
    $this->targets->save($this->site, $this->form->id, $this->form->revision, 0, 1, $this->target);

    $this->journal = new FileMakerJournal($this->db, $this->tables, $this->secret);
    $this->journal->install();

    $this->requestId = wp_generate_uuid4();
    $this->envelope = inboxTestEnvelope([
        'request_id' => $this->requestId,
        'form' => (object) ['id' => $this->form->id, 'key' => $this->form->key, 'revision' => $this->form->revision],
        'submitted_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now)
    ]);

    $delivery = new OdbcRecordDelivery($this->connections, $this->transport);

    $this->service = new FileMakerDeliveryService($this->db, $this->tables, $this->secret, static fn(int $site, DataApiFormTarget $target, int $revision, string $envelope): array => $delivery->send($site, $target, $revision, $envelope));
});

afterEach(function(): void {
    foreach ([$this->journal->table(), $this->targets->table(), $this->tables->legacyMap, $this->tables->forms, $this->tables->sources, ConnectionSchema::table($this->tables->prefix)] as $table) {
        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
    }

    $this->db->close();
});

it('discovers normal scalar fields through the named DSN', function(): void {
    $this->pdo->replies = [
        [['TableName' => 'Incoming']],
        [['FieldName' => 'Email', 'FieldType' => 'VARCHAR', 'FieldClass' => 'Normal', 'FieldReps' => '1'],
         ['FieldName' => 'Calculated', 'FieldType' => 'VARCHAR', 'FieldClass' => 'Calculated', 'FieldReps' => '1']]
    ];

    $metadata = (new OdbcDiscovery($this->connections, $this->transport))->tableMetadata($this->site, $this->connection['id'], 1, 'Test File', 'Incoming');

    expect(array_column($metadata->fieldMetaData, 'name'))->toBe(['Email']);
    expect($this->pdo->statements[1]->bindings)->toBe([1 => 'Incoming']);
});

it('confirms one inserted row and clears journal answers', function(): void {
    $outcome = $this->service->accept($this->site, $this->form, $this->envelope, 1, $this->now);
    $row = $this->journal->find($this->site, $this->requestId);

    expect($outcome->state)->toBe('accepted');
    expect($row['state'])->toBe('delivered');
    expect($row['payload_json'])->toBe('');
    expect($row['record_id'])->toBe('');
    expect($this->pdo->executions)->toBe(1);
    expect($this->pdo->statements[0]->bindings)->toBe([1 => 'private@example.com']);
});

it('keeps uncertain writes ineligible for resend', function(string $failure): void {
    if ($failure === 'lost_response') {
        $this->pdo->failExecute = true;
    } else {
        $this->pdo->affected = -1;
    }

    $this->service->accept($this->site, $this->form, $this->envelope, 1, $this->now);

    $row = $this->journal->find($this->site, $this->requestId);

    expect($row['state'])->toBe('outcome_unknown');
    expect($row['payload_json'])->not->toBe('');
    expect($this->pdo->executions)->toBe(1);

    expect(fn() => $this->service->resend($this->site, $this->requestId, $this->now + 1))->toThrow(ContractViolation::class, 'JOURNAL_RESEND_UNAVAILABLE');
})->with(['lost_response', 'unknown_rowcount']);

it('allows explicit resend after a confirmed preparation failure', function(): void {
    $this->pdo->failPrepare = true;
    $this->service->accept($this->site, $this->form, $this->envelope, 1, $this->now);

    expect($this->journal->find($this->site, $this->requestId)['state'])->toBe('not_sent');
    expect($this->pdo->executions)->toBe(0);

    $this->pdo->failPrepare = false;
    $this->service->resend($this->site, $this->requestId, $this->now + 1);

    $row = $this->journal->find($this->site, $this->requestId);

    expect($row['state'])->toBe('delivered');
    expect((int) $row['attempts'])->toBe(2);
    expect($this->pdo->executions)->toBe(1);
});

it('rejects FileMaker script targets on ODBC connections', function(): void {
    $target = new DataApiFormTarget($this->connection['id'], 'Test File', '', 'odata_script', [], 'ReceiveSubmission', '', 'all_fields');

    expect(fn() => $this->targets->save($this->site, $this->form->id, $this->form->revision, 1, 1, $target))->toThrow(ContractViolation::class, 'TARGET_CONNECTOR_MISMATCH');

    expect($this->pdo->executions)->toBe(0);
});

it('rejects a destination database different from the connection settings', function(): void {
    $target = new DataApiFormTarget($this->connection['id'], 'Other File', 'Incoming', 'table', ['email' => 'Email']);

    expect(fn() => $this->targets->save($this->site, $this->form->id, $this->form->revision, 1, 1, $target))->toThrow(ContractViolation::class, 'ODBC_DATABASE_MISMATCH');
    expect($this->targets->find($this->site, $this->form->id)['target']->database)->toBe('Test File');
    expect($this->pdo->executions)->toBe(0);
});