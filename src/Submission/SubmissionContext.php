<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use InvalidArgumentException;

defined('ABSPATH') || exit;

final class SubmissionContext
{
    public string $definitionDigest;
    public string $fieldsDigest;
    public string $formId;
    public int $formRevision;

    /** @param array<array-key, mixed> $deployedKeys */
    public function __construct(public int $siteId, CanonicalFormRecord $form, public string $placementId, public int $pageId, public int $placementRevision, array $deployedKeys) {
        if ($siteId < 1 || $pageId < 1 || $placementRevision < 1 || !CanonicalFormRecord::isUuid($placementId) || !array_is_list($deployedKeys) || count($deployedKeys) > 200) {
            throw new InvalidArgumentException('Invalid trusted submission context.');
        }

        $seen = [];

        foreach ($deployedKeys as $key) {
            if (!is_string($key) || !PublicSubmissionParser::validKey($key) || isset($seen[$key])) {
                throw new InvalidArgumentException('Invalid deployed field keys.');
            }

            $seen[$key] = true;
        }

        $this->formId = $form->id;
        $this->formRevision = $form->revision;
        $this->definitionDigest = hash('sha256', $form->definitionJson);
        $this->fieldsDigest = hash('sha256', json_encode($deployedKeys, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, int|string> */
    public function claims(): array
    {
        return [
            'site' => $this->siteId,
            'form' => $this->formId,
            'revision' => $this->formRevision,
            'definition' => $this->definitionDigest,
            'placement' => $this->placementId,
            'page' => $this->pageId,
            'placement_revision' => $this->placementRevision,
            'fields' => $this->fieldsDigest
        ];
    }
}