<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use InvalidArgumentException;

defined('ABSPATH') || exit;

final class LocalSubmissionRoute
{
    public function __construct(public int $siteId, public string $destinationId, public int $revision, public LocalInboxPolicy $policy) 
    {
        if ($siteId < 1 || !CanonicalFormRecord::isUuid($destinationId) || $revision < 1 || $revision > 9007199254740991) {
            throw new InvalidArgumentException('Invalid trusted local submission route.');
        }
    }
}