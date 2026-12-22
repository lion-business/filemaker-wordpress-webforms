<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use FileMakerForms\Contracts\ContractViolation;

defined('ABSPATH') || exit;

/** @phpstan-import-type Result from DataApiConnectionProbe */
final class ConnectionProbe
{
    public function __construct(
        private readonly ConnectionStore $store, 
        private readonly ?DataApiConnectionProbe $dataApi = null, 
        private readonly ?ODataDiscovery $odata = null, 
        private readonly ?OdbcDiscovery $odbc = null
    ) 
    {}

    /** @return Result */
    public function test(int $siteId, string $connectionId, int $revision, string $database): array 
    {
        $connection = $this->store->find($siteId, $connectionId);

        if ($connection === null) {
            throw new ContractViolation('CONNECTION_UNAVAILABLE');
        }

        if ($connection['revision'] !== $revision) {
            throw new ContractViolation('CONNECTION_CHANGED');
        }

        if (!$connection['enabled'] || !$connection['has_credentials']) {
            throw new ContractViolation('CONNECTION_UNAVAILABLE');
        }

        if ($connection['connector'] === 'data_api') {
            $probe = $this->dataApi ?? new DataApiConnectionProbe($this->store, new DataApiTransport());

            return $probe->test($siteId, $connectionId, $revision, $database);
        }

        if ($connection['connector'] === 'odbc') {
            ($this->odbc ?? new OdbcDiscovery($this->store))->tables($siteId, $connectionId, $revision, $database);

            return ['id' => $connectionId, 'revision' => $revision, 'authenticated' => true, 'logout_confirmed' => true];
        }

        $discovery = $this->odata ?? new ODataDiscovery($this->store, new ODataClient(new DataApiTransport(protocol: 'odata')));
        $discovery->tables($siteId, $connectionId, $revision, $database);

        return ['id' => $connectionId, 'revision' => $revision, 'authenticated' => true, 'logout_confirmed' => true];
    }
}