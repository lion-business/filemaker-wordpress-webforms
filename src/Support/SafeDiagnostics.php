<?php

declare(strict_types=1);

namespace FileMakerForms\Support;

use Closure;
use Throwable;

defined('ABSPATH') || exit;

final class SafeDiagnostics
{
    /** @param null|Closure(string): void $writer */
    public function __construct(private ?Closure $writer = null)
    {}

    public function record(string $event): ?string
    {
        try {
            if (preg_match('/^[A-Z][A-Z0-9_]{0,63}$/D', $event) !== 1) {
                $event = 'INTERNAL_ERROR';
            }

            $reference = bin2hex(random_bytes(8));
            $line = "[FileMaker Forms] {$event} reference={$reference}";

            if ($this->writer !== null) {
                ($this->writer)($line);
            } else {
                error_log($line);
            }

            return $reference;
        } catch (Throwable) {
            return null;
        }
    }
}