<?php

declare(strict_types=1);

namespace FileMakerForms\Presentation;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Editor\WordPressEditorCatalogue;
use FileMakerForms\Submission\WordPressSubmissionAccess;
use WP_Post;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type Index from SavedPlacementIndex
 * @phpstan-type Snapshot array{
 *     site: int,
 *     page: int,
 *     content: string,
 *     digest: string,
 *     index: Index
 * }
 */
final class WordPressSavedPlacementReader
{
    /** @var Closure(string): ?CanonicalFormRecord */
    private Closure $find;
    private SavedPlacementIndex $index;
    private WordPressSubmissionAccess $access;
    /** @var ?Snapshot */
    private ?array $cached = null;

    /** @param (Closure(string): ?CanonicalFormRecord)|null $find */
    public function __construct(?Closure $find = null, ?SavedPlacementIndex $index = null) 
    {
        $catalogue = null;
        $prefix = '';

        $this->find = $find ?? static function(string $id) use(&$catalogue, &$prefix): ?CanonicalFormRecord {
            global $wpdb;

            if ($catalogue === null || $prefix !== $wpdb->prefix) {
                $prefix = $wpdb->prefix;
                $catalogue = new WordPressEditorCatalogue(new CatalogueConnection(), new CatalogueTables($prefix));
            }

            return $catalogue->find($id);
        };

        $this->index = $index ?? new SavedPlacementIndex(wp_salt('auth'));
        $this->access = WordPressSubmissionAccess::fromWordPress();
    }

    /** @return ?Snapshot */
    public function snapshot(int $siteId, int $pageId): ?array
    {
        if ($siteId !== get_current_blog_id() || !$this->access->pageAllowed($pageId)) {
            return null;
        }

        $post = get_post($pageId);

        if (!$post instanceof WP_Post) {
            return null;
        }

        $content = $post->post_content;

        if (strlen($content) > 1048576 || preg_match_all('/<!--\s+wp:/', $content) > 2000) {
            return null;
        }

        if ($this->cached !== null && $this->cached['site'] === $siteId && $this->cached['page'] === $pageId && $this->cached['content'] === $content) {
            return $this->cached;
        }

        $digest = hash('sha256', $content);
        $index = $this->index->build(parse_blocks($content), $siteId, $pageId, $digest);

        return $this->cached = ['site' => $siteId, 'page' => $pageId, 'content' => $content, 'digest' => $digest, 'index' => $index];
    }

    /** @param array<string, mixed>|null $expected */
    public function resolve(int $siteId, int $pageId, string $placementId, ?array $expected = null): ?ResolvedCanonicalPlacement 
    {
        if (!CanonicalFormRecord::isUuid($placementId)) {
            return null;
        }

        $snapshot = $this->snapshot($siteId, $pageId);

        if ($snapshot === null) {
            return null;
        }

        $entry = $snapshot['index']['placements'][$placementId] ?? null;

        if ($entry === null || ($expected !== null && !hash_equals($entry['fingerprint'], SavedPlacementIndex::fingerprint($expected)))) {
            return null;
        }

        $id = $entry['block']['attrs']['canonicalFormId'] ?? null;

        if (!is_string($id) || !CanonicalFormRecord::isUuid($id)) {
            return null;
        }

        $form = ($this->find)($id);

        if ($form === null || $form->id !== $id) {
            return null;
        }

        return new ResolvedCanonicalPlacement($form, $entry['block'], $siteId, $pageId, $placementId, $snapshot['digest']);
    }
}