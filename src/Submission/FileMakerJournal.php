<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Contracts\ContractViolation;
use RuntimeException;

defined('ABSPATH') || exit;

/** @phpstan-import-type Result from DataApiRecordDelivery */
final class FileMakerJournal
{
    public const ANSWER_SECONDS = 604800;
    public const METADATA_SECONDS = 7776000;
    public const STATES = ['pending', 'sending', 'delivered', 'not_sent', 'rejected', 'script_issue', 'outcome_unknown'];

    public function __construct(private readonly CatalogueConnection $db, private readonly CatalogueTables $tables, private readonly string $secret) 
    {}

    public function table(): string
    {
        return $this->tables->prefix.'fm_form_journal';
    }

    public function install(): void
    {
        $table = $this->table();

        $this->db->run("CREATE TABLE IF NOT EXISTS `{$table}` (site_id BIGINT UNSIGNED NOT NULL, request_id CHAR(36) NOT NULL, form_id CHAR(36) NOT NULL, form_name VARCHAR(255) NOT NULL,
            target_revision BIGINT UNSIGNED NOT NULL, connection_revision BIGINT UNSIGNED NOT NULL, binding_digest CHAR(64) NOT NULL, payload_json MEDIUMTEXT NOT NULL, state VARCHAR(24) NOT NULL,
            code VARCHAR(64) NOT NULL, record_id VARCHAR(64) NOT NULL, received_at BIGINT UNSIGNED NOT NULL, answer_expires_at BIGINT UNSIGNED NOT NULL, metadata_expires_at BIGINT UNSIGNED NOT NULL,
            attempts BIGINT UNSIGNED NOT NULL, attempt_history MEDIUMTEXT NOT NULL, PRIMARY KEY (site_id,request_id), KEY retention (metadata_expires_at), KEY listing (site_id,received_at,request_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    }

    /**
     * Returns true only for a newly committed receipt.
     *
     * @param array<string, string> $labels
     */
    public function receive(int $siteId, string $requestId, CanonicalFormRecord $form, string $name, string $envelope, array $labels, int $targetRevision, int $connectionRevision, int $now): bool 
    {
        $this->identity($siteId, $requestId);
        LocalInboxPolicy::assertClock($now);

        $payload = json_encode(['envelope' => $envelope, 'labels' => (object) $labels], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (strlen($payload) > 2097152) {
            throw new ContractViolation('JOURNAL_PAYLOAD_TOO_LARGE');
        }

        $binding = hash_hmac('sha256', "{$form->id}\n{$targetRevision}\n{$connectionRevision}\n{$envelope}", $this->secret);
        $table = $this->table();

        return $this->db->atomic(function() use($table, $siteId, $requestId, $form, $name, $payload, $binding, $targetRevision, $connectionRevision, $now): bool {
            $inserted = $this->db->run($this->db->sql("INSERT INTO `{$table}` (site_id,request_id,form_id,form_name,target_revision,connection_revision,binding_digest,payload_json,state,code,
                record_id,received_at,answer_expires_at,metadata_expires_at,attempts,attempt_history) VALUES (%d,%s,%s,%s,%d,%d,%s,%s,'pending','RECEIVED','', %d,%d,%d,0,'[]') ON DUPLICATE KEY UPDATE request_id=request_id",
                $siteId, $requestId, $form->id, $name, $targetRevision, $connectionRevision, $binding, $payload, $now, $now + self::ANSWER_SECONDS, $now + self::METADATA_SECONDS));

            $rows = $this->db->rows($this->db->sql("SELECT binding_digest FROM `{$table}` WHERE site_id=%d AND request_id=%s FOR UPDATE", $siteId, $requestId));

            if (count($rows) !== 1 || !hash_equals((string) $rows[0]['binding_digest'], $binding)) {
                throw new ContractViolation('JOURNAL_REQUEST_CONFLICT');
            }

            return $inserted === 1;
        });
    }

    /** @return array<string, mixed>|null */
    public function find(int $siteId, string $requestId): ?array
    {
        $this->identity($siteId, $requestId);
        $table = $this->table();
        $rows = $this->db->rows($this->db->sql("SELECT * FROM `{$table}` WHERE site_id=%d AND request_id=%s", $siteId, $requestId));

        return $rows[0] ?? null;
    }

        /** @return list<array<string, mixed>> */
    public function listing(int $siteId, int $page, int $now, string $formId = '', string $state = '', int $since = 0): array 
    {
        if ($siteId < 1 || $page < 1 || $page > 9999 || ($formId !== '' && !CanonicalFormRecord::isUuid($formId)) || ($state !== '' && !in_array($state, self::STATES, true)) || $since < 0 || $since > $now) {
            throw new ContractViolation('JOURNAL_QUERY_INVALID');
        }

        $table = $this->table();
        $where = 'site_id=%d AND metadata_expires_at>%d AND received_at>=%d';
        $values = [$siteId, $now, $since];

        if ($formId !== '') {
            $where .= ' AND form_id=%s';
            $values[] = $formId;
        }

        if ($state !== '') {
            $where .= ' AND state=%s';
            $values[] = $state;
        }

        $values[] = ($page - 1) * 25;

        return $this->db->rows($this->db->sql("SELECT request_id,form_id,form_name,state,code,record_id,received_at,answer_expires_at,attempts FROM `{$table}` WHERE {$where} 
            ORDER BY received_at DESC,request_id DESC LIMIT 26 OFFSET %d", ...$values));
    }

    /** @return list<array<string, mixed>> */
    public function forms(int $siteId, int $now): array
    {
        if ($siteId < 1) {
            throw new ContractViolation('JOURNAL_QUERY_INVALID');
        }

        LocalInboxPolicy::assertClock($now);
        $table = $this->table();

        return $this->db->rows($this->db->sql(
            "SELECT form_id, MAX(form_name) AS form_name
             FROM `{$table}`
             WHERE site_id=%d AND metadata_expires_at>%d
             GROUP BY form_id
             ORDER BY form_name,form_id",
            $siteId,
            $now
        ));
    }

    /** @return array<string, mixed> */
    public function claim(int $siteId, string $requestId, int $now): array
    {
        $this->identity($siteId, $requestId);
        $table = $this->table();

        return $this->db->atomic(function() use($siteId, $requestId, $now, $table): array {
            $rows = $this->db->rows($this->db->sql("SELECT * FROM `{$table}` WHERE site_id=%d AND request_id=%s FOR UPDATE", $siteId, $requestId));
            $row = $rows[0] ?? null;

            if ($row === null || !in_array($row['state'], ['pending', 'not_sent'], true) || (int) $row['answer_expires_at'] <= $now || $row['payload_json'] === '') {
                throw new ContractViolation('JOURNAL_RESEND_UNAVAILABLE');
            }

            $sequence = (int) $row['attempts'] + 1;

            $changed = $this->db->run($this->db->sql("UPDATE `{$table}` SET state='sending', attempt_history=JSON_ARRAY_APPEND(attempt_history,'$', JSON_OBJECT('number',%d,'at',%d, 'status','outcome_unknown',
                'code','ATTEMPT_INTERRUPTED', 'record_id','')), attempts=%d WHERE site_id=%d AND request_id=%s", $sequence, $now, $sequence, $siteId, $requestId));

            if ($changed !== 1) {
                throw new RuntimeException('JOURNAL_CLAIM_FAILED');
            }

            $row['attempts'] = $sequence;

            return $row;
        });
    }

    /** @param Result $result */
    public function finish(int $siteId, string $requestId, int $sequence, array $result, int $now): void 
    {
        $this->identity($siteId, $requestId);

        if (!in_array($result['status'], ['delivered', 'not_sent', 'rejected', 'script_issue', 'outcome_unknown'], true) || preg_match('/^[A-Z][A-Z0-9_]{0,63}$/D', $result['code']) !== 1
            || preg_match('/^(?:[0-9]{1,64})?$/D', $result['record_id']) !== 1) {
            throw new RuntimeException('JOURNAL_RESULT_INVALID');
        }

        $table = $this->table();
        $path = '$['.($sequence - 1).']';
        $changed = $this->db->run($this->db->sql("UPDATE `{$table}` SET state=%s,code=%s,record_id=%s,payload_json=CASE WHEN %s='delivered' OR answer_expires_at<=%d THEN '' ELSE payload_json END,
            attempt_history=JSON_SET(attempt_history,%s, JSON_OBJECT('number',%d,'at',%d,'status',%s,'code',%s,'record_id',%s)) WHERE site_id=%d AND request_id=%s AND state='sending' AND attempts=%d",
            $result['status'], $result['code'], $result['record_id'], $result['status'], $now, $path, $sequence, $now, $result['status'], $result['code'], $result['record_id'], $siteId, $requestId, $sequence));

        if ($changed !== 1) {
            throw new RuntimeException('JOURNAL_OUTCOME_UNCONFIRMED');
        }
    }

    public function cleanup(int $now): void
    {
        LocalInboxPolicy::assertClock($now);
        $table = $this->table();

        $this->db->run($this->db->sql("UPDATE `{$table}` SET payload_json='' WHERE payload_json<>'' AND answer_expires_at<=%d", $now));
        $this->db->run($this->db->sql("DELETE FROM `{$table}` WHERE metadata_expires_at<=%d", $now));
    }

    private function identity(int $siteId, string $requestId): void
    {
        if ($siteId < 1 || !CanonicalFormRecord::isUuid($requestId)) {
            throw new ContractViolation('JOURNAL_IDENTITY_INVALID');
        }
    }
}