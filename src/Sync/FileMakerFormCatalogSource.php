<?php

namespace FileMakerForms\Sync;

use FileMakerForms\FileMaker\Client;
use FileMakerForms\Sync\Contracts\FormCatalogSourceContract;

defined('ABSPATH') || exit;

class FileMakerFormCatalogSource implements FormCatalogSourceContract
{
    public function __construct(private ?Client $client = null) 
    {
        $this->client ??= new Client();
    }

    public function fetch(): array
    {
        return $this->client->syncForms();
    }
}