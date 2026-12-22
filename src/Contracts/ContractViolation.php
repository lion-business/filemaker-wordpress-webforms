<?php

declare(strict_types=1);

namespace FileMakerForms\Contracts;

use RuntimeException;

defined('ABSPATH') || exit;

final class ContractViolation extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly string $path = '', public readonly ?int $offset = null) 
    {
        parent::__construct($reason);
    }

    /** @return array{code: string, path: string, offset: ?int} */
    public function details(): array
    {
        return ['code' => $this->reason, 'path' => $this->path, 'offset' => $this->offset];
    }
}