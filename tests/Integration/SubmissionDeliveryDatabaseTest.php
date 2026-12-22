<?php
declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\PublicSubmissionParser;
use FileMakerForms\Submission\SubmissionDeliveryCoordinator;
use FileMakerForms\Submission\SubmissionOutcome;
use FileMakerForms\Submission\SubmissionReceiptToken;
use FileMakerForms\Submission\SubmissionSchema;
use FileMakerForms\Submission\SubmissionTables;

beforeEach(function(): void {
    $this->tables = new SubmissionTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();
    SubmissionSchema::install($this->db, $this->tables);

    $this->store = admissionTestStore($this->db, $this->tables);
    $this->destination = new RecordingSubmissionDestination();
    $this->receipts = new SubmissionReceiptToken(str_repeat('k', 32));
    $this->coordinator = new SubmissionDeliveryCoordinator($this->store, $this->destination, $this->receipts, str_repeat('k', 32));
});

afterEach(function(): void {
    if (!isset($this->tables, $this->db) || !str_starts_with($this->tables->prefix, 'fmwt_')) {
        return;
    }

    foreach ([$this->tables->requests, $this->tables->limits] as $table) {
        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
    }
});

it('delivers once and persists explicit normalized evidence', function(string $evidence, string $status, string $confirmation): void {
    $this->destination->behavior = fn(): SubmissionOutcome => SubmissionOutcome::fromEvidence($evidence);

    $token = deliveryTestSubmit($this->coordinator);

    expect($this->destination->calls)->toHaveCount(1);

    $outgoing = json_decode($this->destination->calls[0][0], false, 64, JSON_THROW_ON_ERROR);

    expect($outgoing->kind)->toBe('fm_forms.submission');
    expect($outgoing->request_id)->toBe('eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee');
    expect($outgoing->values->email)->toBe('private@example.com');

    expect($this->destination->calls[0][1])->toBe('dddddddd-dddd-4ddd-8ddd-dddddddddddd');
    expect($this->destination->calls[0][2])->toBe(1);

    expect($this->coordinator->receipt($token, 1, str_repeat('s', 64), 1001))->toBe(['request_id' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', 'status' => $status]);

    $row = $this->db->rows("SELECT state,result_code,confirmation FROM `{$this->tables->requests}`")[0];

    expect($row['state'])->toBe($status);
    expect($row['confirmation'])->toBe($confirmation);
    expect($row['result_code'])->toBe(SubmissionOutcome::fromEvidence($evidence)->code);
})->with([
    ['local_storage', 'accepted', 'local_storage'],
    ['remote_write', 'accepted', 'remote_write'],
    ['business_acceptance', 'accepted', 'business_acceptance'],
    ['business_rejection', 'rejected', 'business_rejection'],
    ['not_delivered', 'error', 'none'],
    ['unconfirmed', 'unknown', 'none']
]);

it('treats thrown delivery failures as unknown without retrying or leaking details', function(): void {
    $this->destination->behavior = function (): SubmissionOutcome {
        throw new RuntimeException('password=private remote-answer@example.com');
    };

    $first = deliveryTestSubmit($this->coordinator);
    $duplicate = deliveryTestSubmit($this->coordinator, ['now' => 1002, 'destinationRevision' => 2]);

    expect($this->destination->calls)->toHaveCount(1);

    foreach ([$first, $duplicate] as $token) {
        $result = $this->coordinator->receipt($token, 1, str_repeat('s', 64), 1003);

        expect($result['status'])->toBe('unknown');
        expect(json_encode($result, JSON_THROW_ON_ERROR))->not->toContain('password', 'private', 'remote-answer');
    }

    expect(json_encode($this->db->rows("SELECT * FROM `{$this->tables->requests}`"), JSON_THROW_ON_ERROR))->not->toContain('password', 'private@example.com', 'remote-answer');
});

it('returns a duplicate receipt without delivering to a changed route', function(): void {
    deliveryTestSubmit($this->coordinator);

    $token = deliveryTestSubmit($this->coordinator, [
        'destinationId' => 'ffffffff-ffff-4fff-8fff-ffffffffffff',
        'destinationRevision' => 2,
        'now' => 1002
    ]);

    expect($this->destination->calls)->toHaveCount(1);

    expect($this->coordinator->receipt($token, 1, str_repeat('s', 64), 1003)['status'])->toBe('accepted');
});

it('does not deliver a duplicate that is already processing', function(): void {
    $reserved = $this->store->admit(admissionTestAttempt(), '192.0.2.1', 1000);

    $this->store->claim(1, 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', $reserved->ownerToken, 1000);

    $token = deliveryTestSubmit($this->coordinator, ['now' => 1001]);

    expect($this->destination->calls)->toBe([]);
    expect($this->coordinator->receipt($token, 1, str_repeat('s', 64), 1002)['status'])->toBe('pending');
});

it('reads current database state rather than embedding a success assertion in a receipt', function(): void {
    $coordinator = $this->coordinator;
    $token = $this->receipts->issue(1, 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', str_repeat('s', 64), 1000);

    $this->destination->behavior = function() use($coordinator, $token): SubmissionOutcome {
        expect($coordinator->receipt($token, 1, str_repeat('s', 64), 1000)['status'])->toBe('pending');

        return SubmissionOutcome::fromEvidence('remote_write');
    };

    deliveryTestSubmit($this->coordinator);

    expect($this->coordinator->receipt($token, 1, str_repeat('s', 64), 1001)['status'])->toBe('accepted');
});

it('rejects invalid values and changed deployment keys before any reservation', function(): void {
    expect(fn() => deliveryTestSubmit($this->coordinator, ['request' => deliveryTestRequest(new stdClass())]))->toThrow(ContractViolation::class, 'FIELD_REQUIRED');
    expect(fn() => deliveryTestSubmit($this->coordinator, ['deployedKeys' => []]))->toThrow(ContractViolation::class, 'PLACEMENT_INVALID');

    expect($this->destination->calls)->toBe([]);

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->requests}`"))->toBe('0');
});

it('bounds the complete outgoing envelope including server-owned hidden values', function(): void {
    $fields = [];
    $values = new stdClass();
    $keys = [];

    for ($i = 0; $i < 12; $i++) {
        $key = 'text_'.$i;
        $keys[] = $key;
        $fields[] = ['key' => $key];
        $values->{$key} = str_repeat('x', 20000);
    }

    $keys[] = 'tail';
    $fields[] = ['key' => 'tail'];
    $values->tail = '';

    $hidden = str_repeat('h', 20000);
    $fields[] = ['key' => 'hidden', 'type' => 'hidden', 'default' => $hidden];

    $projected = clone $values;
    $projected->hidden = $hidden;

    $values->tail = str_repeat('x', PublicSubmissionParser::MAX_BYTES - 128 - strlen(json_encode($projected, JSON_THROW_ON_ERROR)));
    $definition = submissionTestDefinition($fields);
    $form = contextTestForm(['definitionJson' => json_encode($definition, JSON_THROW_ON_ERROR)]);

    $placement = contextTestPlacement($form, ['deployedKeys' => $keys]);

    expect(fn() => deliveryTestSubmit($this->coordinator, [
        'form' => $form,
        'placement' => $placement,
        'deployedKeys' => $keys,
        'request' => deliveryTestRequest($values),
    ]))->toThrow(ContractViolation::class, 'JSON_TOO_LARGE');

    expect($this->destination->calls)->toBe([]);
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->requests}`"))->toBe('0');
});

it('authenticates receipts before accessing unavailable storage', function(): void {
    $this->db->run("DROP TABLE `{$this->tables->requests}`");

    expect(fn() => $this->coordinator->receipt('forged', 1, str_repeat('s', 64), 1001))->toThrow(ContractViolation::class, 'SUBMISSION_RECEIPT_INVALID');
});

it('rejects missing and expired receipt records without disclosing other metadata', function(): void {
    $missing = $this->receipts->issue(1, 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', str_repeat('s', 64), 1000);

    expect(fn() => $this->coordinator->receipt($missing, 1, str_repeat('s', 64), 1001))->toThrow(ContractViolation::class, 'SUBMISSION_RECEIPT_UNAVAILABLE');

    $token = deliveryTestSubmit($this->coordinator);

    $this->db->run("UPDATE `{$this->tables->requests}` SET expires_at=1001");

    expect(fn() => $this->coordinator->receipt($token, 1, str_repeat('s', 64), 1001))->toThrow(ContractViolation::class, 'SUBMISSION_RECEIPT_UNAVAILABLE');
});

it('preserves an existing reservation when upgrading the known previous schema', function(): void {
    $reserved = $this->store->admit(admissionTestAttempt(), '192.0.2.1', 1000);
    $before = $this->db->rows("SELECT request_id,binding_digest,owner_digest,state FROM `{$this->tables->requests}`");

    $this->db->run("ALTER TABLE `{$this->tables->requests}` DROP COLUMN result_code, DROP COLUMN confirmation");

    SubmissionSchema::install($this->db, $this->tables);
    SubmissionSchema::install($this->db, $this->tables);

    expect($this->db->rows("SELECT request_id,binding_digest,owner_digest,state FROM `{$this->tables->requests}`"))->toBe($before);

    expect($this->store->claim(1, 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', $reserved->ownerToken, 1001))->toBeTrue();
});

it('does not report acceptance when outcome persistence becomes unavailable after delivery', function(): void {
    $db = $this->db;
    $table = $this->tables->requests;

    $this->destination->behavior = function() use($db, $table): SubmissionOutcome {
        $db->run("ALTER TABLE `{$table}` DROP PRIMARY KEY");

        return SubmissionOutcome::fromEvidence('remote_write');
    };

    expect(fn() => deliveryTestSubmit($this->coordinator))->toThrow(RuntimeException::class, 'SUBMISSION_SCHEMA_INDEX_INVALID');

    expect($this->destination->calls)->toHaveCount(1);
    expect($this->db->scalar("SELECT state FROM `{$table}`"))->toBe('processing');

    expect(fn() => deliveryTestSubmit($this->coordinator, ['now' => 1001]))->toThrow(RuntimeException::class, 'SUBMISSION_SCHEMA_INDEX_INVALID');

    expect($this->destination->calls)->toHaveCount(1);
});