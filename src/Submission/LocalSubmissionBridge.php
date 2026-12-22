<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Presentation\ResolvedCanonicalPlacement;
use FileMakerForms\Presentation\WordPressSavedPlacementReader;
use InvalidArgumentException;

defined('ABSPATH') || exit;

final class LocalSubmissionBridge implements SubmissionDeploymentResolver, SubmissionDestination
{
    private ?LocalInboxDestination $destination = null;
    private ?ResolvedCanonicalPlacement $placement = null;

    /**
     *
     * @param Closure(int): ?LocalSubmissionRoute $route
     * @param Closure(): int $clock
     */
    public function __construct(private WordPressSavedPlacementReader $placements, private LocalInboxStore $inbox, private Closure $route, private string $secret, private Closure $clock) 
    {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException('A private local submission secret is required.');
        }
    }

    public function resolve(int $siteId, int $pageId, string $placementId): ?SubmissionDeployment 
    {
        $this->destination = null;
        $this->placement = null;

        if ($siteId < 1 || $pageId < 1 || !CanonicalFormRecord::isUuid($placementId)) {
            return null;
        }

        $route = ($this->route)($siteId);

        if ($route === null || $route->siteId !== $siteId) {
            return null;
        }

        try {
            $placement = $this->placements->resolve($siteId, $pageId, $placementId);

            if ($placement === null) {
                return null;
            }

            $definition = (new LocalInboxEligibility())->validate($placement->form);
        } catch (ContractViolation) {
            throw new ContractViolation('SUBMISSION_UNAVAILABLE');
        }

        $locale = get_locale();

        if (preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D', $locale) !== 1) {
            $locale = $definition->default_locale;
        }

        $deployment = new SubmissionDeployment($placement->form, $placement->context, $placement->plan['keys'], $route->destinationId, $route->revision, $locale);

        $this->destination = new LocalInboxDestination($this->inbox, $deployment->form, $deployment->context, $deployment->deployedKeys, $route->policy, $route->destinationId, $route->revision, $this->secret, $this->clock);
        $this->placement = $placement;
        
        return $deployment;
    }

    public function deliver(string $envelope, string $destinationId, int $destinationRevision): SubmissionOutcome 
    {
        if ($this->destination === null) {
            throw new ContractViolation('SUBMISSION_UNAVAILABLE');
        }

        return $this->destination->deliver($envelope, $destinationId, $destinationRevision);
    }

    public function resolvedPlacement(): ?ResolvedCanonicalPlacement
    {
        return $this->placement;
    }
}