<?php
declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Submission\SubmissionAdmissionStore;
use FileMakerForms\Submission\SubmissionBrowserScope;
use FileMakerForms\Submission\SubmissionContextToken;
use FileMakerForms\Submission\SubmissionDeliveryCoordinator;
use FileMakerForms\Submission\SubmissionDeployment;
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

    $_SERVER['HTTPS'] = 'on';
    wp_set_current_user(0);

    unset($_COOKIE[LOGGED_IN_COOKIE], $_COOKIE['wp-postpass_'.COOKIEHASH]);

    $GLOBALS['fm_access_test_posts'] = [];
    $GLOBALS['fm_access_test_users'] = [];

    $this->tables = new SubmissionTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();
    SubmissionSchema::install($this->db, $this->tables);
    $this->store = admissionTestStore($this->db, $this->tables);

    $secret = str_repeat('k', 32);

    $this->access = new WordPressSubmissionAccess(new SubmissionContextToken($secret), new SubmissionBrowserScope($secret));
    $this->destination = new RecordingSubmissionDestination();
    $this->delivery = new SubmissionDeliveryCoordinator($this->store, $this->destination, new SubmissionReceiptToken($secret), $secret);
    $this->resolver = new StaticSubmissionDeploymentResolver();
    $form = contextTestForm();

    $context = contextTestPlacement($form, ['siteId' => get_current_blog_id(), 'pageId' => wordpressAccessPost()]);

    $this->deployment = new SubmissionDeployment($form, $context, ['email'], 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 1, 'en_US');
    $this->resolver->deployment = $this->deployment;

    $this->handler = new SubmissionRequestHandler($this->access, $this->delivery, $this->store, $this->resolver);

    $this->now = time();
    $this->origin = handlerTestOrigin();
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
        foreach ([$this->tables->requests, $this->tables->limits] as $table) {
            $this->db->run("DROP TABLE IF EXISTS `{$table}`");
        }
    }

    $_SERVER = $this->oldServer;
    $_COOKIE = $this->oldCookies;
    wp_set_current_user($this->oldUser);

    if (isset($this->db)) {
        $this->db->close();
    }
});

it('bootstraps a private cookie then submits and reads a scoped receipt', function(): void {
    $d = $this->deployment;

    $boot = $this->handler->bootstrap('POST', $this->origin, $d->context->pageId, $d->context->placementId, '', '192.0.2.1', $this->now);

    expect($boot->status)->toBe(200);

    $cookie = $boot->browserCookie();
    expect($cookie)->toBeString();
    expect($boot->cookieOptions()['secure'])->toBeTrue();
    expect($boot->cookieOptions()['httponly'])->toBeTrue();
    expect(array_keys($boot->body))->toBe(['context', 'nonce', 'expires']);

    expect(json_encode($boot, JSON_THROW_ON_ERROR))->not->toContain($cookie);

    expect($boot->headers['Cache-Control'])->toContain('no-store');

    $submitted = handlerTestSubmit($this->handler, $d, $cookie, $boot->body);

    expect($submitted->status)->toBe(200);
    expect($this->destination->calls)->toHaveCount(1);

    $receipt = $this->handler->receipt('POST', '', $submitted->body['receipt'], $cookie, '192.0.2.1', time());

    expect($receipt->body)->toBe(['request_id' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', 'status' => 'accepted']);
    expect(json_encode($receipt->body, JSON_THROW_ON_ERROR))->not->toContain('private@example.com', 'destination', 'nonce');

    $again = handlerTestSubmit($this->handler, $d, $cookie, $boot->body);

    expect($again->status)->toBe(200);
    expect($this->destination->calls)->toHaveCount(1);
});

it('keeps an existing browser identity during bootstrap refresh', function(): void {
    $d = $this->deployment;
    $cookie = $this->access->newBrowserCookie($this->now);

    $boot = $this->handler->bootstrap('POST', $this->origin, $d->context->pageId, $d->context->placementId, $cookie, '192.0.2.1', $this->now);

    expect($boot->status)->toBe(200);
    expect($boot->browserCookie())->toBeNull();

    expect(handlerTestSubmit($this->handler, $d, $cookie, $boot->body)->status)->toBe(200);
});

it('denies bootstrap without a matching origin', function(string $origin): void {
    $d = $this->deployment;
    $r = $this->handler->bootstrap('POST', $origin, $d->context->pageId, $d->context->placementId, '', '192.0.2.1', $this->now);

    expect($r->status)->toBe(403);
    expect($r->body)->toBe(['code' => 'ORIGIN_DENIED']);
    expect($r->browserCookie())->toBeNull();
    expect($this->resolver->calls)->toBe(0);
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->limits}`"))->toBe('0');
})->with(['', 'null', 'https://attacker.invalid', 'https://user:pass@attacker.invalid', "https://attacker.invalid\r\n"]);

it('rejects GET and insecure transport before reading the body or resolving a deployment', function(): void {
    $d = $this->deployment;
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, '{}');
    rewind($stream);

    try {
        $get = $this->handler->submit('GET', '', 'application/json', $stream, $d->context->pageId, $d->context->placementId, '', '192.0.2.1', $this->now);

        expect($get->status)->toBe(405);
        expect($get->headers['Allow'])->toBe('POST');
        expect(ftell($stream))->toBe(0);

        $_SERVER['HTTPS'] = 'off';
        $_SERVER['SERVER_PORT'] = '80';

        $post = $this->handler->submit('POST', '', 'application/json', $stream, $d->context->pageId, $d->context->placementId, '', '192.0.2.1', $this->now);

        expect($post->body)->toBe(['code' => 'HTTPS_REQUIRED']);
        expect(ftell($stream))->toBe(0);
    } finally {
        fclose($stream);
    }

    expect($this->resolver->calls)->toBe(0);
    expect($this->destination->calls)->toBe([]);
});

it('blocks malformed submissions before a destination call and still counts entry attempts', function(array $changes, int $status): void {
    $d = $this->deployment;
    $boot = $this->handler->bootstrap('POST', $this->origin, $d->context->pageId, $d->context->placementId, '', '192.0.2.1', $this->now);
    $response = handlerTestSubmit($this->handler, $d, $boot->browserCookie(), $boot->body, $changes);

    expect($response->status)->toBe($status);
    expect($response->headers['Cache-Control'])->toContain('no-store');
    expect($this->destination->calls)->toBe([]);
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->requests}`"))->toBe('0');
    expect($this->db->scalar("SELECT SUM(attempts) FROM `{$this->tables->limits}`"))->toBe('4');
})->with([
    [['fm_honeypot' => 'bot'], 400],
    [['_wpnonce' => 'forged'], 403],
    [['fm_context' => 'forged'], 403],
    [['layout' => 'private-layout'], 400],
    [['values' => (object) ['email' => 'invalid']], 400]
]);

it('throttles before consuming a repeated malformed body', function(): void {
    $d = $this->deployment;
    $store = new SubmissionAdmissionStore($this->db, $this->tables, new SubmissionRatePolicy(str_repeat('k', 32), entryPeerLimit: 1));
    $handler = new SubmissionRequestHandler($this->access, $this->delivery, $store, $this->resolver);

    $stream = fopen('php://temp', 'w+');
    fwrite($stream, '{}');
    rewind($stream);

    try {
        $first = $handler->submit('POST', '', 'application/json', $stream, $d->context->pageId, $d->context->placementId, '', '192.0.2.1', $this->now);

        expect($first->status)->toBe(400);
        rewind($stream);

        $next = $handler->submit('POST', '', 'application/json', $stream, $d->context->pageId, $d->context->placementId, '', '192.0.2.1', $this->now);

        expect($next->status)->toBe(429);
        expect($next->headers['Retry-After'])->toBe('300');
        expect(ftell($stream))->toBe(0);
    } finally {
        fclose($stream);
    }

    expect($this->resolver->calls)->toBe(0);
    expect($this->destination->calls)->toBe([]);
});

it('rechecks page access and saved placement availability on submission', function(string $change): void {
    $d = $this->deployment;
    $boot = $this->handler->bootstrap('POST', $this->origin, $d->context->pageId, $d->context->placementId, '', '192.0.2.1', $this->now);

    if ($change === 'private') {
        wp_update_post(['ID' => $d->context->pageId, 'post_status' => 'private']);
    }

    if ($change === 'removed') {
        $this->resolver->deployment = null;
    }

    if ($change === 'disabled') {
        $form = contextTestForm(['state' => 'disabled']);
        $ctx = contextTestPlacement($form, ['siteId' => get_current_blog_id(), 'pageId' => $d->context->pageId]);

        $this->resolver->deployment = new SubmissionDeployment($form, $ctx, ['email'], $d->destinationId, 1, 'en_US');
    }

    $r = handlerTestSubmit($this->handler, $d, $boot->browserCookie(), $boot->body);

    expect($r->status)->toBe(403);
    expect($this->destination->calls)->toBe([]);
})->with(['private', 'removed', 'disabled']);

it('does not refresh a missing cookie during submission or permit another browser receipt', function(): void {
    $deployment = $this->deployment;
    $bootstrap = $this->handler->bootstrap('POST', $this->origin, $deployment->context->pageId, $deployment->context->placementId, '', '192.0.2.1', $this->now);

    expect($bootstrap->status)->toBe(200);

    $render = $bootstrap->body;
    $cookie = $bootstrap->browserCookie();

    expect($render)->toBeArray()->toHaveKeys(['context', 'nonce', 'expires']);
    expect($cookie)->toBeString();

    $denied = handlerTestSubmit($this->handler, $deployment, '', $render);

    expect($denied->status)->toBe(403);
    expect($denied->browserCookie())->toBeNull();
    expect($this->destination->calls)->toBe([]);

    $submitted = handlerTestSubmit($this->handler, $deployment, $cookie, $render);

    expect($submitted->status)->toBe(200);
    expect($submitted->body)->toHaveKey('receipt');
    expect($this->destination->calls)->toHaveCount(1);

    $otherCookie = $this->access->newBrowserCookie($this->now);
    $receipt = $this->handler->receipt('POST', '', $submitted->body['receipt'], $otherCookie, '192.0.2.1', time());

    expect($receipt->status)->toBe(403);
    expect($receipt->body)->toBe(['code' => 'RESULT_UNAVAILABLE']);
});

it('returns a generic error when storage is unavailable', function(): void {
    $d = $this->deployment;
    $this->db->run("DROP TABLE `{$this->tables->requests}`");
    $r = $this->handler->bootstrap('POST', $this->origin, $d->context->pageId, $d->context->placementId, '', '192.0.2.1', $this->now);

    expect($r->status)->toBe(503);
    expect($r->body)->toBe(['code' => 'SERVICE_UNAVAILABLE']);
    expect($r->browserCookie())->toBeNull();
    expect($this->destination->calls)->toBe([]);
});

it('rejects content encoding before reading a compressed body', function(): void {
    $d = $this->deployment;
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, 'compressed');
    rewind($stream);

    try {
        $r = $this->handler->submit('POST', '', 'application/json', $stream, $d->context->pageId, $d->context->placementId, '', '192.0.2.1', $this->now, 'gzip');

        expect($r->status)->toBe(415);
        expect(ftell($stream))->toBe(0);
        expect($this->resolver->calls)->toBe(0);
        expect($this->destination->calls)->toBe([]);
    } finally {
        fclose($stream);
    }
});