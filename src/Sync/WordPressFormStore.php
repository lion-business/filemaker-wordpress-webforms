<?php

namespace FileMakerForms\Sync;

use FileMakerForms\Forms\FormRepository;
use FileMakerForms\Sync\Contracts\FormStoreContract;

defined('ABSPATH') || exit;

class WordPressFormStore implements FormStoreContract
{
    public function __construct(private ?FormRepository $repository = null) 
    {
        $this->repository ??= new FormRepository();
    }

    public function beginTransaction(): void
    {
        $this->repository->beginTransaction();
    }

    public function upsert(array $form): string
    {
        return $this->repository->upsert($form);
    }

    public function deleteExceptFileMakerIds(array $fileMakerIds): int 
    {
        return $this->repository->deleteExceptFileMakerIds($fileMakerIds);
    }

    public function commitTransaction(): void
    {
        $this->repository->commitTransaction();
    }

    public function rollbackTransaction(): void
    {
        $this->repository->rollbackTransaction();
    }
}