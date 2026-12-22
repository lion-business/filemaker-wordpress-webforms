<?php

namespace FileMakerForms\Sync;

use FileMakerForms\Sync\Contracts\FormStoreContract;
use FileMakerForms\Sync\DTOs\FormSyncResult;
use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

class FormCatalogPersister
{
    public function __construct(private FormStoreContract $store)
    {}

    public function persist(array $forms): FormSyncResult
    {
        $counts = [
            'added' => 0,
            'updated' => 0,
            'unchanged' => 0
        ];

        $this->store->beginTransaction();

        try {
            $fileMakerIds = [];

            foreach ($forms as $form) {
                $outcome = $this->store->upsert($form);

                if (!array_key_exists($outcome, $counts)) {
                    throw new RuntimeException('Invalid form persistence outcome.');
                }

                $counts[$outcome]++;
                $fileMakerIds[] = (int) $form['filemaker_id'];
            }

            $deleted = $fileMakerIds !== [] ? $this->store->deleteExceptFileMakerIds($fileMakerIds) : 0;

            $this->store->commitTransaction();

            return new FormSyncResult(
                added: $counts['added'],
                updated: $counts['updated'],
                deleted: $deleted,
                unchanged: $counts['unchanged']
            );
        } catch (Throwable $e) {
            $this->store->rollbackTransaction();

            throw $e;
        }
    }
}