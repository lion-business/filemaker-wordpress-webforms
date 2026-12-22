<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\LocalInboxPolicy;
use FileMakerForms\Submission\LocalInboxReader;
use FileMakerForms\Submission\LocalInboxSchema;
use FileMakerForms\Submission\LocalInboxStore;
use FileMakerForms\Submission\LocalSubmissionBridge;
use FileMakerForms\Submission\LocalSubmissionRoute;
use FileMakerForms\Submission\SubmissionAdmissionStore;
use FileMakerForms\Submission\SubmissionBrowserScope;
use FileMakerForms\Submission\SubmissionContextToken;
use FileMakerForms\Submission\SubmissionDeliveryCoordinator;
use FileMakerForms\Submission\SubmissionRatePolicy;
use FileMakerForms\Submission\SubmissionReceiptToken;
use FileMakerForms\Submission\SubmissionRequestHandler;
use FileMakerForms\Submission\SubmissionSchema;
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

    $_SERVER['HTTPS'] = 'on';

    wp_set_current_user(0);

    unset($_COOKIE[LOGGED_IN_COOKIE], $_COOKIE['wp-postpass_'.COOKIEHASH]);

    $GLOBALS['fm_access_test_posts'] = [];
    $GLOBALS['fm_access_test_users'] = [];

    $this->form = editorProjectionRecord(state: 'active');
    $this->fixture = publicPlacementFixture(placementTestContent(), fn(string $id) => $this->form);
    $this->site = get_current_blog_id();
    $this->now = time();
    $this->secret = str_repeat('k', 32);
    $this->tables = new SubmissionTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();

    LocalInboxSchema::install($this->db, $this->tables);
    SubmissionSchema::install($this->db, $this->tables);

    $this->route = new LocalSubmissionRoute($this->site, 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 1, new LocalInboxPolicy(90));
    $this->bridge = new LocalSubmissionBridge($this->fixture['reader'], new LocalInboxStore($this->db, $this->tables), fn(int $site) => $this->route, $this->secret, static fn(): int => time());
    $this->access = new WordPressSubmissionAccess(new SubmissionContextToken($this->secret), new SubmissionBrowserScope($this->secret));
    $this->admission = new SubmissionAdmissionStore($this->db, $this->tables, new SubmissionRatePolicy($this->secret));
    $this->delivery = new SubmissionDeliveryCoordinator($this->admission, $this->bridge, new SubmissionReceiptToken($this->secret), $this->secret);
    $this->handler = new SubmissionRequestHandler($this->access, $this->delivery, $this->admission, $this->bridge);
});

afterEach(function(): void {
    if (!isset($this->oldServer)) {
        return;
    }

    wp_set_current_user(0);

    foreach ($GLOBALS['fm_access_test_posts'] as $id) {
        wp_delete_post($id, true);
    }

    if (isset($this->tables, $this->db) && str_starts_with($this->tables->prefix, 'fmwt_')) {
        foreach ([LocalInboxSchema::table($this->tables), $this->tables->requests, $this->tables->limits] as $table) {
            $this->db->run("DROP TABLE IF EXISTS `{$table}`");
        }
    }

    $_SERVER = $this->oldServer;
    $_COOKIE = $this->oldCookies;

    wp_set_current_user($this->oldUser);

    if ($this->oldPost === null) {
        unset($GLOBALS['post']);
    } else {
        $GLOBALS['post'] = $this->oldPost;
    }
});

it('stores once through the existing handler and returns a scoped receipt', function(): void {
    $http = 0;
    $spy = static function($pre) use(&$http) {
        $http++;

        return new WP_Error('unexpected_http');
    };

    add_filter('pre_http_request', $spy);

    try {
        $deployment = $this->bridge->resolve($this->site, $this->fixture['page'], $this->fixture['id']);

        expect($deployment)->not->toBeNull();
        expect($deployment->context->placementId)->toBe($this->fixture['id']);
        expect($deployment->deployedKeys)->toBe(['email']);

        $boot = $this->handler->bootstrap('POST', handlerTestOrigin(), $this->fixture['page'], $this->fixture['id'], '', '192.0.2.1', $this->now);

        expect($boot->status)->toBe(200);

        $cookie = $boot->browserCookie();

        expect($cookie)->toBeString();

        $submitted = handlerTestSubmit($this->handler, $deployment, $cookie, $boot->body);

        expect($submitted->status)->toBe(200);

        $receipt = $this->handler->receipt('POST', '', $submitted->body['receipt'], $cookie, '192.0.2.1', time());

        expect($receipt->body['status'])->toBe('accepted');
        expect(json_encode($receipt->body, JSON_THROW_ON_ERROR))->not->toContain('private@example.com', 'destination', 'nonce');

        $again = handlerTestSubmit($this->handler, $deployment, $cookie, $boot->body);

        expect($again->status)->toBe(200);

        $table = LocalInboxSchema::table($this->tables);

        expect($this->db->scalar("SELECT COUNT(*) FROM `{$table}`"))->toBe('1');

        $detail = (new LocalInboxReader($this->db, $this->tables))->detail($this->site, 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', time());

        expect($detail['answers'][0]['value'])->toBe('private@example.com');
        expect($http)->toBe(0);
    } finally {
        remove_filter('pre_http_request', $spy);
    }
});

it('clears its previous destination when routing becomes unavailable', function(): void {
    expect($this->bridge->resolve($this->site, $this->fixture['page'], $this->fixture['id']))->not->toBeNull();

    $this->route = null;

    expect($this->bridge->resolve($this->site, $this->fixture['page'], $this->fixture['id']))->toBeNull();

    expect(fn() => $this->bridge->deliver('{}', 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 1))->toThrow(ContractViolation::class, 'SUBMISSION_UNAVAILABLE');

    $table = LocalInboxSchema::table($this->tables);

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$table}`"))->toBe('0');
});

it('rejects an old placement identity after a saved page edit', function(): void {
    $deployment = $this->bridge->resolve($this->site, $this->fixture['page'], $this->fixture['id']);
    $cookie = $this->access->newBrowserCookie($this->now);
    $render = $this->access->renderContext($deployment->form, $deployment->context, $cookie, $this->now);

    wp_update_post([
        'ID' => $this->fixture['page'],
        'post_content' => placementTestContent().'<!-- wp:paragraph --><p>Edited</p><!-- /wp:paragraph -->'
    ]);

    expect(handlerTestSubmit($this->handler, $deployment, $cookie, $render)->status)->toBe(403);

    $table = LocalInboxSchema::table($this->tables);

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$table}`"))->toBe('0');
});

it('rechecks page access and form availability before bootstrap', function(): void {
    wp_update_post(['ID' => $this->fixture['page'], 'post_status' => 'private']);

    $response = $this->handler->bootstrap('POST', handlerTestOrigin(), $this->fixture['page'], $this->fixture['id'], '', '192.0.2.1', $this->now);

    expect($response->status)->toBe(403);
    expect($response->browserCookie())->toBeNull();

    wp_update_post(['ID' => $this->fixture['page'], 'post_status' => 'publish']);

    $this->form = editorProjectionRecord(state: 'disabled');

    $response = $this->handler->bootstrap('POST', handlerTestOrigin(), $this->fixture['page'], $this->fixture['id'], '', '192.0.2.1', $this->now);

    expect($response->status)->toBe(403);
    expect($response->body)->toBe(['code' => 'FORM_UNAVAILABLE']);
});

it('rejects password forms before issuing submission credentials', function(): void {
    $definition = sourceImportDefinition();
    $definition->fields[] = (object) ['key' => 'password', 'type' => 'password', 'label' => (object) ['en_US' => 'Password']];

    $this->form = editorProjectionRecord($definition, state: 'active');

    $response = $this->handler->bootstrap('POST', handlerTestOrigin(), $this->fixture['page'], $this->fixture['id'], '', '192.0.2.1', $this->now);

    expect($response->status)->toBe(403);
    expect($response->body)->toBe(['code' => 'FORM_UNAVAILABLE']);
    expect($response->browserCookie())->toBeNull();
});

it('rejects mismatched site routing and forged placement identities', function(): void {
    $this->route = new LocalSubmissionRoute($this->site + 1, 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 1, new LocalInboxPolicy(90));

    expect($this->bridge->resolve($this->site, $this->fixture['page'], $this->fixture['id']))->toBeNull();
    expect($this->bridge->resolve($this->site, $this->fixture['page'], 'forged'))->toBeNull();

    $table = LocalInboxSchema::table($this->tables);

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$table}`"))->toBe('0');
});