<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\LocalInboxDestination;
use FileMakerForms\Submission\LocalInboxPolicy;
use FileMakerForms\Submission\LocalInboxSchema;
use FileMakerForms\Submission\LocalInboxStore;
use FileMakerForms\Submission\SubmissionDeliveryCoordinator;
use FileMakerForms\Submission\SubmissionReceiptToken;
use FileMakerForms\Submission\SubmissionSchema;
use FileMakerForms\Submission\SubmissionTables;

beforeEach(function(): void {
    $this->tables = new SubmissionTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();

    LocalInboxSchema::install($this->db, $this->tables);
    SubmissionSchema::install($this->db, $this->tables);

    $this->inbox = new LocalInboxStore($this->db, $this->tables);
    $this->table = LocalInboxSchema::table($this->tables);
});

afterEach(function(): void {
    if (!isset($this->tables, $this->db) || !str_starts_with($this->tables->prefix, 'fmwt_')) {
        return;
    }

    foreach ([LocalInboxSchema::table($this->tables), $this->tables->requests, $this->tables->limits] as $table) {
        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
    }
});

it('stores once and preserves original expiry on retry', function(): void {
    $first = inboxTestEntry();

    expect($this->inbox->save($first))->toBeTrue();
    expect($this->inbox->save(inboxTestEntry(['now' => $first->receivedAt + 1, 'policy' => new LocalInboxPolicy(30)])))->toBeFalse();

    $row = $this->db->rows("SELECT * FROM `{$this->table}`")[0];

    expect($row['payload_json'])->toBe($first->payloadJson);
    expect((int) $row['expires_at'])->toBe($first->expiresAt);
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->table}`"))->toBe('1');

    LocalInboxSchema::install($this->db, $this->tables);

    expect($this->db->rows("SELECT * FROM `{$this->table}`")[0])->toBe($row);
});

it('rejects conflicts without replacing the original snapshot', function(): void {
    $entry = inboxTestEntry();
    $this->inbox->save($entry);

    expect(fn() => $this->inbox->save(inboxTestEntry(['envelope' => inboxTestEnvelope(['values' => (object) ['email' => 'other@example.com']])])))
        ->toThrow(ContractViolation::class, 'INBOX_REQUEST_CONFLICT');

    expect($this->db->scalar("SELECT payload_json FROM `{$this->table}`"))->toBe($entry->payloadJson);
});

it('isolates identical request ids by site', function(): void {
    $first = inboxTestEntry();
    $form = editorProjectionRecord(state: 'active');
    $other = inboxTestEntry(['context' => contextTestPlacement($form, ['siteId' => 2])]);

    $this->inbox->save($first);
    $this->inbox->save($other);

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->table}`"))->toBe('2');
    expect($this->inbox->erase(1, $first->requestId, $first->receivedAt + 1))->toBeTrue();
    expect($this->db->scalar("SELECT state FROM `{$this->table}` WHERE site_id=2"))->toBe('stored');
});

it('erases payloads and retains a bounded replay marker', function(): void {
    $entry = inboxTestEntry();
    $this->inbox->save($entry);

    $now = $entry->receivedAt + 1;

    expect($this->inbox->erase($entry->siteId, $entry->requestId, $now))->toBeTrue();
    expect($this->inbox->erase($entry->siteId, $entry->requestId, $now + 1))->toBeFalse();

    $row = $this->db->rows("SELECT * FROM `{$this->table}`")[0];

    expect($row['payload_json'])->toBe('');
    expect($row['binding_digest'])->toBe('');
    expect($row['state'])->toBe('erased');
    expect((int) $row['purge_after'])->toBe($now + LocalInboxPolicy::DEDUPLICATION_SECONDS);
    expect(json_encode($row, JSON_THROW_ON_ERROR))->not->toContain('private@example.com', 'Contact');
    expect(fn() => $this->inbox->save(inboxTestEntry(['now' => $now + 1])))->toThrow(ContractViolation::class, 'INBOX_REQUEST_ERASED');

    expect($this->inbox->cleanup($now + LocalInboxPolicy::DEDUPLICATION_SECONDS - 1)['purged'])->toBe(0);
    expect($this->inbox->cleanup($now + LocalInboxPolicy::DEDUPLICATION_SECONDS)['purged'])->toBe(1);
});

it('honors expiry boundaries and manual retention', function(): void {
    $entry = inboxTestEntry(['policy' => new LocalInboxPolicy(30)]);
    $manual = inboxTestEntry(['envelope' => inboxTestEnvelope(['request_id' => 'ffffffff-ffff-4fff-8fff-ffffffffffff']), 'policy' => new LocalInboxPolicy(0)]);

    $this->inbox->save($entry);
    $this->inbox->save($manual);

    expect($this->inbox->cleanup($entry->expiresAt - 1))->toBe(['erased' => 0, 'purged' => 0]);
    expect(fn() => $this->inbox->save(inboxTestEntry(['now' => $entry->expiresAt])))->toThrow(ContractViolation::class, 'INBOX_ENTRY_EXPIRED');
    expect($this->inbox->cleanup($entry->expiresAt))->toBe(['erased' => 1, 'purged' => 0]);
    expect($this->db->scalar($this->db->sql("SELECT payload_json FROM `{$this->table}` WHERE request_id=%s", $manual->requestId)))->toBe($manual->payloadJson);
});

it('bounds cleanup and rejects invalid limits', function(): void {
    $expiry = 0;

    foreach (range(1, 3) as $number) {
        $entry = inboxTestEntry([
            'envelope' => inboxTestEnvelope(['request_id' => 'f0000000-0000-4000-8000-'.str_pad((string) $number, 12, '0', STR_PAD_LEFT)]),
            'policy' => new LocalInboxPolicy(30)
        ]);

        $expiry = $entry->expiresAt;
        $this->inbox->save($entry);
    }

    expect($this->inbox->cleanup($expiry, 2))->toBe(['erased' => 2, 'purged' => 0]);
    expect($this->inbox->cleanup($expiry, 2))->toBe(['erased' => 1, 'purged' => 0]);

    expect(fn() => $this->inbox->cleanup($expiry, 501))->toThrow(InvalidArgumentException::class);
});

it('refuses storage without the unique identity index', function(): void {
    $this->db->run("ALTER TABLE `{$this->table}` DROP PRIMARY KEY");

    expect(fn() => $this->inbox->save(inboxTestEntry()))->toThrow(RuntimeException::class, 'INBOX_SCHEMA_INDEX_INVALID');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->table}`"))->toBe('0');
});

it('confirms local acceptance after committed persistence', function(): void {
    $entry = inboxTestEntry();
    $form = editorProjectionRecord(state: 'active');
    $context = contextTestPlacement($form);
    $destination = new LocalInboxDestination($this->inbox, $form, $context, ['email'], new LocalInboxPolicy(90), 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 1, str_repeat('k', 32), static fn(): int => $entry->receivedAt);
    $coordinator = new SubmissionDeliveryCoordinator(admissionTestStore($this->db, $this->tables), $destination, new SubmissionReceiptToken(str_repeat('k', 32)), str_repeat('k', 32));
    $token = deliveryTestSubmit($coordinator, ['form' => $form, 'placement' => $context, 'now' => $entry->receivedAt]);
    $reader = new CatalogueConnection();

    expect($reader->scalar("SELECT COUNT(*) FROM `{$this->table}` WHERE state='stored'"))->toBe('1');
    expect($coordinator->receipt($token, 1, str_repeat('s', 64), $entry->receivedAt + 1)['status'])->toBe('accepted');
    expect($this->db->scalar("SELECT confirmation FROM `{$this->tables->requests}`"))->toBe('local_storage');

    deliveryTestSubmit($coordinator, ['form' => $form, 'placement' => $context, 'now' => $entry->receivedAt + 1]);

    expect($reader->scalar("SELECT COUNT(*) FROM `{$this->table}`"))->toBe('1');
});

it('rejects route mismatches and does not accept failed storage', function(): void {
    $form = editorProjectionRecord(state: 'active');
    $destination = new LocalInboxDestination($this->inbox, $form, contextTestPlacement($form), ['email'], new LocalInboxPolicy(90), 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 1, str_repeat('k', 32), static fn(): int => 1794902400);

    expect(fn() => $destination->deliver(inboxTestEnvelope(), 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 2))->toThrow(ContractViolation::class, 'INBOX_DESTINATION_MISMATCH');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->table}`"))->toBe('0');

    $this->db->run("DROP TABLE `{$this->table}`");

    expect(fn() => $destination->deliver(inboxTestEnvelope(), 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 1))->toThrow(RuntimeException::class, 'INBOX_SCHEMA_ENGINE_INVALID');

    $coordinator = new SubmissionDeliveryCoordinator(admissionTestStore($this->db, $this->tables), $destination, new SubmissionReceiptToken(str_repeat('k', 32)), str_repeat('k', 32));
    $token = deliveryTestSubmit($coordinator, ['form' => $form, 'placement' => contextTestPlacement($form), 'now' => 1794902400]);

    expect($coordinator->receipt($token, 1, str_repeat('s', 64), 1794902401)['status'])->toBe('unknown');
    expect($this->db->scalar("SELECT confirmation FROM `{$this->tables->requests}`"))->toBe('none');
});

it('rolls back erasure when later cleanup fails', function(): void {
    $entry = inboxTestEntry(['policy' => new LocalInboxPolicy(30)]);

    $this->inbox->save($entry);

    $marker = inboxTestEntry(['envelope' => inboxTestEnvelope(['request_id' => 'ffffffff-ffff-4fff-8fff-ffffffffffff'])]);

    $this->inbox->save($marker);
    $this->inbox->erase($marker->siteId, $marker->requestId, $marker->receivedAt);

    $guard = $this->tables->prefix.'guard';

    $this->db->run("CREATE TABLE `{$guard}` (site_id BIGINT UNSIGNED NOT NULL, request_id CHAR(36) NOT NULL, FOREIGN KEY (site_id,request_id) REFERENCES `{$this->table}` (site_id,request_id)) ENGINE=InnoDB 
        DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");

    try {
        $this->db->run($this->db->sql("INSERT INTO `{$guard}` VALUES (%d,%s)", $marker->siteId, $marker->requestId));

        expect(fn() => $this->inbox->cleanup($entry->expiresAt))->toThrow(RuntimeException::class, 'CATALOGUE_DATABASE_FAILED');
        expect($this->db->scalar($this->db->sql("SELECT payload_json FROM `{$this->table}` WHERE request_id=%s", $entry->requestId)))->toBe($entry->payloadJson);
        expect($this->db->scalar($this->db->sql("SELECT state FROM `{$this->table}` WHERE request_id=%s", $entry->requestId)))->toBe('stored');
    } finally {
        $this->db->run("DROP TABLE IF EXISTS `{$guard}`");
    }
});

it('serializes concurrent identical requests', function(): void {
    $workers = [];

    try {
        for ($number = 0; $number < 2; $number++) {
            $workers[] = inboxStartWorker([
                'prefix' => $this->tables->prefix,
                'definition' => editorProjectionRecord(state: 'active')->definitionJson,
                'envelope' => inboxTestEnvelope()
            ]);
        }

        foreach ($workers as $worker) {
            fwrite($worker['pipes'][0], "GO\n");
            fflush($worker['pipes'][0]);
        }

        $results = [];

        foreach ($workers as $worker) {
            $results[] = admissionWorkerLine($worker['pipes'][1]);
        }

        sort($results);

        expect($results)->toBe(['CREATED', 'DUPLICATE']);
        expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->table}`"))->toBe('1');
    } finally {
        foreach ($workers as $worker) {
            admissionStopWorker($worker);
        }
    }
});