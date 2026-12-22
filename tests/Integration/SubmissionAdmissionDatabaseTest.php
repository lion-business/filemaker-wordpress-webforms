<?php
declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Contracts\ContractViolation;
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

it('reserves once and returns the original destination without another owner token', function(): void {
    $attempt = admissionTestAttempt();
    $first = $this->store->admit($attempt, '192.0.2.1', 1000);

    $duplicate = $this->store->admit(admissionTestAttempt(['destinationId' => 'ffffffff-ffff-4fff-8fff-ffffffffffff', 'destinationRevision' => 2]), '192.0.2.1', 1001);

    expect($first->created)->toBeTrue();
    expect($first->ownerToken)->toMatch('/^[a-f0-9]{64}$/');
    expect($duplicate->created)->toBeFalse();
    expect($duplicate->ownerToken)->toBeNull();
    expect($duplicate->destinationId)->toBe($attempt->destinationId);
    expect($duplicate->destinationRevision)->toBe(1);

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->requests}`"))->toBe('1');

    $row = $this->db->rows("SELECT * FROM `{$this->tables->requests}`")[0];
    $stored = json_encode($row, JSON_THROW_ON_ERROR);

    expect($stored)->not->toContain('private@example.com', '192.0.2.1', str_repeat('s', 64), $first->ownerToken);
});

it('rejects changed answers or scope while counting the conflicting attempt', function(array $changes): void {
    $this->store->admit(admissionTestAttempt(), '192.0.2.1', 1000);

    expect(fn() => $this->store->admit(admissionTestAttempt($changes), '192.0.2.1', 1001))->toThrow(ContractViolation::class, 'SUBMISSION_REQUEST_CONFLICT');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->requests}`"))->toBe('1');
    expect($this->db->scalar("SELECT SUM(attempts) FROM `{$this->tables->limits}`"))->toBe('6');
})->with([
    [['values' => (object) ['email' => 'changed@example.com']]],
    [['visitorScope' => str_repeat('t', 64)]]
]);

it('allows only the private owner to claim and finalize once', function(string $outcome): void {
    $attempt = admissionTestAttempt();
    $reserved = $this->store->admit($attempt, '192.0.2.1', 1000);
    $owner = $reserved->ownerToken;

    expect($owner)->toBeString();

    expect($this->store->claim(1, $attempt->requestId, str_repeat('0', 64), 1001))->toBeFalse();
    expect($this->store->finish(1, $attempt->requestId, $owner, $outcome))->toBeFalse();
    expect($this->store->claim(1, $attempt->requestId, $owner, 1001))->toBeTrue();
    expect($this->store->claim(1, $attempt->requestId, $owner, 1001))->toBeFalse();
    expect($this->store->finish(1, $attempt->requestId, str_repeat('0', 64), $outcome))->toBeFalse();
    expect($this->store->finish(1, $attempt->requestId, $owner, $outcome))->toBeTrue();
    expect($this->store->finish(1, $attempt->requestId, $owner, 'accepted'))->toBeFalse();

    $duplicate = $this->store->admit($attempt, '192.0.2.1', 1002);

    expect($duplicate->state)->toBe($outcome);
    expect($duplicate->ownerToken)->toBeNull();
})->with(['accepted', 'rejected', 'error', 'unknown']);

it('does not reclaim processing requests or expired reservation handles', function(): void {
    $attempt = admissionTestAttempt();
    $reserved = $this->store->admit($attempt, '192.0.2.1', 1000);

    expect($this->store->claim(1, $attempt->requestId, $reserved->ownerToken, 2593000))->toBeFalse();
    expect($this->store->claim(1, $attempt->requestId, $reserved->ownerToken, 1001))->toBeTrue();

    $duplicate = $this->store->admit($attempt, '192.0.2.1', 1002);

    expect($duplicate->state)->toBe('processing');
    expect($duplicate->created)->toBeFalse();
    expect($duplicate->ownerToken)->toBeNull();
});

it('rolls back a denied admission without partial counts or a request row', function(): void {
    $store = admissionTestStore($this->db, $this->tables, 1);
    $store->admit(admissionTestAttempt(), '192.0.2.1', 1000);
    $other = admissionTestAttempt(['requestId' => 'ffffffff-ffff-4fff-8fff-ffffffffffff']);

    expect(fn() => $store->admit($other, '192.0.2.1', 1001))->toThrow(ContractViolation::class, 'SUBMISSION_RATE_LIMITED');
    
    expect($this->db->scalar("SELECT SUM(attempts) FROM `{$this->tables->limits}`"))->toBe('3');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->requests}`"))->toBe('1');

    expect($store->admit($other, '192.0.2.1', 1200)->created)->toBeTrue();
});

it('enforces the form limit across different peers', function(): void {
    $store = admissionTestStore($this->db, $this->tables, 10, 1);
    $store->admit(admissionTestAttempt(), '192.0.2.1', 1000);

    expect(fn() => $store->admit(admissionTestAttempt(['requestId' => 'ffffffff-ffff-4fff-8fff-ffffffffffff']), '192.0.2.2', 1001))->toThrow(ContractViolation::class, 'SUBMISSION_RATE_LIMITED');
    expect($this->db->scalar("SELECT SUM(attempts) FROM `{$this->tables->limits}`"))->toBe('3');
});

it('enforces the site limit across different forms and peers', function(): void {
    $store = admissionTestStore($this->db, $this->tables, 10, 100, 1);
    $store->admit(admissionTestAttempt(), '192.0.2.1', 1000);

    $other = admissionTestAttempt([
        'requestId' => 'ffffffff-ffff-4fff-8fff-ffffffffffff',
        'context' => contextTestPlacement(contextTestForm(['id' => 'ffffffff-ffff-4fff-8fff-ffffffffffff']))
    ]);

    expect(fn() => $store->admit($other, '192.0.2.2', 1001))->toThrow(ContractViolation::class, 'SUBMISSION_RATE_LIMITED');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->requests}`"))->toBe('1');
});

it('counts duplicate requests without granting another delivery claim', function(): void {
    $store = admissionTestStore($this->db, $this->tables, 1);
    $store->admit(admissionTestAttempt(), '192.0.2.1', 1000);

    expect(fn() => $store->admit(admissionTestAttempt(), '192.0.2.1', 1001))->toThrow(ContractViolation::class, 'SUBMISSION_RATE_LIMITED');
});

it('verifies the schema before writing and does not repair a missing unique identity', function(): void {
    SubmissionSchema::install($this->db, $this->tables);

    $this->db->run("ALTER TABLE `{$this->tables->requests}` DROP PRIMARY KEY");

    expect(fn() => $this->store->admit(admissionTestAttempt(), '192.0.2.1', 1000))->toThrow(RuntimeException::class, 'SUBMISSION_SCHEMA_INDEX_INVALID');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->limits}`"))->toBe('0');
});

it('serializes competing database admissions', function(bool $duplicate): void {
    $policy = new SubmissionRatePolicy(str_repeat('k', 32), $duplicate ? 10 : 1);
    $buckets = $policy->buckets(contextTestPlacement(), '192.0.2.1', 1000);

    foreach ($buckets as $bucket) {
        $this->db->run($this->db->sql("INSERT INTO `{$this->tables->limits}` (bucket,window_start,attempts,expires_at) VALUES (%s,%d,0,%d)", $bucket['key'], $bucket['start'], $bucket['expires']));
    }

    $workers = [];

    try {
        $this->db->atomic(function() use(&$workers, $buckets, $duplicate): void {
            $this->db->rows($this->db->sql("SELECT attempts FROM `{$this->tables->limits}` WHERE bucket=%s AND window_start=%d FOR UPDATE", $buckets[0]['key'], 900));

            $ids = ['eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', $duplicate ? 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee' : 'ffffffff-ffff-4fff-8fff-ffffffffffff'];

            foreach ($ids as $request) {
                $workers[] = admissionStartWorker([
                    'prefix' => $this->tables->prefix,
                    'definition' => contextTestForm()->definitionJson,
                    'request' => $request,
                    'peer_limit' => $duplicate ? 10 : 1
                ]);
            }

            foreach ($workers as $worker) {
                fwrite($worker['pipes'][0], "GO\n");
                fflush($worker['pipes'][0]);
            }

            foreach ($workers as $worker) {
                expect(admissionWorkerLine($worker['pipes'][1]))->toBe('ATTEMPTING');
            }
        });

        $results = [];

        foreach ($workers as $worker) {
            $results[] = json_decode(admissionWorkerLine($worker['pipes'][1]), true, 16, JSON_THROW_ON_ERROR)['result'];
        }

        expect($results)->toEqualCanonicalizing($duplicate ? ['new', 'duplicate'] : ['new', 'SUBMISSION_RATE_LIMITED']);
        
        expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->requests}`"))->toBe('1');
        expect($this->db->scalar("SELECT SUM(attempts) FROM `{$this->tables->limits}`"))->toBe($duplicate ? '6' : '3');
    } finally {
        foreach ($workers as $worker) {
            admissionStopWorker($worker);
        }
    }
})->with([true, false]);

it('grants only one processing claim to competing owner calls', function(): void {
    $attempt = admissionTestAttempt();
    $reserved = $this->store->admit($attempt, '192.0.2.1', 1000);
    $workers = [];

    try {
        $this->db->atomic(function() use(&$workers, $attempt, $reserved): void {
            $this->db->rows($this->db->sql("SELECT state FROM `{$this->tables->requests}` WHERE site_id=1 AND request_id=%s FOR UPDATE", $attempt->requestId));

            for ($i = 0; $i < 2; $i++) {
                $workers[] = admissionStartWorker([
                    'prefix' => $this->tables->prefix,
                    'definition' => contextTestForm()->definitionJson,
                    'request' => $attempt->requestId,
                    'peer_limit' => 10,
                    'action' => 'claim',
                    'owner' => $reserved->ownerToken
                ]);
            }

            foreach ($workers as $worker) {
                fwrite($worker['pipes'][0], "GO\n");
                fflush($worker['pipes'][0]);
            }

            foreach ($workers as $worker) {
                expect(admissionWorkerLine($worker['pipes'][1]))->toBe('ATTEMPTING');
            }
        });

        $results = [];

        foreach ($workers as $worker) {
            $results[] = json_decode(admissionWorkerLine($worker['pipes'][1]), true, 16, JSON_THROW_ON_ERROR)['result'];
        }

        expect($results)->toEqualCanonicalizing(['claimed', 'not_claimed']);

        expect($this->db->scalar("SELECT state FROM `{$this->tables->requests}`"))->toBe('processing');
    } finally {
        foreach ($workers as $worker) {
            admissionStopWorker($worker);
        }
    }
});