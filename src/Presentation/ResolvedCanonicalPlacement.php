<?php

declare(strict_types=1);

namespace FileMakerForms\Presentation;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Submission\SubmissionContext;

defined('ABSPATH') || exit;

final class ResolvedCanonicalPlacement
{
    /**
     * @var array{
     *     keys: list<string>,
     *     show_labels: array<string, bool>,
     *     submit_count: int
     * }
     */
    public array $plan;
    public SubmissionContext $context;

    /** @param array<string, mixed> $block */
    public function __construct(public CanonicalFormRecord $form, public array $block, int $siteId, int $pageId, string $placementId, public string $contentDigest) 
    {
        $this->plan = (new CanonicalPlacementValidator())->validate($form, $block);
        $this->form = (new PlacementOverrides())->apply($form, $block);

        $placementRevision = (int) hexdec(substr(SavedPlacementIndex::fingerprint($block), 0, 12)) + 1;

        $this->context = new SubmissionContext($siteId, $this->form, $placementId, $pageId, $placementRevision, $this->plan['keys']);
    }
}