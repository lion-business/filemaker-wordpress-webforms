<?php

declare(strict_types=1);

namespace FileMakerForms\Presentation;

use Throwable;
use WP_Block;

defined('ABSPATH') || exit;

final class CanonicalPublicBlocks
{
    private WordPressSavedPlacementReader $reader;
    private readonly ?LocalPublicPresentation $presentation;

    public function __construct(?WordPressSavedPlacementReader $reader = null, ?LocalPublicPresentation $presentation = null) 
    {
        $this->reader = $reader ?? new WordPressSavedPlacementReader();
        $this->presentation = $presentation;
    }

    public function register(): void
    {
        add_filter('the_content', [$this, 'prepareContent'], 8);
        add_filter('pre_render_block', [$this, 'render'], 10, 3);
    }

    public function prepareContent(string $content): string
    {
        if (!str_contains($content, 'wp:filemaker/form')) {
            return $content;
        }

        try {
            $snapshot = $this->reader->snapshot(get_current_blog_id(), (int) get_the_ID());

            if ($snapshot === null || $snapshot['content'] !== $content) {
                return $content;
            }

            return serialize_blocks($snapshot['index']['blocks']);
        } catch (Throwable) {
            return $content;
        }
    }

    /** @param array<string, mixed> $block */
    public function render(?string $pre, array $block, ?WP_Block $parent): ?string 
    {
        if ($pre !== null || ($block['blockName'] ?? null) !== 'filemaker/form') {
            return $pre;
        }

        $attrs = $block['attrs'] ?? [];

        if (!is_array($attrs) || !array_key_exists('canonicalFormId', $attrs) || $attrs['canonicalFormId'] === '') {
            return $pre;
        }

        try {
            $pageId = (int) ($parent->context['postId'] ?? get_the_ID());
            $id = $attrs[SavedPlacementIndex::MARKER] ?? null;

            if (!is_string($id)) {
                return $this->unavailable();
            }

            $placement = $this->reader->resolve(get_current_blog_id(), $pageId, $id, $block);

            if ($placement === null) {
                return $this->unavailable();
            }

            return $this->presentation !== null ? $this->presentation->render($placement, get_locale()) : (new CanonicalFormRenderer())->render($placement, get_locale());
        } catch (Throwable) {
            return $this->unavailable();
        }
    }

    private function unavailable(): string
    {
        return '<div class="filemaker-form__unavailable" role="status">'.esc_html__('This form is currently unavailable.', 'filemaker-forms').'</div>';
    }
}