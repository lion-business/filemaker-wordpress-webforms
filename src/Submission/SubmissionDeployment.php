<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use InvalidArgumentException;

defined('ABSPATH') || exit;

final class SubmissionDeployment
{
    /** @param list<string> $deployedKeys */
    public function __construct(
        public CanonicalFormRecord $form,
        public SubmissionContext $context,
        public array $deployedKeys,
        public string $destinationId,
        public int $destinationRevision,
        public string $locale
    ) 
    {
        $expected = new SubmissionContext($context->siteId, $form, $context->placementId, $context->pageId, $context->placementRevision, $deployedKeys);

        if ($expected->claims() !== $context->claims() || !CanonicalFormRecord::isUuid($destinationId) || $destinationRevision < 1 || $destinationRevision > 9007199254740991 || preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D', $locale) !== 1) {
            throw new InvalidArgumentException('Invalid trusted deployment configuration.');
        }
    }
}