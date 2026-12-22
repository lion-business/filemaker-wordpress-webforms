<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Presentation\ResolvedCanonicalPlacement;
use FileMakerForms\Presentation\WordPressSavedPlacementReader;

defined('ABSPATH') || exit;

final class FileMakerSubmissionBridge implements SubmissionDeploymentResolver, SubmissionDestination
{
    private ?ResolvedCanonicalPlacement $placement = null;
    private ?SubmissionDeployment $deployment = null;

    public function __construct(private readonly WordPressSavedPlacementReader $placements, private readonly FileMakerDeliveryService $delivery) 
    {}

    public function resolve(int $siteId, int $pageId, string $placementId): ?SubmissionDeployment 
    {
        $this->placement = null;
        $this->deployment = null;

        $placement = $this->placements->resolve($siteId, $pageId, $placementId);

        if ($placement === null) {
            return null;
        }

        try {
            $target = $this->delivery->target($siteId, $placement->form);
            $definition = (new LocalInboxEligibility())->validate($placement->form);
        } catch (ContractViolation) {
            throw new ContractViolation('SUBMISSION_UNAVAILABLE');
        }

        $locale = get_locale();

        if (preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D', $locale) !== 1) {
            $locale = $definition->default_locale;
        }

        $this->placement = $placement;
        $this->deployment = new SubmissionDeployment($placement->form, $placement->context, $placement->plan['keys'], $placement->form->id, $target['revision'], $locale);

        return $this->deployment;
    }

    public function deliver(string $envelope, string $destinationId, int $destinationRevision): SubmissionOutcome 
    {
        $deployment = $this->deployment;

        if ($deployment === null || $destinationId !== $deployment->destinationId || $destinationRevision !== $deployment->destinationRevision) {
            throw new ContractViolation('SUBMISSION_UNAVAILABLE');
        }

        return $this->delivery->accept($deployment->context->siteId, $deployment->form, $envelope, $destinationRevision, time());
    }

    public function resolvedPlacement(): ?ResolvedCanonicalPlacement
    {
        return $this->placement;
    }
}