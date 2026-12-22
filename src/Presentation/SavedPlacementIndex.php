<?php

declare(strict_types=1);

namespace FileMakerForms\Presentation;

use FileMakerForms\Contracts\ContractViolation;
use InvalidArgumentException;

defined('ABSPATH') || exit;

/**
 * @phpstan-type Entry array{
 *     block: array<string, mixed>,
 *     path: list<int>,
 *     fingerprint: string
 * }
 * @phpstan-type Index array{
 *     blocks: list<array<string, mixed>>,
 *     placements: array<string, Entry>
 * }
 */
final class SavedPlacementIndex
{
    public const MARKER = '_fm_saved_placement';
    private readonly string $key;

    public function __construct(string $secret)
    {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException('A private placement secret is required.');
        }

        $this->key = hash_hmac('sha256', 'filemaker-forms:saved-placement:v1', $secret, true);
    }

    /**
     * @param array<array-key, mixed> $blocks
     * @return Index
     */
    public function build(array $blocks, int $siteId, int $pageId, string $contentDigest): array 
    {
        if ($siteId < 1 || $pageId < 1 || preg_match('/^[a-f0-9]{64}$/D', $contentDigest) !== 1) {
            throw new InvalidArgumentException('Invalid saved placement scope.');
        }

        $entries = [];
        $count = 0;

        $this->walk($blocks, [], false, false, $siteId, $pageId, $contentDigest, $entries, $count);

        return ['blocks' => $blocks, 'placements' => $entries];
    }

    /** @param array<string, mixed> $block */
    public static function fingerprint(array $block): string
    {
        if (isset($block['attrs']) && is_array($block['attrs'])) {
            unset($block['attrs'][self::MARKER]);
        }

        return hash('sha256', json_encode($block, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR, 256));
    }

    /**
     * @param array<array-key, mixed> $blocks
     * @param list<int> $path
     * @param array<string, Entry> $entries
     */
    private function walk(array &$blocks, array $path, bool $insideForm, bool $blocked, int $siteId, int $pageId, string $digest, array &$entries, int &$count): void 
    {
        if (!array_is_list($blocks)) {
            throw new ContractViolation('PLACEMENT_STRUCTURE_INVALID');
        }

        if ($blocks === []) {
            return;
        }

        if (count($path) > 64) {
            throw new ContractViolation('PLACEMENT_STRUCTURE_TOO_LARGE');
        }

        foreach ($blocks as $offset => &$block) {
            if (!is_array($block) || ++$count > 2000) {
                throw new ContractViolation('PLACEMENT_STRUCTURE_TOO_LARGE');
            }

            $name = $block['blockName'] ?? null;

            if ($name !== null && !is_string($name)) {
                throw new ContractViolation('PLACEMENT_STRUCTURE_INVALID');
            }

            $attrs = $block['attrs'] ?? [];

            if (!is_array($attrs)) {
                throw new ContractViolation('PLACEMENT_STRUCTURE_INVALID');
            }

            $location = [...$path, $offset];
            $isForm = $name === 'filemaker/form';

            if ($isForm) {
                unset($attrs[self::MARKER]);
                $block['attrs'] = $attrs;

                if (!$insideForm && !$blocked && array_key_exists('canonicalFormId', $attrs) && $attrs['canonicalFormId'] !== '') {
                    if (count($entries) >= 20) {
                        throw new ContractViolation('PLACEMENT_STRUCTURE_TOO_LARGE');
                    }

                    $hex = substr(hash_hmac('sha256', json_encode([$siteId, $pageId, $digest, $location], JSON_THROW_ON_ERROR), $this->key), 0, 32);
                    $hex[12] = '4';
                    $hex[16] = dechex(((int) hexdec($hex[16]) & 3) | 8);
                    $id = substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
                    
                    /** @var array<string, mixed> $entryBlock */
                    $entryBlock = $block;
                    $entries[$id] = ['block' => $entryBlock, 'path' => $location, 'fingerprint' => self::fingerprint($entryBlock)];
                    $block['attrs'][self::MARKER] = $id;
                }
            }

            $children = $block['innerBlocks'] ?? [];

            if (!is_array($children)) {
                throw new ContractViolation('PLACEMENT_STRUCTURE_INVALID');
            }

            $provider = in_array($name, ['core/block', 'core/template-part', 'core/post-content', 'core/query'], true);

            $this->walk($children, $location, $insideForm || $isForm, $blocked || $provider, $siteId, $pageId, $digest, $entries, $count);

            $block['innerBlocks'] = $children;
        }

        unset($block);
    }
}