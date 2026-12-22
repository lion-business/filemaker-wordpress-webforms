<?php

namespace FileMakerForms\Sync\Contracts;

defined('ABSPATH') || exit;

interface FormStoreContract
{
    public function beginTransaction(): void;
    public function upsert(array $form): string;
    public function deleteExceptFileMakerIds(array $fileMakerIds): int;
    public function commitTransaction(): void;
    public function rollbackTransaction(): void;
}