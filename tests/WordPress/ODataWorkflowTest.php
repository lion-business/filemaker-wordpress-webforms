<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\AssistantFormCreator;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\WordPressCatalogueStore;
use FileMakerForms\Connections\ConnectionNetworkPolicy;
use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Connections\ConnectionSecretCipher;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Connections\DataApiTransport;
use FileMakerForms\Connections\ODataClient;
use FileMakerForms\Connections\ODataDiscovery;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\DataApiFormTarget;
use FileMakerForms\Submission\DataApiFormTargetStore;
use FileMakerForms\Submission\FileMakerDeliveryService;
use FileMakerForms\Submission\FileMakerJournal;
use FileMakerForms\Submission\ODataRecordDelivery;

beforeEach(function(): void {
    $this->db = new CatalogueConnection();
    $this->tables = new CatalogueTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->site = get_current_blog_id();
    $this->now = time();
    $this->secret = str_repeat('k', 32);

    CatalogueSchema::install($this->db, $this->tables);
    ConnectionSchema::install($this->db, $this->tables->prefix);

    $this->connections = new ConnectionStore($this->db, $this->tables->prefix, static fn(): ConnectionSecretCipher => new ConnectionSecretCipher(str_repeat('k', 32)));
    $this->connection = $this->connections->save($this->site, null, 0, 'OData delivery', 'https://fm.example.test', true, 'replace', 'odata-user', 'odata-password', 'odata');

    $this->form = contextTestForm();
    $catalogue = new WordPressCatalogueStore($this->db, $this->tables);
    $catalogue->createSource($this->form->sourceId, 'OData workflow');
    editorRestSave($catalogue, $this->form);

    $this->targets = new DataApiFormTargetStore($this->db, $this->tables);
    $this->targets->install();

    $this->target = new DataApiFormTarget($this->connection['id'], 'Destination file', 'Incoming', 'table', ['email' => 'Email']);
    $this->targets->save($this->site, $this->form->id, $this->form->revision, 0, 1, $this->target);
    $this->journal = new FileMakerJournal($this->db, $this->tables, $this->secret);
    $this->journal->install();

    $this->requestId = wp_generate_uuid4();
    $this->envelope = inboxTestEnvelope([
        'request_id' => $this->requestId,
        'form' => (object) ['id' => $this->form->id, 'key' => $this->form->key, 'revision' => $this->form->revision],
        'submitted_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now)
    ]);

    $this->wire = new QueuedDataApiExecutor([]);
    $this->client = new ODataClient(new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['93.184.216.34'], Closure::fromCallable($this->wire), protocol: 'odata'));
    $this->delivery = new ODataRecordDelivery($this->connections, $this->client);
    $this->service = new FileMakerDeliveryService($this->db, $this->tables, $this->secret, 
        fn(int $site, DataApiFormTarget $target, int $revision, string $envelope,): array => $this->delivery->send($site, $target, $revision, $envelope)
    );
});

afterEach(function(): void {
    foreach ([$this->journal->table(), $this->targets->table(), $this->tables->legacyMap, $this->tables->forms, $this->tables->sources, ConnectionSchema::table($this->tables->prefix)] as $table) {
        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
    }

    $this->db->close();
});

it('loads XML metadata and creates and edits an OData Assistant form', function(): void {
    $this->wire->replies = [['status' => 200, 'headers' => ['Content-Type' => 'application/xml'], 'body' => odataAssistantMetadataXml()]];

    $metadata = (new ODataDiscovery($this->connections, $this->client))->tableMetadata($this->site, $this->connection['id'], 1, 'Destination file', 'Incoming');

    expect($this->wire->requests)->toHaveCount(1);
    expect($this->wire->requests[0][CURLOPT_HTTPHEADER])->toContain('Accept: application/xml');

    $creator = new AssistantFormCreator($this->db, $this->tables);
    $row = ['include' => '1', 'field' => 'Email', 'label' => 'Email', 'type' => 'email', 'required' => '1', 'default_enabled' => '1', 'default_value' => 'contact@example.com'];
    $id = $creator->create($this->site, $this->connection['id'], 1, 'Destination file', 'Incoming', $metadata, 'OData contact', [$row], connector: 'odata');

    $before = $creator->load($id)['record'];
    $row['label'] = 'Reply address';

    $creator->create($this->site, $this->connection['id'], 1, 'Destination file', 'Incoming', $metadata, 'Updated OData contact', [$row], $id, $before->revision, 'odata');

    $after = $creator->load($id)['record'];
    $definition = json_decode($after->definitionJson, false, 32, JSON_THROW_ON_ERROR);

    expect($after->id)->toBe($before->id);
    expect($after->sourceId)->toBe($before->sourceId);
    expect($definition->fields[0]->default)->toBe('contact@example.com');
    expect($definition->fields[0]->label->en_US)->toBe('Reply address');

    expect(fn() => $creator->create($this->site, $this->connection['id'], 1, 'Destination file', 'Incoming', $metadata, 'Stale edit', [$row], $id, $before->revision, 'odata'))->toThrow(ContractViolation::class, 'ASSISTANT_FORM_CHANGED');
});

it('delivers mapped table values once and removes journal answers', function(): void {
    $this->wire->replies = [['status' => 201, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"ROWID":123,"Email":"private@example.com"}']];

    $outcome = $this->service->accept($this->site, $this->form, $this->envelope, 1, $this->now);
    $row = $this->journal->find($this->site, $this->requestId);

    expect($outcome->state)->toBe('accepted');
    expect($row['state'])->toBe('delivered');
    expect($row['record_id'])->toBe('123');
    expect($row['payload_json'])->toBe('');
    expect($this->wire->requests)->toHaveCount(1);

    $request = $this->wire->requests[0];

    expect($request[CURLOPT_URL])->toBe('https://fm.example.test/fmi/odata/v4/Destination%20file/Incoming');
    expect(json_decode($request[CURLOPT_POSTFIELDS], true, 64, JSON_THROW_ON_ERROR))->toBe(['Email' => 'private@example.com']);
});

it('sends the full envelope only to a script and requires correlated acceptance', function(string $case): void {
    $target = new DataApiFormTarget($this->connection['id'], 'Destination file', '', 'odata_script', [], 'ReceiveSubmission', '', 'all_fields');

    $this->targets->save($this->site, $this->form->id, $this->form->revision, 1, 1, $target);

    $receipt = scriptDeliveryResultJson($case === 'wrong_request' ? wp_generate_uuid4() : $this->requestId, $case === 'rejected' ? 'rejected' : 'accepted');

    $this->wire->replies = [odataCatalogueReply($receipt)];
    $this->service->accept($this->site, $this->form, $this->envelope, 2, $this->now);

    $row = $this->journal->find($this->site, $this->requestId);
    $expected = match ($case) {
        'accepted' => 'delivered',
        'rejected' => 'rejected',
        'wrong_request' => 'outcome_unknown'
    };

    expect($row['state'])->toBe($expected);
    expect($this->wire->requests)->toHaveCount(1);

    $request = $this->wire->requests[0];

    expect($request[CURLOPT_URL])->toEndWith('/Destination%20file/Script.ReceiveSubmission');
    expect(json_decode($request[CURLOPT_POSTFIELDS], true, 64, JSON_THROW_ON_ERROR))->toBe(['scriptParameterValue' => $this->envelope]);

    if ($expected === 'delivered') {
        expect($row['payload_json'])->toBe('');
    } else {
        expect($row['payload_json'])->not->toBe('');
        expect(fn() => $this->service->resend($this->site, $this->requestId, $this->now + 1))->toThrow(ContractViolation::class, 'JOURNAL_RESEND_UNAVAILABLE');
    }
})->with(['accepted', 'rejected', 'wrong_request']);

it('distinguishes failures before transmission from lost write responses', function(): void {
    $deniedClient = new ODataClient(new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['10.0.0.1'], Closure::fromCallable($this->wire), protocol: 'odata'));
    $notSent = (new ODataRecordDelivery($this->connections, $deniedClient))->send($this->site, $this->target, 1, $this->envelope);

    expect($notSent['status'])->toBe('not_sent');
    expect($this->wire->requests)->toBe([]);

    $unknown = $this->delivery->send($this->site, $this->target, 1, $this->envelope);

    expect($unknown['status'])->toBe('outcome_unknown');
    expect($this->wire->requests)->toHaveCount(1);
});

it('rejects target modes belonging to the other connector', function(): void {
    $target = new DataApiFormTarget($this->connection['id'], 'Destination file', 'Incoming', 'layout', ['email' => 'Email']);

    expect(fn() => $this->targets->save($this->site, $this->form->id, $this->form->revision, 1, 1, $target))->toThrow(ContractViolation::class, 'TARGET_CONNECTOR_MISMATCH');
    expect($this->targets->find($this->site, $this->form->id)['target']->mode)->toBe('table');
});

it('retains answers and blocks resend when a sender unexpectedly throws', function(): void {
    $service = new FileMakerDeliveryService($this->db, $this->tables, $this->secret, static function(): never {
        throw new RuntimeException('UNCONFIRMED_SENDER_FAILURE');
    });

    $outcome = $service->accept($this->site, $this->form, $this->envelope, 1, $this->now);
    $row = $this->journal->find($this->site, $this->requestId);

    expect($outcome->state)->toBe('accepted');
    expect($row['state'])->toBe('outcome_unknown');
    expect($row['payload_json'])->not->toBe('');

    expect(fn() => $service->resend($this->site, $this->requestId, $this->now + 1))->toThrow(ContractViolation::class, 'JOURNAL_RESEND_UNAVAILABLE');
});