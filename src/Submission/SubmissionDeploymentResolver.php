<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

defined('ABSPATH') || exit;

interface SubmissionDeploymentResolver
{
    public function resolve(int $siteId, int $pageId, string $placementId): ?SubmissionDeployment;
}