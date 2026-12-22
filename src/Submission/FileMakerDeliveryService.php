<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Connections\DataApiTransport;
use FileMakerForms\Contracts\CanonicalStructureValidator;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Editor\WordPressEditorCatalogue;
use FileMakerForms\Connections\OdbcSettings;
use FileMakerForms\Support\SafeDiagnostics;
use stdClass;
use Throwable;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type Result from DataApiRecordDelivery
 * @phpstan-type Target array{
 *     revision: int,
 *     connection_revision: int,
 *     target: DataApiFormTarget
 * }
 */
final class FileMakerDeliveryService
{
    private readonly FileMakerJournal $journal;
    /** @var (Closure(int, DataApiFormTarget, int, string): Result)|null */
    private readonly ?Closure $sender;

    /** @param (Closure(int, DataApiFormTarget, int, string): Result)|null $sender */
    public function __construct(private readonly CatalogueConnection $db, private readonly CatalogueTables $tables, string $secret, ?Closure $sender = null) 
    {
        $this->journal = new FileMakerJournal($db, $tables, $secret);
        $this->sender = $sender;
    }

    /** @return Target */
    public function target(int $siteId, CanonicalFormRecord $form): array
    {
        $definition = (new LocalInboxEligibility())->validate($form);
        $saved = (new DataApiFormTargetStore($this->db, $this->tables))->find($siteId, $form->id);

        if ($saved === null) {
            throw new ContractViolation('TARGET_REQUIRED');
        }

        $keys = [];

        foreach ($definition->fields as $field) {
            $keys[] = $field->key;
        }

        $saved['target']->assertMatches($keys);
        $connection = (new ConnectionStore($this->db, $this->tables->prefix))->find($siteId, $saved['target']->connectionId);

        if ($connection === null || !in_array($connection['connector'], ['data_api', 'odata', 'odbc'], true) || !$connection['enabled'] || !$connection['has_credentials']) {
            throw new ContractViolation('TARGET_CONNECTION_CHANGED');
        }

        $saved['target']->assertForConnector($connection['connector']);

        if ($connection['connector'] === 'odbc') {
            OdbcSettings::fromJson($connection['base_url'])->assertDatabase($saved['target']->database);
        }

        return ['revision' => $saved['revision'], 'connection_revision' => $connection['revision'], 'target' => $saved['target']];
    }

    public function accept(int $siteId, CanonicalFormRecord $form, string $envelope, int $expectedTargetRevision, int $now): SubmissionOutcome 
    {
        $target = $this->target($siteId, $form);

        if ($target['revision'] !== $expectedTargetRevision) {
            throw new ContractViolation('TARGET_CHANGED');
        }

        $submission = (new CanonicalStructureValidator())->validate($envelope, 'submission');

        if ($submission->form->id !== $form->id || $submission->form->key !== $form->key || $submission->form->revision !== $form->revision) {
            throw new ContractViolation('JOURNAL_FORM_MISMATCH');
        }

        $definition = (new LocalInboxEligibility())->validate($form);
        $locale = $submission->locale;
        $fallback = $definition->default_locale;
        $name = $definition->name->{$locale} ?? $definition->name->{$fallback};
        $labels = [];

        foreach ($definition->fields as $field) {
            $labels[$field->key] = $field->label->{$locale} ?? $field->label->{$fallback};
        }

        $created = $this->journal->receive($siteId, $submission->request_id, $form, $name, $envelope, $labels, $target['revision'], $target['connection_revision'], $now);

        if ($created) {
            try {
                $this->attempt($siteId, $submission->request_id, $now);
            } catch (Throwable) {
                // Preserve the successful local receipt.
                (new SafeDiagnostics())->record('JOURNAL_DELIVERY_UNCONFIRMED');
            }
        }

        return SubmissionOutcome::fromEvidence('local_storage');
    }

    public function resend(int $siteId, string $requestId, int $now): void
    {
        $row = $this->journal->find($siteId, $requestId);

        if ($row === null || $row['state'] !== 'not_sent' || (int) $row['answer_expires_at'] <= $now || $row['payload_json'] === '') {
            throw new ContractViolation('JOURNAL_RESEND_UNAVAILABLE');
        }

        // A changed or unavailable original destination blocks resend.
        $this->originalTarget($siteId, $row);
        $this->attempt($siteId, $requestId, $now);
    }

    /** @param array<string, mixed> $row
     *  @return Target
     */
    private function originalTarget(int $siteId, array $row): array
    {
        $form = (new WordPressEditorCatalogue($this->db, $this->tables))->find((string) $row['form_id']);

        if ($form === null) {
            throw new ContractViolation('TARGET_FORM_CHANGED');
        }

        $target = $this->target($siteId, $form);

        if ($target['revision'] !== (int) $row['target_revision'] || $target['connection_revision'] !== (int) $row['connection_revision']) {
            throw new ContractViolation('TARGET_CHANGED');
        }

        return $target;
    }

    private function attempt(int $siteId, string $requestId, int $now): void
    {
        $row = $this->journal->claim($siteId, $requestId, $now);

        try {
            $target = $this->originalTarget($siteId, $row);
            $payload = json_decode((string) $row['payload_json'], false, 64, JSON_THROW_ON_ERROR);

            if (!$payload instanceof stdClass || !is_string($payload->envelope ?? null)) {
                throw new ContractViolation('JOURNAL_PAYLOAD_INVALID');
            }
        } catch (Throwable) {
            $this->journal->finish($siteId, $requestId, (int) $row['attempts'], ['status' => 'not_sent', 'code' => 'DELIVERY_PREPARATION_FAILED', 'record_id' => ''], $now);

            return;
        }

        try {
            $result = $this->sender !== null ? ($this->sender)($siteId, $target['target'], $target['connection_revision'], $payload->envelope) 
                : $this->send($siteId, $target['target'], $target['connection_revision'], $payload->envelope);
        } catch (Throwable) {
            $result = ['status' => 'outcome_unknown', 'code' => 'REMOTE_OUTCOME_UNKNOWN', 'record_id' => ''];
        }

        $this->journal->finish($siteId, $requestId, (int) $row['attempts'], $result, $now);
    }

    /** @return Result */
    private function send(int $siteId, DataApiFormTarget $target, int $connectionRevision, string $envelope): array 
    {
        $connections = new ConnectionStore($this->db, $this->tables->prefix);
        $connection = $connections->find($siteId, $target->connectionId);

        if (($connection['connector'] ?? null) === 'odbc') {
            return (new OdbcRecordDelivery($connections))->send($siteId, $target, $connectionRevision, $envelope);
        }

        if (in_array($target->mode, ['table', 'odata_script'], true)) {
            return (new ODataRecordDelivery($connections))->send($siteId, $target, $connectionRevision, $envelope);
        }

        return (new DataApiRecordDelivery($connections, new DataApiTransport()))->send($siteId, $target, $connectionRevision, $envelope);
    }
}