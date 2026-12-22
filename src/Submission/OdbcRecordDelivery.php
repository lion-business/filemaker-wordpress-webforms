<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Connections\OdbcSettings;
use FileMakerForms\Connections\OdbcSql;
use FileMakerForms\Connections\OdbcTransport;
use FileMakerForms\Contracts\CanonicalStructureValidator;
use Throwable;

defined('ABSPATH') || exit;

/** @phpstan-import-type Result from DataApiRecordDelivery */
final class OdbcRecordDelivery
{
    public function __construct(private readonly ConnectionStore $connections, private readonly ?OdbcTransport $transport = null)
    {}

    /** @return Result */
    public function send(int $site, DataApiFormTarget $target, int $revision, string $envelope): array 
    {
        $started = false;

        try {
            $target->assertForConnector('odbc');
            $submission = (new CanonicalStructureValidator())->validate($envelope, 'submission');
            $plan = (new OdbcSql())->insert($target->layout, $target->mapping, $submission->values);
            $connection = $this->connections->runtime($site, $target->connectionId, $revision, 'odbc');
            $settings = OdbcSettings::fromJson($connection['base_url']);
            $settings->assertDatabase($target->database);
            $affected = ($this->transport ?? new OdbcTransport())->insert($settings->dsn, $connection['username'], $connection['password'], $plan['sql'], $plan['parameters'], 
                static function() use(&$started): void {
                    $started = true;
                }
            );

            return ['status' => $affected === 1 ? 'delivered' : 'outcome_unknown', 'code' => $affected === 1 ? 'DELIVERY_CONFIRMED' : 'REMOTE_ROWCOUNT_UNCONFIRMED', 'record_id' => ''];

        } catch (Throwable) {
            return ['status' => $started ? 'outcome_unknown' : 'not_sent', 'code' => $started ? 'REMOTE_OUTCOME_UNKNOWN' : 'DELIVERY_NOT_STARTED', 'record_id' => ''];
        }
    }
}