<?php

declare(strict_types=1);

namespace FileMakerForms\Sync\DTOs;

defined('ABSPATH') || exit;

final class FormSyncResult
{
    public function __construct(public int $added, public int $updated, public int $deleted, public int $unchanged) {}

    public function total(): int
    {
        return $this->added + $this->updated + $this->unchanged;
    }

    public function summary(): string
    {
        return "Synchronization completed: {$this->added} added, {$this->updated} updated, {$this->deleted} deleted, {$this->unchanged} unchanged.";
    }
}