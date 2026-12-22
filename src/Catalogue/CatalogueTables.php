<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use InvalidArgumentException;

defined('ABSPATH') || exit;

final class CatalogueTables
{
    public string $sources;
    public string $forms;
    public string $legacyMap;
    public string $legacy;

    public function __construct(public string $prefix)
    {
        if (preg_match('/^[A-Za-z0-9_]{1,36}$/D', $prefix) !== 1) {
            throw new InvalidArgumentException('Unsupported database table prefix.');
        }

        $this->sources = "{$prefix}fm_form_sources";
        $this->forms = "{$prefix}fm_form_definitions";
        $this->legacyMap = "{$prefix}fm_form_legacy_map";
        $this->legacy = "{$prefix}fm_forms";
    }
}