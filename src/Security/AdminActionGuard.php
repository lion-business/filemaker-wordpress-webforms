<?php

declare(strict_types=1);

namespace FileMakerForms\Security;

use Closure;
use RuntimeException;

defined('ABSPATH') || exit;

final class AdminActionGuard
{
    /**
     * @param Closure(): bool $canManage
     * @param Closure(): bool $verifyNonce
     */
    public function authorize(string $method, Closure $canManage, Closure $verifyNonce): void 
    {
        if (strtoupper($method) !== 'POST') {
            throw new RuntimeException('METHOD_NOT_ALLOWED', 405);
        }

        if ($canManage() !== true) {
            throw new RuntimeException('FORBIDDEN', 403);
        }

        if ($verifyNonce() !== true) {
            throw new RuntimeException('INVALID_NONCE', 403);
        }
    }
}