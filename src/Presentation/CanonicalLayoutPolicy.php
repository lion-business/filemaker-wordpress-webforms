<?php

declare(strict_types=1);

namespace FileMakerForms\Presentation;

use RuntimeException;

defined('ABSPATH') || exit;

final class CanonicalLayoutPolicy
{
    /** @var ?list<string> */
    private static ?array $names = null;

    public static function allows(?string $name): bool
    {
        if ($name === null) {
            return true;
        }

        if (self::$names === null) {
            $json = file_get_contents(dirname(__DIR__, 2).'/contracts/v1/static-blocks.json');

            if ($json === false) {
                throw new RuntimeException('LAYOUT_POLICY_UNAVAILABLE');
            }

            $items = json_decode($json, true, 16, JSON_THROW_ON_ERROR);

            if (!is_array($items) || !array_is_list($items)) {
                throw new RuntimeException('LAYOUT_POLICY_INVALID');
            }

            $names = [];

            foreach ($items as $item) {
                if (!is_string($item) || preg_match('/^core\/[a-z][a-z0-9-]*$/D', $item) !== 1) {
                    throw new RuntimeException('LAYOUT_POLICY_INVALID');
                }

                $names[] = $item;
            }

            self::$names = $names;
        }

        return in_array($name, self::$names, true);
    }
}