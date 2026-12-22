<?php
declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\ParsedSubmission;
use FileMakerForms\Submission\WordPressSubmissionAccess;

beforeEach(function(): void {
    if (!function_exists('wp_insert_post') || SHORTINIT) {
        throw new RuntimeException('Use phpunit.wordpress.xml with the full WordPress test opt-in.');
    }

    $this->oldUser = get_current_user_id();
    $this->oldCookies = $_COOKIE;

    $GLOBALS['fm_access_test_posts'] = [];
    $GLOBALS['fm_access_test_users'] = [];

    wp_set_current_user(0);

    unset($_COOKIE[LOGGED_IN_COOKIE], $_COOKIE['wp-postpass_'.COOKIEHASH]);

    $this->access = WordPressSubmissionAccess::fromWordPress();
    $this->now = time();
    $this->cookie = $this->access->newBrowserCookie($this->now);
});

afterEach(function(): void {
    if (!isset($this->oldCookies)) {
        return;
    }

    wp_set_current_user(0);

    foreach ($GLOBALS['fm_access_test_posts'] as $id) {
        wp_delete_post($id, true);
    }

    require_once ABSPATH.'wp-admin/includes/user.php';

    foreach ($GLOBALS['fm_access_test_users'] as $id) {
        wp_delete_user($id);
    }

    $_COOKIE = $this->oldCookies;
    wp_set_current_user($this->oldUser);
});

it('permits a public page and verifies a real scoped WordPress nonce', function(): void {
    $page = wordpressAccessPost();
    $form = contextTestForm();
    $placement = contextTestPlacement($form, ['siteId' => get_current_blog_id(), 'pageId' => $page]);
    $request = wordpressAccessRequest($this->access, $form, $placement, $this->cookie, $this->now);

    $this->access->authorize('POST', $request, $form, $placement, $this->cookie, $this->now);

    expect($this->access->pageAllowed($page))->toBeTrue();
});

it('denies private pages to guests and subscribers but allows an editor', function(): void {
    $page = wordpressAccessPost(['post_status' => 'private']);

    expect($this->access->pageAllowed($page))->toBeFalse();

    wp_set_current_user(wordpressAccessUser('subscriber'));

    expect($this->access->pageAllowed($page))->toBeFalse();

    wp_set_current_user(wordpressAccessUser('editor'));

    expect($this->access->pageAllowed($page))->toBeTrue();
});

it('denies unpublished pages even to an editor', function(string $status): void {
    $changes = ['post_status' => $status];

    if ($status === 'future') {
        $changes['post_date'] = wp_date('Y-m-d H:i:s', time() + 86400);
        $changes['post_date_gmt'] = gmdate('Y-m-d H:i:s', time() + 86400);
    }

    $page = wordpressAccessPost($changes);

    wp_set_current_user(wordpressAccessUser('editor'));

    expect($this->access->pageAllowed($page))->toBeFalse();
})->with(['draft', 'pending', 'future', 'trash']);

it('requires the correct WordPress password cookie', function(): void {
    $page = wordpressAccessPost(['post_password' => 'test-password']);

    expect($this->access->pageAllowed($page))->toBeFalse();

    $_COOKIE['wp-postpass_'.COOKIEHASH] = 'invalid';

    expect($this->access->pageAllowed($page))->toBeFalse();

    require_once ABSPATH.WPINC.'/class-phpass.php';

    $hasher = new PasswordHash(8, true);

    $_COOKIE['wp-postpass_'.COOKIEHASH] = $hasher->HashPassword('test-password');

    expect($this->access->pageAllowed($page))->toBeTrue();
});

it('rechecks page access after rendering', function(): void {
    $page = wordpressAccessPost();
    $form = contextTestForm();
    $placement = contextTestPlacement($form, ['siteId' => get_current_blog_id(), 'pageId' => $page]);
    $request = wordpressAccessRequest($this->access, $form, $placement, $this->cookie, $this->now);

    wp_update_post(['ID' => $page, 'post_status' => 'private']);

    expect(fn() => $this->access->authorize('POST', $request, $form, $placement, $this->cookie, $this->now))->toThrow(ContractViolation::class, 'SUBMISSION_UNAVAILABLE');
});

it('rejects another browser or a missing browser cookie', function(): void {
    $page = wordpressAccessPost();
    $form = contextTestForm();
    $placement = contextTestPlacement($form, ['siteId' => get_current_blog_id(), 'pageId' => $page]);
    $request = wordpressAccessRequest($this->access, $form, $placement, $this->cookie, $this->now);
    $other = $this->access->newBrowserCookie($this->now);

    expect(fn() => $this->access->authorize('POST', $request, $form, $placement, $other, $this->now))->toThrow(ContractViolation::class, 'SUBMISSION_CONTEXT_INVALID');
    expect(fn() => $this->access->authorize('POST', $request, $form, $placement, '', $this->now))->toThrow(ContractViolation::class, 'SUBMISSION_BROWSER_REQUIRED');
});

it('rejects a context rendered before login and a context rendered before logout', function(): void {
    $page = wordpressAccessPost();
    $form = contextTestForm();
    $placement = contextTestPlacement($form, ['siteId' => get_current_blog_id(), 'pageId' => $page]);
    $guest = wordpressAccessRequest($this->access, $form, $placement, $this->cookie, $this->now);

    wordpressAccessLogin(wordpressAccessUser('subscriber'));

    expect(fn() => $this->access->authorize('POST', $guest, $form, $placement, $this->cookie, $this->now))->toThrow(ContractViolation::class, 'SUBMISSION_CONTEXT_INVALID');

    $loggedIn = wordpressAccessRequest($this->access, $form, $placement, $this->cookie, $this->now);

    $this->access->authorize('POST', $loggedIn, $form, $placement, $this->cookie, $this->now);

    wp_set_current_user(0);
    unset($_COOKIE[LOGGED_IN_COOKIE]);

    expect(fn() => $this->access->authorize('POST', $loggedIn, $form, $placement, $this->cookie, $this->now))->toThrow(ContractViolation::class, 'SUBMISSION_CONTEXT_INVALID');
});

it('rejects an invalid nonce and a nonce from a different action', function(): void {
    $page = wordpressAccessPost();
    $form = contextTestForm();
    $placement = contextTestPlacement($form, ['siteId' => get_current_blog_id(), 'pageId' => $page]);
    $valid = wordpressAccessRequest($this->access, $form, $placement, $this->cookie, $this->now);
    $bad = new ParsedSubmission($valid->encoding, $valid->requestId, $valid->context, wp_create_nonce('unrelated-action'), $valid->values);

    expect(fn() => $this->access->authorize('POST', $bad, $form, $placement, $this->cookie, $this->now))->toThrow(ContractViolation::class, 'SUBMISSION_NONCE_INVALID');
    expect($this->access->nonceValid('invalid', 'unrelated-action'))->toBeFalse();
});

it('accepts WordPress nonce result two as well as result one', function(): void {
    $action = 'fm-test-previous-tick-'.bin2hex(random_bytes(8));
    $now = time();
    $lifetime = 2 * ($now + 3600);
    $filter = static function ($life, $candidate) use ($action, &$lifetime) {
        return $candidate === $action ? $lifetime : $life;
    };

    add_filter('nonce_life', $filter, PHP_INT_MAX, 2);

    try {
        $nonce = wp_create_nonce($action);

        expect(wp_verify_nonce($nonce, $action))->toBe(1);
        expect($this->access->nonceValid($nonce, $action))->toBeTrue();

        $lifetime = 2 * ($now - 3600);

        expect(wp_verify_nonce($nonce, $action))->toBe(2);
        expect($this->access->nonceValid($nonce, $action))->toBeTrue();

        expect($this->access->nonceValid('invalid', $action))->toBeFalse();
    } finally {
        remove_filter('nonce_life', $filter, PHP_INT_MAX);
    }
});

it('rejects a context from another site', function(): void {
    $page = wordpressAccessPost();
    $form = contextTestForm();
    $placement = contextTestPlacement($form, ['siteId' => get_current_blog_id() + 1, 'pageId' => $page]);

    expect(fn() => $this->access->renderContext($form, $placement, $this->cookie, $this->now))->toThrow(ContractViolation::class, 'SUBMISSION_UNAVAILABLE');
});

it('denies deleted pages', function(): void {
    $page = wordpressAccessPost();

    wp_delete_post($page, true);

    expect($this->access->pageAllowed($page))->toBeFalse();
});