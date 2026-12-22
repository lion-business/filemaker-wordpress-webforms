<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use FileMakerForms\Contracts\ContractViolation;
use stdClass;

defined('ABSPATH') || exit;

final class ConnectionDiscovery
{
    public function __construct(
        private readonly ConnectionStore $store, 
        private readonly ?DataApiDiscovery $dataApi = null, 
        private readonly ?ODataDiscovery $odata = null, 
        private readonly ?OdbcDiscovery $odbc = null
    ) 
    {}

    /** @return list<string> */
    public function files(int $site, string $id, int $revision): array
    {
        return match ($this->connector($site, $id, $revision)) {
            'odbc' => $this->odbc()->files($site, $id, $revision),
            'odata' => $this->odata()->files($site, $id, $revision),
            default => $this->api()->files($site, $id, $revision)
        };
    }

    /** @return list<string> Layouts for Data API; tables for OData. */
    public function layouts(int $site, string $id, int $revision, string $database): array 
    {
        if ($this->connector($site, $id, $revision) === 'odbc') {
            return $this->odbc()->tables($site, $id, $revision, $database);
        }

        if ($this->connector($site, $id, $revision) === 'data_api') {
            return $this->api()->layouts($site, $id, $revision, $database);
        }

        return array_values(array_filter($this->odata()->tables($site, $id, $revision, $database), static fn(string $name): bool => !str_starts_with(strtolower($name), 'filemaker_')
            && strtolower($name) !== 'script' && !str_starts_with(strtolower($name), 'script.') && !str_starts_with($name, '$')));
    }

    public function layoutMetadata(int $site, string $id, int $revision, string $database, string $resource): stdClass 
    {
        if ($this->connector($site, $id, $revision) === 'odbc') {
            return $this->odbc()->tableMetadata($site, $id, $revision, $database, $resource);
        }

        return $this->connector($site, $id, $revision) === 'odata' ? $this->odata()->tableMetadata($site, $id, $revision, $database, $resource) 
        : $this->api()->layoutMetadata($site, $id, $revision, $database, $resource);
    }

    /** @return list<string> */
    public function scripts(int $site, string $id, int $revision, string $database): array 
    {
        return $this->connector($site, $id, $revision) === 'data_api' ? $this->api()->scripts($site, $id, $revision, $database) : [];
    }

    private function odbc(): OdbcDiscovery
    {
        return $this->odbc ?? new OdbcDiscovery($this->store);
    }

    private function connector(int $site, string $id, int $revision): string
    {
        $connection = $this->store->find($site, $id);

        if ($connection === null || !$connection['enabled'] || !$connection['has_credentials']) {
            throw new ContractViolation('CONNECTION_UNAVAILABLE');
        }

        if ($connection['revision'] !== $revision) {
            throw new ContractViolation('CONNECTION_CHANGED');
        }

        return $connection['connector'];
    }

    private function api(): DataApiDiscovery
    {
        return $this->dataApi ?? new DataApiDiscovery($this->store, new DataApiTransport());
    }

    private function odata(): ODataDiscovery
    {
        return $this->odata ?? new ODataDiscovery($this->store, new ODataClient(new DataApiTransport(protocol: 'odata')));
    }
}