<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Presentation\LocalPublicPresentation;
use FileMakerForms\Presentation\PlacementReturn;
use FileMakerForms\Submission\LocalInboxBootstrap;
use FileMakerForms\Submission\LocalInboxReader;
use FileMakerForms\Submission\LocalInboxSchema;
use FileMakerForms\Submission\LocalInboxSettings;
use FileMakerForms\Submission\LocalRoutingSchema;
use FileMakerForms\Submission\LocalRoutingStore;
use FileMakerForms\Submission\LocalSubmissionEndpoints;
use FileMakerForms\Submission\LocalSubmissionRoute;
use FileMakerForms\Submission\LocalSubmissionRuntime;
use FileMakerForms\Submission\SubmissionHttpResponse;
use FileMakerForms\Submission\SubmissionTables;
use FileMakerForms\Submission\WordPressSubmissionAccess;

beforeEach(function(): void {
    if (!function_exists('wp_insert_post') || SHORTINIT) {
        throw new RuntimeException('Use the full WordPress test configuration.');
    }

    $this->oldServer = $_SERVER;
    $this->oldCookies = $_COOKIE;
    $this->oldUser = get_current_user_id();
    $this->oldPost = $GLOBALS['post'] ?? null;
    $this->oldStyles = clone wp_styles();
    $this->oldDays = get_option(LocalInboxSettings::OPTION, null);

    (new LocalInboxSettings())->save(90);

    $_SERVER['HTTPS'] = 'on';

    wp_set_current_user(0);

    unset($_COOKIE[LOGGED_IN_COOKIE], $_COOKIE['wp-postpass_'.COOKIEHASH]);

    $GLOBALS['fm_access_test_posts'] = [];
    $GLOBALS['fm_access_test_users'] = [];

    $this->form = editorProjectionRecord(state: 'active');
    $this->fixture = publicPlacementFixture(placementTestContent(), fn(string $id) => $this->form);
    $this->tables = new SubmissionTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();

    LocalInboxBootstrap::install($this->db, $this->tables);

    $this->routes = new LocalRoutingStore($this->db, $this->tables, static fn(): string => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd');
    $this->routes->save(get_current_blog_id(), true, 0);
    $this->runtime = new LocalSubmissionRuntime($this->db, $this->tables, $this->fixture['reader'], str_repeat('k', 32));
    $this->endpoints = new LocalSubmissionEndpoints(fn(): LocalSubmissionRuntime => $this->runtime);
});

afterEach(function(): void {
    if (!isset($this->oldServer)) {
        return;
    }

    wp_set_current_user(0);

    foreach ($GLOBALS['fm_access_test_posts'] as $id) {
        wp_delete_post($id, true);
    }

    if (isset($this->db, $this->tables) && str_starts_with($this->tables->prefix, 'fmwt_')) {
        foreach ([LocalRoutingSchema::table($this->tables), LocalInboxSchema::table($this->tables), $this->tables->requests, $this->tables->limits] as $table) {
            $this->db->run("DROP TABLE IF EXISTS `{$table}`");
        }
    }

    delete_option(LocalInboxSettings::OPTION);

    if ($this->oldDays !== null) {
        update_option(LocalInboxSettings::OPTION, $this->oldDays, false);
    }

    $_SERVER = $this->oldServer;
    $_COOKIE = $this->oldCookies;
    $GLOBALS['wp_styles'] = $this->oldStyles;

    wp_set_current_user($this->oldUser);

    if ($this->oldPost === null) {
        unset($GLOBALS['post']);
    } else {
        $GLOBALS['post'] = $this->oldPost;
    }
});

it('registers authenticated and anonymous handlers separately', function(): void {
    $actions = ['prepare' => 'filemaker_form_prepare_v2', 'submit' => 'filemaker_form_submit_v2', 'result' => 'filemaker_form_result_v2'];

    $this->endpoints->register();

    try {
        foreach ($actions as $method => $action) {
            expect(has_action('admin_post_'.$action, [$this->endpoints, $method]))->not->toBeFalse();
            expect(has_action('admin_post_nopriv_'.$action, [$this->endpoints, $method]))->not->toBeFalse();
        }
    } finally {
        foreach ($actions as $method => $action) {
            remove_action('admin_post_'.$action, [$this->endpoints, $method]);
            remove_action('admin_post_nopriv_'.$action, [$this->endpoints, $method]);
        }
    }
});

it('keeps visitor credentials out of cached presentation', function(): void {
    $saved = $this->fixture['reader']->resolve(get_current_blog_id(), $this->fixture['page'], $this->fixture['id']);
    $presenter = new LocalPublicPresentation(fn(int $site): ?LocalSubmissionRoute => $this->routes->current($site));
    $html = $presenter->render($saved, 'en_US');

    expect(fieldRenderNodes($html, '//form[@method="post"]')->length)->toBe(0);
    expect(fieldRenderNodes($html, '//*[@data-fm-auto-form and @aria-busy="true"]')->length)->toBe(1);
    expect($html)->not->toContain('Start form');
    expect(fieldRenderNodes($html, '//input[@name="_wpnonce"] | //input[@name="fm_context"] | //input[@name="fm_request_id"]')->length)->toBe(0);
    expect(fieldRenderNodes($html, '//input[@name="values[email]"][not(@disabled)]')->length)->toBe(0);
    expect($html)->toContain('filemaker_form_prepare_v2');
});

it('prepares native controls in a private browser-bound response', function(): void {
    $response = localEndpointDispatch($this->endpoints, 'prepare', $this->fixture);

    expect($response->status)->toBe(200);
    expect($response->browserCookie())->toBeString();
    expect($response->cookieOptions()['httponly'])->toBeTrue();
    expect($response->cookieOptions()['secure'])->toBeTrue();
    expect($response->headers['Cache-Control'])->toContain('no-store');

    $html = $response->body['html'];

    expect(fieldRenderNodes($html, '//form')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//input[@name="values[email]"][not(@disabled)]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//button[@type="submit"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//input[@name="fm_context"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//form[contains(@action,"fm_context") or contains(@action,"_wpnonce")]')->length)->toBe(0);
});

it('submits HTML once and verifies results without outbound HTTP', function(): void {
    $http = 0;
    $spy = static function($pre) use(&$http) {
        $http++;

        return new WP_Error('unexpected_http');
    };

    add_filter('pre_http_request', $spy);

    try {
        $boot = localEndpointDispatch($this->endpoints, 'prepare', $this->fixture);
        $cookie = $boot->browserCookie();
        $body = localEndpointFormBody($boot->body['html'], ['email' => 'private@example.com']);
        $result = localEndpointDispatch($this->endpoints, 'submit', $this->fixture, $body, $cookie);

        expect($result->status)->toBe(200);
        expect($result->body['status'])->toBe('accepted');
        expect(json_encode($result->body, JSON_THROW_ON_ERROR))->not->toContain('private@example.com');

        $again = localEndpointDispatch($this->endpoints, 'submit', $this->fixture, $body, $cookie);

        expect($again->body['status'])->toBe('accepted');

        $table = LocalInboxSchema::table($this->tables);

        expect($this->db->scalar("SELECT COUNT(*) FROM `{$table}`"))->toBe('1');

        $poll = localEndpointDispatch($this->endpoints, 'result', $this->fixture, http_build_query(['receipt' => $result->body['receipt']], '', '&', PHP_QUERY_RFC3986), $cookie);

        expect($poll->body['status'])->toBe('accepted');

        $detail = (new LocalInboxReader($this->db, $this->tables))->detail(get_current_blog_id(), $result->body['request_id'], time());

        expect($detail['answers'][0]['value'])->toBe('private@example.com');
        expect($http)->toBe(0);
    } finally {
        remove_filter('pre_http_request', $spy);
    }
});

it('rejects result tokens in another browser scope', function(): void {
    $boot = localEndpointDispatch($this->endpoints, 'prepare', $this->fixture);
    $body = localEndpointFormBody($boot->body['html'], ['email' => 'private@example.com']);
    $result = localEndpointDispatch($this->endpoints, 'submit', $this->fixture, $body, $boot->browserCookie());
    $other = localEndpointDispatch($this->endpoints, 'prepare', $this->fixture);
    $denied = localEndpointDispatch($this->endpoints, 'result', $this->fixture, http_build_query(['receipt' => $result->body['receipt']], '', '&', PHP_QUERY_RFC3986), $other->browserCookie());

    expect($denied->status)->toBe(403);
    expect($denied->body)->toBe(['code' => 'RESULT_UNAVAILABLE']);
});

it('rechecks routing and page access before returning controls', function(): void {
    $this->routes->save(get_current_blog_id(), false, 1);

    expect(localEndpointDispatch($this->endpoints, 'prepare', $this->fixture)->status)->toBe(403);

    $this->routes->save(get_current_blog_id(), true, 2);

    wp_update_post(['ID' => $this->fixture['page'], 'post_status' => 'private']);

    $response = localEndpointDispatch($this->endpoints, 'prepare', $this->fixture);

    expect($response->status)->toBe(403);
    expect($response->browserCookie())->toBeNull();
    expect($response->body)->not->toHaveKey('html');
});

it('rejects GET cross-origin bootstrap and compressed submission', function(): void {
    expect(localEndpointDispatch($this->endpoints, 'prepare', $this->fixture, serverChanges: ['REQUEST_METHOD' => 'GET'])->status)->toBe(405);
    expect(localEndpointDispatch($this->endpoints, 'prepare', $this->fixture, serverChanges: ['HTTP_ORIGIN' => 'https://untrusted.example'])->status)->toBe(403);
    expect(localEndpointDispatch($this->endpoints, 'submit', $this->fixture, serverChanges: ['HTTP_CONTENT_ENCODING' => 'gzip'])->status)->toBe(415);

    $table = LocalInboxSchema::table($this->tables);

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$table}`"))->toBe('0');
});

it('rejects a forged nonce without storing answers', function(): void {
    $boot = localEndpointDispatch($this->endpoints, 'prepare', $this->fixture);
    $body = localEndpointFormBody($boot->body['html'], ['email' => 'private@example.com']);
    $body = preg_replace('/(_wpnonce=)[^&]*/', '${1}forged', $body);
    $response = localEndpointDispatch($this->endpoints, 'submit', $this->fixture, $body, $boot->browserCookie());

    expect($response->status)->toBe(403);

    $table = LocalInboxSchema::table($this->tables);

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$table}`"))->toBe('0');
});

it('binds return messages to the correct placement and browser', function(): void {
    $oldGet = $_GET;
    $oldCookies = $_COOKIE;

    try {
        $placement = $this->fixture['reader']->resolve(get_current_blog_id(), $this->fixture['page'], $this->fixture['id']);

        expect($placement)->not->toBeNull();

        $placement->block['attrs']['successMessage'] = 'Saved at this form.';
        $cookie = $this->runtime->handler->bootstrap('POST', handlerTestOrigin(), $this->fixture['page'], $this->fixture['id'], '', '127.0.0.1', time())->browserCookie();

        expect($cookie)->toBeString();

        $_COOKIE[WordPressSubmissionAccess::COOKIE_NAME] = $cookie;
        $url = PlacementReturn::url(new SubmissionHttpResponse(200, ['status' => 'accepted']), $this->fixture['page'], $this->fixture['id'], $cookie);

        expect($url)->toBeString();
        expect($url)->toEndWith('#fm-placement-'.$this->fixture['id']);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $_GET = $query;

        expect(PlacementReturn::message($placement))->toBe('Saved at this form.');

        $_GET['fm_result'] = 'unknown';

        expect(PlacementReturn::message($placement))->toBeNull();

        $_GET = $query;
        $_COOKIE[WordPressSubmissionAccess::COOKIE_NAME] = 'another-browser';

        expect(PlacementReturn::message($placement))->toBeNull();
    } finally {
        $_GET = $oldGet;
        $_COOKIE = $oldCookies;
    }
});

it('does not initialize forms whose submission destination is unavailable', function(): void {
    $this->routes->save(get_current_blog_id(), false, 1);

    $saved = $this->fixture['reader']->resolve(get_current_blog_id(), $this->fixture['page'], $this->fixture['id']);
    $presenter = new LocalPublicPresentation(fn(int $site): ?LocalSubmissionRoute => $this->routes->current($site));
    $html = $presenter->render($saved, 'en_US');

    expect(fieldRenderNodes($html, '//*[@data-fm-auto-form]')->length)->toBe(0);
    expect(fieldRenderNodes($html, '//fieldset[@disabled]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//input[@name="fm_context"]')->length)->toBe(0);
});