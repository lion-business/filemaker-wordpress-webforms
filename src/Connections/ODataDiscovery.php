<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use stdClass;

defined('ABSPATH') || exit;

final class ODataDiscovery
{
    public function __construct(private readonly ConnectionStore $store, private readonly ODataClient $client) 
    {}

    /** @return list<string> */
    public function files(int $siteId, string $connectionId, int $revision): array 
    {
        $connection = $this->store->runtime($siteId, $connectionId, $revision, 'odata');
        $names = $this->client->files($connectionId, $connection['base_url'], $connection['username'], $connection['password']);

        // Do not publish discovery results from an obsolete connection revision.
        $this->store->runtime($siteId, $connectionId, $revision, 'odata');

        return $names;
    }

    /** @return list<string> */
    public function tables(int $siteId, string $connectionId, int $revision, string $database): array 
    {
        $connection = $this->store->runtime($siteId, $connectionId, $revision, 'odata');
        $names = $this->client->tables($connectionId, $connection['base_url'], $connection['username'], $connection['password'], $database);

        $this->store->runtime($siteId, $connectionId, $revision, 'odata');

        return $names;
    }

    public function tableMetadata(int $siteId, string $connectionId, int $revision, string $database, string $table): stdClass 
    {
        $connection = $this->store->runtime($siteId, $connectionId, $revision, 'odata');
        $xml = $this->client->metadata($connectionId, $connection['base_url'], $connection['username'], $connection['password'], $database);
        $metadata = (new ODataMetadata())->normalize($xml, $table);

        $this->store->runtime($siteId, $connectionId, $revision, 'odata');

        return $metadata;
    }
}