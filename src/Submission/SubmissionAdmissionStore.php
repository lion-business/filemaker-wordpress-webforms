<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Contracts\ContractViolation;
use InvalidArgumentException;
use RuntimeException;

defined('ABSPATH') || exit;

final class SubmissionAdmissionStore
{
    private const RETENTION = 2592000;
    private const STATES = ['reserved', 'processing', 'accepted', 'rejected', 'error', 'unknown'];

    public function __construct(private CatalogueConnection $db, private SubmissionTables $tables, private SubmissionRatePolicy $policy) 
    {}

    public function admit(SubmissionAttempt $attempt, string $directPeer, int $now): SubmissionReservation 
    {
        $buckets = $this->policy->buckets($attempt->context, $directPeer, $now);

        SubmissionSchema::verify($this->db, $this->tables);

        $owner = bin2hex(random_bytes(32));
        $result = $this->db->atomic(function() use($attempt, $buckets, $now, $owner): ?SubmissionReservation {
            $this->consumeBuckets($buckets);

            $requests = $this->tables->requests;
            $site = $attempt->context->siteId;
            $rows = $this->db->rows($this->db->sql("SELECT binding_digest,state,destination_id,destination_revision FROM `{$requests}` WHERE site_id=%d AND request_id=%s FOR UPDATE", $site, $attempt->requestId));

            if ($rows !== []) {
                $row = $rows[0];

                if (!hash_equals((string) $row['binding_digest'], $attempt->digest)) {
                    return null;
                }

                if (!in_array($row['state'], self::STATES, true)) {
                    throw new RuntimeException('SUBMISSION_REQUEST_STATE_INVALID');
                }

                return new SubmissionReservation(false, (string) $row['state'], null, (string) $row['destination_id'], (int) $row['destination_revision']);
            }

            $this->db->run($this->db->sql("INSERT INTO `{$requests}` (site_id,request_id,form_id,form_revision,binding_digest, owner_digest,destination_id,destination_revision, state,created_at,expires_at) VALUES (%d,%s,%s,%d,%s,%s,%s,%d,'reserved',%d,%d)",
                    $site, $attempt->requestId, $attempt->context->formId, $attempt->context->formRevision, $attempt->digest, hash('sha256', $owner), $attempt->destinationId, $attempt->destinationRevision,
                    $now, $now + self::RETENTION));

            return new SubmissionReservation(true, 'reserved', $owner, $attempt->destinationId, $attempt->destinationRevision);
        });

        if ($result === null) {
            throw new ContractViolation('SUBMISSION_REQUEST_CONFLICT');
        }

        return $result;
    }

    public function claim(int $siteId, string $requestId, string $ownerToken, int $now): bool 
    {
        $this->handle($siteId, $requestId, $ownerToken);

        if ($now < 1 || $now > 9007199254740991) {
            throw new InvalidArgumentException('Invalid trusted claim clock.');
        }

        SubmissionSchema::verify($this->db, $this->tables);

        return $this->db->atomic(fn(): bool => $this->db->run($this->db->sql("UPDATE `{$this->tables->requests}` SET state='processing' WHERE site_id=%d AND request_id=%s AND owner_digest=%s AND state='reserved' AND expires_at>%d",
            $siteId, $requestId, hash('sha256', $ownerToken), $now)) === 1);
    }

    public function finish(int $siteId, string $requestId, string $ownerToken, string $state): bool 
    {
        $this->handle($siteId, $requestId, $ownerToken);

        if (!in_array($state, ['accepted', 'rejected', 'error', 'unknown'], true)) {
            throw new InvalidArgumentException('Invalid terminal submission state.');
        }

        SubmissionSchema::verify($this->db, $this->tables);

        return $this->db->atomic(fn(): bool => $this->db->run($this->db->sql("UPDATE `{$this->tables->requests}` SET state=%s WHERE site_id=%d AND request_id=%s AND owner_digest=%s AND state='processing'",
            $state, $siteId, $requestId, hash('sha256', $ownerToken))) === 1);
    }

    public function receiptState(int $siteId, string $requestId, int $now): string 
    {
        if ($siteId < 1 || !CanonicalFormRecord::isUuid($requestId) || $now < 1 || $now > 9007199254740991) {
            throw new InvalidArgumentException('Invalid authenticated receipt lookup.');
        }

        SubmissionSchema::verify($this->db, $this->tables);

        $rows = $this->db->rows($this->db->sql("SELECT state FROM `{$this->tables->requests}` WHERE site_id=%d AND request_id=%s AND expires_at>%d", $siteId, $requestId, $now));

        if (count($rows) !== 1) {
            throw new ContractViolation('SUBMISSION_RECEIPT_UNAVAILABLE');
        }

        return match ($rows[0]['state']) {
            'reserved', 'processing' => 'pending',
            'accepted', 'rejected', 'error', 'unknown' => (string) $rows[0]['state'],
            default => throw new RuntimeException('SUBMISSION_REQUEST_STATE_INVALID')
        };
    }

    public function finishOutcome(int $siteId, string $requestId, string $ownerToken, SubmissionOutcome $outcome): bool 
    {
        $this->handle($siteId, $requestId, $ownerToken);
        SubmissionSchema::verify($this->db, $this->tables);

        return $this->db->atomic(fn(): bool => $this->db->run($this->db->sql("UPDATE `{$this->tables->requests}` SET state=%s,result_code=%s,confirmation=%s WHERE site_id=%d AND request_id=%s AND owner_digest=%s AND state='processing'",
            $outcome->state, $outcome->code, $outcome->confirmation, $siteId, $requestId, hash('sha256', $ownerToken))) === 1
        );
    }

    public function consumeEntry(int $siteId, string $directPeer, int $now): void 
    {
        $buckets = $this->policy->entryBuckets($siteId, $directPeer, $now);
        SubmissionSchema::verify($this->db, $this->tables);

        $this->db->atomic(function() use($buckets): void {
            $this->consumeBuckets($buckets);
        });
    }

    /** @param list<array{key: string, start: int, expires: int, limit: int}> $buckets */
    private function consumeBuckets(array $buckets): void
    {
        $limits = $this->tables->limits;

        foreach ($buckets as $bucket) {
            $this->db->run($this->db->sql("INSERT INTO `{$limits}` (bucket,window_start,attempts,expires_at) VALUES (%s,%d,0,%d) ON DUPLICATE KEY UPDATE bucket=bucket", $bucket['key'], $bucket['start'], $bucket['expires']));

            $count = $this->db->scalar($this->db->sql("SELECT attempts FROM `{$limits}` WHERE bucket=%s AND window_start=%d FOR UPDATE", $bucket['key'], $bucket['start']));

            if ($count === null) {
                throw new RuntimeException('SUBMISSION_COUNTER_MISSING');
            }

            if ((int) $count >= $bucket['limit']) {
                throw new ContractViolation('SUBMISSION_RATE_LIMITED');
            }

            $this->db->run($this->db->sql("UPDATE `{$limits}` SET attempts=attempts+1 WHERE bucket=%s AND window_start=%d", $bucket['key'], $bucket['start']));
        }
    }

    /** @return array{limits: int, requests: int} */
    public function cleanup(int $now, int $limit = 100): array
    {
        if ($now < 1 || $now > 9007199254740991 || $limit < 1 || $limit > 500) {
            throw new InvalidArgumentException('Invalid trusted cleanup bounds.');
        }

        SubmissionSchema::verify($this->db, $this->tables);
        SubmissionSchema::verifyCleanupIndex($this->db, $this->tables);

        return $this->db->atomic(function() use($now, $limit): array {
            $limits = $this->db->run($this->db->sql("DELETE FROM `{$this->tables->limits}` WHERE expires_at<=%d ORDER BY expires_at,bucket,window_start LIMIT %d", $now, $limit));

            if (!is_int($limits)) {
                throw new RuntimeException('SUBMISSION_CLEANUP_FAILED');
            }

            $requests = 0;

            // Unconfirmed or unresolved requests retain their deduplication record.
            foreach (['accepted', 'rejected', 'error'] as $state) {
                if ($requests >= $limit) {
                    break;
                }

                $deleted = $this->db->run($this->db->sql("DELETE FROM `{$this->tables->requests}` WHERE state=%s AND expires_at<=%d ORDER BY expires_at,site_id,request_id LIMIT %d", $state, $now, $limit - $requests));

                if (!is_int($deleted)) {
                    throw new RuntimeException('SUBMISSION_CLEANUP_FAILED');
                }

                $requests += $deleted;
            }

            return ['limits' => $limits, 'requests' => $requests];
        });
    }

    private function handle(int $siteId, string $requestId, string $ownerToken): void 
    {
        if ($siteId < 1 || !CanonicalFormRecord::isUuid($requestId) || preg_match('/^[a-f0-9]{64}$/D', $ownerToken) !== 1) {
            throw new InvalidArgumentException('Invalid private reservation handle.');
        }
    }
}