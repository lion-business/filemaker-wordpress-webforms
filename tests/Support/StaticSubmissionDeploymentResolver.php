<?php
declare(strict_types=1);

use FileMakerForms\Submission\SubmissionDeployment;
use FileMakerForms\Submission\SubmissionDeploymentResolver;

final class StaticSubmissionDeploymentResolver implements SubmissionDeploymentResolver
{
    public ?SubmissionDeployment $deployment = null;
    public int $calls = 0;

    public function resolve(int $siteId, int $pageId, string $placementId): ?SubmissionDeployment 
    {
        $this->calls++;

        return $this->deployment;
    }
}