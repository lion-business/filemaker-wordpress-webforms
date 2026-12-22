<?php

declare(strict_types=1);

namespace FileMakerForms\Presentation;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Submission\SubmissionHttpResponse;
use FileMakerForms\Submission\WordPressSubmissionAccess;

defined('ABSPATH') || exit;

final class PlacementReturn
{
    private const STATES = ['accepted', 'pending', 'rejected', 'error', 'unknown'];

    public static function url(SubmissionHttpResponse $response, int $pageId, string $placementId, string $cookie): ?string 
    {
        if ($pageId < 1 || !CanonicalFormRecord::isUuid($placementId) || !WordPressSubmissionAccess::fromWordPress()->pageAllowed($pageId)) {
            return null;
        }

        $back = get_permalink($pageId);

        if (!is_string($back)) {
            return null;
        }

        $state = $response->status === 200 ? ($response->body['status'] ?? 'unknown') : 'error';

        if (!is_string($state) || !in_array($state, self::STATES, true)) {
            $state = 'unknown';
        }

        return add_query_arg(['fm_result' => $state, 'fm_placement' => $placementId, 'fm_result_nonce' => wp_create_nonce(self::action($pageId, $placementId, $state, $cookie))], $back)
            ."#fm-placement-{$placementId}";
    }

    public static function message(ResolvedCanonicalPlacement $placement): ?string
    {
        $state = $_GET['fm_result'] ?? null;
        $id = $_GET['fm_placement'] ?? null;
        $nonce = $_GET['fm_result_nonce'] ?? null;
        $cookie = $_COOKIE[WordPressSubmissionAccess::COOKIE_NAME] ?? '';

        if (!is_string($state) || !in_array($state, self::STATES, true) || $id !== $placement->context->placementId || !is_string($nonce) || strlen($nonce) > 128 || !is_string($cookie) || strlen($cookie) > 256) {
            return null;
        }

        if (!in_array(wp_verify_nonce($nonce, self::action($placement->context->pageId, $placement->context->placementId, $state, $cookie)), [1, 2], true)) {
            return null;
        }

        $attributes = $placement->block['attrs'] ?? [];

        return PlacementOverrides::message($attributes, $state);
    }

    private static function action(int $pageId, string $placementId, string $state, string $cookie): string 
    {
        return 'fm-placement-result:'.get_current_blog_id().":$pageId:$placementId:$state:".hash_hmac('sha256', $cookie, wp_salt('auth'));
    }
}