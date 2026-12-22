<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use stdClass;

defined('ABSPATH') || exit;

final class ParsedSubmission
{
    public function __construct(
        public string $encoding,
        public string $requestId,
        public string $context,
        public string $nonce,
        public stdClass $values
    ) {}
}