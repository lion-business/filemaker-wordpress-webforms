<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use InvalidArgumentException;

defined('ABSPATH') || exit;

final class CanonicalFormRecord
{
    public function __construct(
        public string $id,
        public string $sourceId,
        public string $key,
        public int $revision,
        public string $definitionJson,
        public string $state = 'draft',
        public bool $present = true
    ) {
        if (!self::isUuid($id) || !self::isUuid($sourceId) || !in_array($state, ['draft', 'active', 'disabled'], true) || (!$present && $state === 'active') || $revision < 1 || $revision > 9007199254740991) {
            throw new InvalidArgumentException('Invalid stored form identity or state.');
        }
    }

    public static function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $value) === 1;
    }
}