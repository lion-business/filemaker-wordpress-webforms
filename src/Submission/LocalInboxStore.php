<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Contracts\ContractViolation;
use InvalidArgumentException;
use RuntimeException;

defined('ABSPATH') || exit;

final class LocalInboxStore
{
    public function __construct(private readonly CatalogueConnection $db, private readonly SubmissionTables $tables) 
    {}

    /**
     * true => new committed entry
     * false => identical existing entry
     */
    public function save(LocalInboxEntry $entry): bool
    {
        LocalInboxSchema::verify($this->db, $this->tables);
        $table = LocalInboxSchema::table($this->tables);

        return $this->db->atomic(function () use ($entry, $table): bool {
            $inserted = $this->db->run($this->db->sql("INSERT INTO `{$table}` (site_id,request_id,binding_digest,payload_json, state,received_at,expires_at,purge_after) 
                VALUES (%d,%s,%s,%s,'stored',%d,%d,0) ON DUPLICATE KEY UPDATE request_id=request_id", 
                $entry->siteId, $entry->requestId, $entry->bindingDigest, $entry->payloadJson, $entry->receivedAt, $entry->expiresAt));

            $rows = $this->db->rows($this->db->sql("SELECT binding_digest,state,expires_at FROM `{$table}` WHERE site_id=%d AND request_id=%s FOR UPDATE", $entry->siteId, $entry->requestId));

            if (count($rows) !== 1) {
                throw new RuntimeException('INBOX_WRITE_UNCONFIRMED');
            }

            $row = $rows[0];

            if ($row['state'] === 'erased') {
                throw new ContractViolation('INBOX_REQUEST_ERASED');
            }

            if ($row['state'] !== 'stored') {
                throw new RuntimeException('INBOX_ENTRY_STATE_INVALID');
            }

            if ((int) $row['expires_at'] !== 0 && (int) $row['expires_at'] <= $entry->receivedAt) {
                throw new ContractViolation('INBOX_ENTRY_EXPIRED');
            }

            if (!hash_equals((string) $row['binding_digest'], $entry->bindingDigest)) {
                throw new ContractViolation('INBOX_REQUEST_CONFLICT');
            }

            return $inserted === 1;
        });
    }

    public function erase(int $siteId, string $requestId, int $now): bool 
    {
        LocalInboxPolicy::assertClock($now);

        if ($siteId < 1 || !CanonicalFormRecord::isUuid($requestId)) {
            throw new InvalidArgumentException('Invalid trusted inbox entry identity.');
        }

        LocalInboxSchema::verify($this->db, $this->tables);
        $table = LocalInboxSchema::table($this->tables);

        return $this->db->atomic(fn(): bool => $this->db->run($this->db->sql("UPDATE `{$table}` SET payload_json='',binding_digest='', state='erased',expires_at=0,purge_after=%d WHERE site_id=%d AND request_id=%s AND state='stored'",
            $now + LocalInboxPolicy::DEDUPLICATION_SECONDS, $siteId, $requestId)) === 1);
    }

    /**
     * @return array{erased: int, purged: int}
     */
    public function cleanup(int $now, int $limit = 100): array
    {
        LocalInboxPolicy::assertClock($now);

        if ($limit < 1 || $limit > 500) {
            throw new InvalidArgumentException('Invalid trusted inbox cleanup limit.');
        }

        LocalInboxSchema::verify($this->db, $this->tables);
        $table = LocalInboxSchema::table($this->tables);

        return $this->db->atomic(function() use($table, $now, $limit): array {
            $rows = $this->db->rows($this->db->sql("SELECT site_id,request_id FROM `{$table}` WHERE state='stored' AND expires_at>0 AND expires_at<=%d ORDER BY expires_at,site_id,request_id LIMIT %d FOR UPDATE",
                $now, $limit));

            foreach ($rows as $row) {
                $changed = $this->db->run($this->db->sql("UPDATE `{$table}` SET payload_json='',binding_digest='', state='erased',expires_at=0,purge_after=%d  WHERE site_id=%d AND request_id=%s AND state='stored'",
                    $now + LocalInboxPolicy::DEDUPLICATION_SECONDS, (int) $row['site_id'], (string) $row['request_id']));

                if ($changed !== 1) {
                    throw new RuntimeException('INBOX_ERASURE_UNCONFIRMED');
                }
            }

            $purged = $this->db->run($this->db->sql("DELETE FROM `{$table}` WHERE state='erased' AND purge_after<=%d ORDER BY purge_after,site_id,request_id LIMIT %d", $now, $limit));

            if (!is_int($purged)) {
                throw new RuntimeException('INBOX_CLEANUP_UNCONFIRMED');
            }

            return ['erased' => count($rows), 'purged' => $purged];
        });
    }
}