<?php

declare(strict_types=1);

namespace FileMakerForms\Presentation;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;

defined('ABSPATH') || exit;

final class CanonicalPlacementValidator
{
    private const UNSUPPORTED = ['core/block', 'core/template-part', 'core/post-content', 'core/query'];

    /**
     * @param array<string, mixed> $block
     * @return array{keys: list<string>, show_labels: array<string, bool>, submit_count: int}
     */
    public function validate(CanonicalFormRecord $form, array $block): array
    {
        if (!$form->present || $form->state !== 'active') {
            throw new ContractViolation('FORM_UNAVAILABLE');
        }

        $attrs = $block['attrs'] ?? [];

        if (($block['blockName'] ?? null) !== 'filemaker/form' || !is_array($attrs) || ($attrs['canonicalFormId'] ?? null) !== $form->id) {
            throw new ContractViolation('PLACEMENT_FORM_INVALID');
        }

        if (array_key_exists('formId', $attrs) && $attrs['formId'] !== 0) {
            throw new ContractViolation('PLACEMENT_FORM_AMBIGUOUS');
        }

        $definition = (new VisibleFormProjection())->detail($form, 'en_US');
        $required = [];

        foreach ($definition['fields'] as $field) {
            $required[$field['key']] = $field['required'];
        }

        $keys = [];
        $labels = [];
        $submits = 0;
        $nodes = 0;

        $this->walk($block['innerBlocks'] ?? [], $required, $keys, $labels, $submits, $nodes, 0);

        foreach ($required as $key => $needed) {
            if ($needed && !array_key_exists($key, $labels)) {
                throw new ContractViolation('PLACEMENT_REQUIRED_FIELD_MISSING');
            }
        }

        return ['keys' => $keys, 'show_labels' => $labels, 'submit_count' => $submits];
    }

    /**
     * @param array<string, bool> $required
     * @param list<string> $keys
     * @param array<string, bool> $labels
     */
    private function walk(mixed $blocks, array $required, array &$keys, array &$labels, int &$submits, int &$nodes, int $depth): void 
    {
        if (!is_array($blocks) || !array_is_list($blocks)) {
            throw new ContractViolation('PLACEMENT_STRUCTURE_INVALID');
        }

        if ($blocks === []) {
            return;
        }

        if ($depth > 32) {
            throw new ContractViolation('PLACEMENT_STRUCTURE_TOO_LARGE');
        }

        foreach ($blocks as $block) {
            if (!is_array($block)) {
                throw new ContractViolation('PLACEMENT_STRUCTURE_INVALID');
            }

            if (++$nodes > 2000) {
                throw new ContractViolation('PLACEMENT_STRUCTURE_TOO_LARGE');
            }

            $name = $block['blockName'] ?? null;

            if ($name !== null && !is_string($name)) {
                throw new ContractViolation('PLACEMENT_STRUCTURE_INVALID');
            }

            if ($name === 'filemaker/form') {
                throw new ContractViolation('PLACEMENT_FORM_NESTED');
            }

            if (in_array($name, self::UNSUPPORTED, true)) {
                throw new ContractViolation('PLACEMENT_DYNAMIC_UNSUPPORTED');
            }

            $children = $block['innerBlocks'] ?? [];

            if ($name === 'filemaker/input' || $name === 'filemaker/submit') {
                $attrs = $block['attrs'] ?? [];

                if (!is_array($attrs) || $children !== []) {
                    throw new ContractViolation('PLACEMENT_STRUCTURE_INVALID');
                }

                if ($name === 'filemaker/submit') {
                    $submits++;
                    continue;
                }

                $key = $attrs['inputKey'] ?? null;

                if (!is_string($key) || $key === '') {
                    throw new ContractViolation('PLACEMENT_FIELD_UNASSIGNED');
                }

                if (!array_key_exists($key, $required)) {
                    throw new ContractViolation('PLACEMENT_FIELD_UNKNOWN');
                }

                if (array_key_exists($key, $labels)) {
                    throw new ContractViolation('PLACEMENT_FIELD_DUPLICATE');
                }

                if (array_key_exists('showLabel', $attrs) && !is_bool($attrs['showLabel'])) {
                    throw new ContractViolation('PLACEMENT_ATTRIBUTES_INVALID');
                }

                $keys[] = $key;
                $labels[$key] = $attrs['showLabel'] ?? true;

                continue;
            }

            if (!CanonicalLayoutPolicy::allows($name)) {
                throw new ContractViolation('PLACEMENT_BLOCK_UNSUPPORTED');
            }

            $this->walk($children, $required, $keys, $labels, $submits, $nodes, $depth + 1);
        }
    }
}