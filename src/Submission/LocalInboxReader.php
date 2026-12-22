<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use DateTimeImmutable;
use DateTimeZone;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

defined('ABSPATH') || exit;

/**
 * @phpstan-type Summary array{
 *     request_id: string,
 *     state: string,
 *     received_at: int,
 *     expires_at: int,
 *     form_id: string,
 *     name: string
 * }
 * @phpstan-type Detail array{
 *     summary: Summary,
 *     revision: int,
 *     answers: list<array{label: string, value: string}>
 * }
 */
final class LocalInboxReader
{
    public const PAGE_SIZE = 25;

    public function __construct(private readonly CatalogueConnection $db, private readonly SubmissionTables $tables) 
    {}


    /** @return array{items: list<Summary>, more: bool} */
    public function listing(int $siteId, int $page, string $state, string $formId, string $from, string $to, int $now): array 
    {
        LocalInboxPolicy::assertClock($now);

        if ($siteId < 1 || $page < 1 || $page > 9999 || !in_array($state, ['stored', 'erased'], true) || ($formId !== '' && !CanonicalFormRecord::isUuid($formId))) {
            throw new InvalidArgumentException('INBOX_FILTER_INVALID');
        }

        $start = $this->day($from);
        $end = $this->day($to);

        if ($start !== null && $end !== null && $start > $end) {
            throw new InvalidArgumentException('INBOX_DATE_RANGE_INVALID');
        }

        LocalInboxSchema::verify($this->db, $this->tables);

        $table = LocalInboxSchema::table($this->tables);
        $where = $this->db->sql("site_id=%d AND state=%s AND (state='erased' OR expires_at=0 OR expires_at>%d)", $siteId, $state, $now);

        if ($formId !== '') {
            $where .= $this->db->sql(" AND JSON_UNQUOTE(JSON_EXTRACT(NULLIF(payload_json,''), '$.submission.form.id'))=%s", $formId);
        }

        if ($start !== null) {
            $where .= $this->db->sql(' AND received_at>=%d', $start);
        }

        if ($end !== null) {
            $where .= $this->db->sql(' AND received_at<%d', $end + 86400);
        }

        $rows = $this->db->rows($this->db->sql("SELECT request_id,state,received_at,expires_at,payload_json FROM `{$table}` WHERE {$where} ORDER BY received_at DESC,request_id DESC LIMIT %d OFFSET %d", 
            self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE));

        $more = count($rows) > self::PAGE_SIZE;
        $items = [];

        foreach (array_slice($rows, 0, self::PAGE_SIZE) as $row) {
            $items[] = $this->project($row)['summary'];
        }

        return ['items' => $items, 'more' => $more];
    }

    /** @return ?Detail */
    public function detail(int $siteId, string $requestId, int $now): ?array 
    {
        LocalInboxPolicy::assertClock($now);

        if ($siteId < 1 || !CanonicalFormRecord::isUuid($requestId)) {
            throw new InvalidArgumentException('INBOX_ENTRY_INVALID');
        }

        LocalInboxSchema::verify($this->db, $this->tables);

        $table = LocalInboxSchema::table($this->tables);
        $rows = $this->db->rows($this->db->sql("SELECT request_id,state,received_at,expires_at,payload_json FROM `{$table}` WHERE site_id=%d AND request_id=%s AND (state='erased' OR expires_at=0 OR expires_at>%d)",
            $siteId, $requestId, $now));

        return $rows === [] ? null : $this->project($rows[0]);
    }

    public function erase(int $siteId, string $requestId, int $now): bool 
    {
        return (new LocalInboxStore($this->db, $this->tables))->erase($siteId, $requestId, $now);
    }

    private function day(string $value): ?int
    {
        if ($value === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('INBOX_DATE_INVALID');
        }

        return $date->getTimestamp();
    }

    /**
     * @param array<string, mixed> $row
     * @return Detail
     */
    private function project(array $row): array
    {
        $summary = [
            'request_id' => (string) $row['request_id'],
            'state' => (string) $row['state'],
            'received_at' => (int) $row['received_at'],
            'expires_at' => (int) $row['expires_at'],
            'form_id' => '',
            'name' => ''
        ];

        if ($summary['state'] === 'erased') {
            return ['summary' => $summary, 'revision' => 0, 'answers' => []];
        }

        $json = (string) $row['payload_json'];

        if ($summary['state'] !== 'stored' || strlen($json) > LocalInboxEntry::MAX_PAYLOAD_BYTES) {
            throw new RuntimeException('INBOX_SNAPSHOT_INVALID');
        }

        $snapshot = json_decode($json, false, 64, JSON_THROW_ON_ERROR);

        if (!$snapshot instanceof stdClass || ($snapshot->kind ?? null) !== 'fm_forms.local_entry' || ($snapshot->schema_version ?? null) !== 1 || !(($snapshot->definition ?? null) instanceof stdClass)
            || !(($snapshot->submission ?? null) instanceof stdClass)) {
            throw new RuntimeException('INBOX_SNAPSHOT_INVALID');
        }

        $definition = $snapshot->definition;
        $submission = $snapshot->submission;

        if (!(($submission->form ?? null) instanceof stdClass) || !(($submission->values ?? null) instanceof stdClass) || !is_string($submission->form->id ?? null) || !CanonicalFormRecord::isUuid($submission->form->id)
            || ($submission->request_id ?? null) !== $summary['request_id'] || !is_int($submission->form->revision ?? null) || !is_string($definition->default_locale ?? null) || !(($definition->name ?? null) instanceof stdClass)
            || !is_array($definition->fields ?? null)) {
            throw new RuntimeException('INBOX_SNAPSHOT_INVALID');
        }

        $locale = is_string($submission->locale ?? null) ? $submission->locale : $definition->default_locale;
        $summary['name'] = $this->label($definition->name, $locale, $definition->default_locale);
        $summary['form_id'] = $submission->form->id;
        $answers = [];

        foreach ($definition->fields as $field) {
            if (!$field instanceof stdClass || !is_string($field->key ?? null) || !(($field->label ?? null) instanceof stdClass)) {
                throw new RuntimeException('INBOX_SNAPSHOT_INVALID');
            }

            if (property_exists($submission->values, $field->key)) {
                $value = $submission->values->{$field->key};
                $answers[] = [
                    'label' => $this->label($field->label, $locale, $definition->default_locale),
                    'value' => is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                ];
            }
        }

        return ['summary' => $summary, 'revision' => $submission->form->revision, 'answers' => $answers];
    }

    private function label(stdClass $labels, string $locale, string $fallback): string 
    {
        $value = $labels->{$locale} ?? $labels->{$fallback} ?? null;

        if (!is_string($value)) {
            throw new RuntimeException('INBOX_SNAPSHOT_INVALID');
        }

        return $value;
    }
}