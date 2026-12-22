<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Connections\DataApiScriptRunner;
use FileMakerForms\Connections\DataApiSession;
use FileMakerForms\Connections\DataApiTransport;
use FileMakerForms\Connections\ODataClient;
use FileMakerForms\Contracts\ContractViolation;

defined('ABSPATH') || exit;

final class ScriptCatalogueFetcher
{
    public function __construct(private readonly ConnectionStore $connections, private readonly ?DataApiTransport $dataApi = null, private readonly ?ODataClient $odata = null) 
    {}

    public function fetch(int $siteId, ScriptSourceDefinition $definition, int $revision): string 
    {
        $connection = $this->connections->find($siteId, $definition->connectionId);

        if ($connection === null) {
            throw new ContractViolation('CONNECTION_UNAVAILABLE');
        }

        if ($connection['revision'] !== $revision) {
            throw new ContractViolation('CONNECTION_CHANGED');
        }

        if (!$connection['enabled'] || !$connection['has_credentials']) {
            throw new ContractViolation('CONNECTION_UNAVAILABLE');
        }

        $definition->assertForConnector($connection['connector']);

        if ($connection['connector'] === 'data_api') {
            $session = new DataApiSession($this->connections, $this->dataApi ?? new DataApiTransport(), $siteId, $definition->connectionId, $revision, $definition->database);
            $result = (new DataApiScriptRunner())->fetch($session, $definition->layout, $definition->script, $definition->parameter);

        } else {
            $credentials = $this->connections->runtime($siteId, $definition->connectionId, $revision, 'odata');
            $client = $this->odata ?? new ODataClient(new DataApiTransport(protocol: 'odata'));
            $result = $client->script($definition->connectionId, $credentials['base_url'], $credentials['username'], $credentials['password'], $definition->database, $definition->script, $definition->parameter);
        }

        $this->connections->runtime($siteId, $definition->connectionId, $revision, $connection['connector']);

        return $result;
    }
}