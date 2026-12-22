<?php

declare(strict_types=1);

namespace FileMakerForms\Presentation;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;
use WP_Block_Type_Registry;
use WP_HTML_Tag_Processor;

defined('ABSPATH') || exit;

final class CanonicalFormRenderer
{
    private const CONTROLS = ['INPUT', 'SELECT', 'TEXTAREA', 'BUTTON'];
    private const UNSAFE = ['FORM', 'SCRIPT', 'STYLE', 'IFRAME', 'OBJECT', 'EMBED', 'BASE', 'LINK', 'META', 'TITLE', 'XMP', 'NOEMBED', 'NOFRAMES', 'NOSCRIPT'];
    private const VOID_TAGS = ['AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'PARAM', 'SOURCE', 'TRACK', 'WBR'];
    private bool $omitSubmit = false;

    public function render(ResolvedCanonicalPlacement $placement, string $locale, ?string $status = null, bool $omitSubmit = false): string
    {
        $this->omitSubmit = $omitSubmit;

        $renderId = wp_generate_uuid4();

        if (!CanonicalFormRecord::isUuid($renderId)) {
            throw new ContractViolation('FORM_RENDER_ID_INVALID');
        }

        $fields = new CanonicalFieldRenderer($placement->form, $locale, __('Select…', 'filemaker-forms'), __('Required', 'filemaker-forms'));
        $expected = [];
        $bytes = 0;
        $button = 0;
        $html = $this->body($placement->block, $fields, $placement->plan['show_labels'], $renderId, $expected, $bytes, $button);

        if ($this->audit($html) !== $expected) {
            throw new ContractViolation('FORM_LAYOUT_INVALID');
        }

        $data = (new VisibleFormProjection())->summary($placement->form, $locale);
        $titleId = 'fm-'.$renderId.'-form-title';
        $statusId = 'fm-'.$renderId.'-form-status';
        $attrs = $placement->block['attrs'] ?? [];
        $class = $attrs['className'] ?? '';

        if (!is_string($class) || strlen($class) > 2048) {
            throw new ContractViolation('FORM_LAYOUT_INVALID');
        }

        $open = '<div class="wp-block-filemaker-form filemaker-form '.$this->escape($class).'" role="group" aria-labelledby="'.$titleId.'" aria-describedby="'.$statusId.'" data-fm-placement="'.$placement->context->placementId.'" data-fm-page="'.$placement->context->pageId.'"';
        $css = $this->spacing($attrs);

        if ($css !== '') {
            $open .= ' style="'.$this->escape($css).'"';
        }

        $open = wp_kses_post($open.'>');

        $this->enqueueStyles($placement->block);
        wp_enqueue_style('filemaker-forms-frontend');

        return $open.'<h2 id="'.$titleId.'">'.$this->escape($data['name']).'</h2>'.($data['description'] === '' ? '' : '<p>'.$this->escape($data['description']).'</p>')
            .'<p id="'.$statusId.'" role="status">'.$this->escape($status ?? __('Submissions are not available until a destination is configured.', 'filemaker-forms')).'</p>
            <fieldset disabled class="filemaker-form__controls" aria-describedby="'.$statusId.'"><legend class="screen-reader-text">'.$this->escape($data['name']).'</legend>'.$html.'</fieldset></div>';
    }

    /**
     * @param array<string, mixed> $block
     * @param array<string, bool> $labels
     * @param array<string, array<string, mixed>> $expected
     */
    private function body(array $block, CanonicalFieldRenderer $fields, array $labels, string $id, array &$expected, int &$bytes, int &$button): string 
    {
        $name = $block['blockName'] ?? null;
        $attributes = $block['attrs'] ?? [];

        if (($name !== null && !is_string($name)) || !is_array($attributes)) {
            throw new ContractViolation('FORM_LAYOUT_INVALID');
        }

        if ($name === 'filemaker/input') {
            $key = $attributes['inputKey'] ?? null;

            if (!is_string($key) || !isset($labels[$key])) {
                throw new ContractViolation('FORM_LAYOUT_INVALID');
            }

            $html = $fields->render($key, $id, $labels[$key]);

            foreach ($this->audit($html) as $controlId => $signature) {
                if (isset($expected[$controlId])) {
                    throw new ContractViolation('FORM_LAYOUT_INVALID');
                }

                $expected[$controlId] = $signature;
            }

            return $this->bounded($this->opening($attributes, 'wp-block-filemaker-input').$html.'</div>', $bytes);
        }

        if ($name === 'filemaker/submit') {
            if ($this->omitSubmit) {
                return '';
            }
            
            $label = $attributes['label'] ?? __('Submit', 'filemaker-forms');
            $alignment = $attributes['alignment'] ?? 'left';
            $full = $attributes['fullWidth'] ?? false;

            if (!in_array($alignment, ['left', 'center', 'right'], true) || !is_bool($full) || !is_string($label) || strlen($label) > 2000 || str_contains($label, "\0")) { 
                throw new ContractViolation('FORM_LAYOUT_INVALID');
            }

            $buttonId = 'fm-'.$id.'-submit-'.(++$button);
            $html = $this->opening($attributes, 'filemaker-submit filemaker-submit--'.$alignment.($full ? ' filemaker-submit--full' : '')).'<button id="'.$buttonId
            .'" type="button" disabled class="filemaker-submit__button">'.$this->escape($label === '' ? __('Submit', 'filemaker-forms') : $label).'</button></div>';

            $expected += $this->audit($html);

            return $this->bounded($html, $bytes);
        }

        if ($name !== 'filemaker/form' && !CanonicalLayoutPolicy::allows($name)) {
            throw new ContractViolation('PLACEMENT_BLOCK_UNSUPPORTED');
        }

        $children = $block['innerBlocks'] ?? [];
        $parts = $block['innerContent'] ?? null;

        if (!is_array($children) || !is_array($parts)) {
            throw new ContractViolation('FORM_LAYOUT_INVALID');
        }

        $html = '';
        $offset = 0;

        foreach ($parts as $part) {
            if ($part === null) {
                if (!isset($children[$offset]) || !is_array($children[$offset])) {
                    throw new ContractViolation('FORM_LAYOUT_INVALID');
                }

                $html .= $this->body($children[$offset++], $fields, $labels, $id, $expected, $bytes, $button);
            } elseif (is_string($part)) {
                $scan = new WP_HTML_Tag_Processor($part);

                while ($scan->next_tag(['tag_closers' => 'visit'])) {
                    if (in_array($scan->get_tag(), [...self::UNSAFE, ...self::CONTROLS, 'FIELDSET'], true)) {
                        throw new ContractViolation('FORM_LAYOUT_INVALID');
                    }
                }

                // Sanitize static content before inserting generated controls.
                $html .= $this->bounded(wp_kses_post($part), $bytes);
            } else {
                throw new ContractViolation('FORM_LAYOUT_INVALID');
            }
        }

        if ($offset !== count($children)) {
            throw new ContractViolation('FORM_LAYOUT_INVALID');
        }

        return $html;
    }

    /** @return array<string, array<string, mixed>> */
    private function audit(string $html): array
    {
        $scan = new WP_HTML_Tag_Processor($html);
        $controls = [];
        $ids = [];
        $stack = [];
        $tags = 0;

        while ($scan->next_tag(['tag_closers' => 'visit'])) {
            $tag = $scan->get_tag();

            if (++$tags > 50000 || in_array($tag, self::UNSAFE, true)) {
                throw new ContractViolation('FORM_LAYOUT_INVALID');
            }

            // Some HTML API versions consume TEXTAREA as an atomic token.
            if ($scan->is_tag_closer()) {
                if ($tag !== 'TEXTAREA' && !in_array($tag, self::VOID_TAGS, true) && array_pop($stack) !== $tag) {
                    throw new ContractViolation('FORM_LAYOUT_INVALID');
                }

                continue;
            }

            if ($tag !== 'TEXTAREA' && !in_array($tag, self::VOID_TAGS, true)) {
                $stack[] = $tag;
            }

            if (($scan->get_attribute_names_with_prefix('on') ?? []) !== []) {
                throw new ContractViolation('FORM_LAYOUT_INVALID');
            }

            $domId = $scan->get_attribute('id');

            if ($domId !== null) {
                if (!is_string($domId) || $domId === '' || isset($ids[$domId])) {
                    throw new ContractViolation('FORM_LAYOUT_INVALID');
                }

                $ids[$domId] = true;
            }

            if (in_array($tag, self::CONTROLS, true)) {
                if (!is_string($domId) || $scan->get_attribute('disabled') === null) {
                    throw new ContractViolation('FORM_LAYOUT_INVALID');
                }

                foreach (['form', 'formaction', 'formmethod', 'formenctype', 'formtarget'] as $attribute) {
                    if ($scan->get_attribute($attribute) !== null) {
                        throw new ContractViolation('FORM_LAYOUT_INVALID');
                    }
                }

                $controls[$domId] = ['tag' => $tag, 'name' => $scan->get_attribute('name'), 'type' => $scan->get_attribute('type'), 'value' => $scan->get_attribute('value')];
            }
        }

        if ($stack !== []) {
            throw new ContractViolation('FORM_LAYOUT_INVALID');
        }

        return $controls;
    }

    /** @param array<string, mixed> $block */
    private function enqueueStyles(array $block): void
    {
        $name = $block['blockName'] ?? null;

        if (is_string($name) && CanonicalLayoutPolicy::allows($name)) {
            $type = WP_Block_Type_Registry::get_instance()->get_registered($name);

            if ($type !== null) {
                foreach ($type->style_handles as $handle) {
                    wp_enqueue_style($handle);
                }
            }
        }

        foreach ($block['innerBlocks'] ?? [] as $child) {
            $this->enqueueStyles($child);
        }
    }

    /** @param array<string, mixed> $attrs */
    private function opening(array $attrs, string $base): string
    {
        $class = $attrs['className'] ?? '';

        if (!is_string($class) || strlen($class) > 2048) {
            throw new ContractViolation('FORM_LAYOUT_INVALID');
        }

        $css = $this->spacing($attrs);

        return wp_kses_post('<div class="'.$this->escape($base.' '.$class).'"'.($css === '' ? '' : ' style="'.$this->escape($css).'"').'>');
    }

    /** @param array<string, mixed> $attrs */
    private function spacing(array $attrs): string
    {
        $style = $attrs['style'] ?? [];

        if (!is_array($style)) {
            throw new ContractViolation('FORM_LAYOUT_INVALID');
        }

        $spacing = $style['spacing'] ?? [];

        if (!is_array($spacing)) {
            throw new ContractViolation('FORM_LAYOUT_INVALID');
        }

        $safe = [];

        foreach (['margin', 'padding'] as $kind) {
            if (!isset($spacing[$kind])) {
                continue;
            }

            $value = $spacing[$kind];

            if (is_array($value)) {
                if (array_diff(array_keys($value), ['top', 'right', 'bottom', 'left']) !== []) {
                    throw new ContractViolation('FORM_LAYOUT_INVALID');
                }

                foreach ($value as $side) {
                    if (!is_string($side) || strlen($side) > 1024) {
                        throw new ContractViolation('FORM_LAYOUT_INVALID');
                    }
                }
            } elseif (!is_string($value) || strlen($value) > 1024) {
                throw new ContractViolation('FORM_LAYOUT_INVALID');
            }

            $safe[$kind] = $value;
        }

        return $safe === [] ? '' : wp_style_engine_get_styles(['spacing' => $safe])['css'];
    }

    private function bounded(string $html, int &$bytes): string
    {
        $bytes += strlen($html);

        if ($bytes > 2097152) {
            throw new ContractViolation('FORM_LAYOUT_TOO_LARGE');
        }

        return $html;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
    }
}