<?php

namespace FileMakerForms\Sync\Contracts;

defined('ABSPATH') || exit;

interface FormCatalogSourceContract
{
    public function fetch(): array;
}