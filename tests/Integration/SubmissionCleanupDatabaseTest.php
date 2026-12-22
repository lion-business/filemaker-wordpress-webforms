<?php
declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\SubmissionAdmissionStore;
use FileMakerForms\Submission\SubmissionRatePolicy;
use FileMakerForms\Submission\SubmissionSchema;
use FileMakerForms\Submission\SubmissionTables;

beforeEach(function(): void {
    $this->tables = new SubmissionTables('fmwt_'.bin2hex(random_bytes(6)).'_');

    $this->db = new CatalogueConnection();
    SubmissionSchema::install($this->db, $this->tables);
    $this->store = admissionTestStore($this->db, $this->tables);
});

afterEach(function(): void {
    if (!isset($this->tables, $this->db) || !str_starts_with($this->tables->prefix, 'fmwt_')) {
        return;
    }

    foreach ([$this->tables->requests, $this->tables->limits] as $table) {
        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
    }
});

it('enforces early peer and site limits independently from admission counters', function(): void {
    $store = new SubmissionAdmissionStore($this->db, $this->tables,new SubmissionRatePolicy(str_repeat('k', 32), entryPeerLimit: 1, entrySiteLimit: 2));
    $store->consumeEntry(1, '192.0.2.1', 1000);

    expect(fn() => $store->consumeEntry(1, '192.0.2.1', 1001))->toThrow(ContractViolation::class, 'SUBMISSION_RATE_LIMITED');

    $store->consumeEntry(1, '192.0.2.2', 1001);

    expect(fn() => $store->consumeEntry(1, '192.0.2.3', 1001))->toThrow(ContractViolation::class, 'SUBMISSION_RATE_LIMITED');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->requests}`"))->toBe('0');
    expect($this->db->scalar("SELECT SUM(attempts) FROM `{$this->tables->limits}`"))->toBe('4');
});

it('deletes only expired confirmed terminal metadata and keeps unresolved identities', function(): void {
    $states = ['accepted', 'rejected', 'error', 'unknown', 'processing', 'reserved'];

    foreach ($states as $i => $state) {
        $attempt = admissionTestAttempt(['requestId' => sprintf('eeeeeeee-eeee-4eee-8eee-%012d', $i + 1)]);

        $this->store->admit($attempt, '192.0.2.1', 1000);

        $this->db->run($this->db->sql("UPDATE `{$this->tables->requests}` SET state=%s,expires_at=1100 WHERE request_id=%s", $state, $attempt->requestId));
    }

    expect($this->store->cleanup(1100, 1))->toBe(['limits' => 0, 'requests' => 1]);
    expect($this->store->cleanup(1200, 100))->toBe(['limits' => 3, 'requests' => 2]);
    expect(array_column($this->db->rows("SELECT state FROM `{$this->tables->requests}` ORDER BY state"), 'state'))->toBe(['processing', 'reserved', 'unknown']);
    expect($this->store->cleanup(1200, 100))->toBe(['limits' => 0, 'requests' => 0]);
});

it('keeps current records and rejects unbounded cleanup requests', function(): void {
    $this->store->admit(admissionTestAttempt(), '192.0.2.1', 1000);

    expect($this->store->cleanup(1199))->toBe(['limits' => 0, 'requests' => 0]);
    expect(fn() => $this->store->cleanup(1200, 0))->toThrow(InvalidArgumentException::class);
    expect(fn() => $this->store->cleanup(1200, 501))->toThrow(InvalidArgumentException::class);
});

it('upgrades a missing cleanup index without changing request data', function(): void {
    $this->store->admit(admissionTestAttempt(), '192.0.2.1', 1000);

    $before = $this->db->rows("SELECT * FROM `{$this->tables->requests}`");

    $this->db->run("ALTER TABLE `{$this->tables->requests}` DROP INDEX cleanup");

    expect(fn() => $this->store->cleanup(1200))->toThrow(RuntimeException::class, 'SUBMISSION_CLEANUP_INDEX_INVALID');

    SubmissionSchema::install($this->db, $this->tables);

    expect($this->db->rows("SELECT * FROM `{$this->tables->requests}`"))->toBe($before);

    SubmissionSchema::verifyCleanupIndex($this->db, $this->tables);
});