<?php

declare(strict_types=1);

use FileMakerForms\Admin\ScriptSourcesPage;
use FileMakerForms\Catalogue\ScriptSourceAdminWorkflow;

beforeEach(function(): void {
    $this->oldUser = get_current_user_id();
    $this->oldServer = $_SERVER;
    $this->oldGet = $_GET;
    $this->oldPost = $_POST;
    $this->oldFiles = $_FILES;

    $GLOBALS['fm_access_test_users'] = [];

    $this->admin = wordpressAccessUser('administrator');
    wp_set_current_user($this->admin);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = [];
    $_POST = [];
    $_FILES = [];

    $this->factoryCalls = 0;

    $factory = function(): never {
        $this->factoryCalls++;

        throw new RuntimeException('UNEXPECTED_SOURCE_FACTORY');
    };

    $this->page = new ScriptSourcesPage($factory);
    $this->dieFilter = static fn(): Closure => static function($message, $title, $args): never {
        throw new RuntimeException('TEST_SOURCES_DENIED', (int) ($args['response'] ?? 500));
    };

    add_filter('wp_die_handler', $this->dieFilter, PHP_INT_MAX);
});

afterEach(function(): void {
    remove_filter('wp_die_handler', $this->dieFilter, PHP_INT_MAX);

    wp_set_current_user(0);
    foreach ($GLOBALS['fm_access_test_users'] as $id) {
        wp_delete_user($id);
    }

    wp_set_current_user($this->oldUser);

    $_SERVER = $this->oldServer;
    $_GET = $this->oldGet;
    $_POST = $this->oldPost;
    $_FILES = $this->oldFiles;
});

it('denies unauthorized users before constructing services', function(string $role): void {
    wp_set_current_user($role === 'guest' ? 0 : wordpressAccessUser($role));

    expect(fn() => $this->page->prepare())->toThrow(RuntimeException::class, 'TEST_SOURCES_DENIED', 403);
    expect($this->factoryCalls)->toBe(0);
})->with(['guest', 'editor']);

it('rejects unsupported methods before constructing services', function(): void {
    $_SERVER['REQUEST_METHOD'] = 'PUT';

    expect(fn() => $this->page->prepare())->toThrow(RuntimeException::class, 'TEST_SOURCES_DENIED', 405);
    expect($this->factoryCalls)->toBe(0);
});

it('rejects invalid action nonces before constructing services', function(string $intent): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['fm_intent' => $intent, '_wpnonce' => 'invalid'];

    expect(fn() => $this->page->prepare())->toThrow(RuntimeException::class, 'TEST_SOURCES_DENIED', 403);
    expect($this->factoryCalls)->toBe(0);
})->with(['save', 'sync', 'assistant']);

it('rejects unsupported operations before constructing services', function(string $intent): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['fm_intent' => $intent];

    expect(fn() => $this->page->prepare())->toThrow(RuntimeException::class, 'TEST_SOURCES_DENIED', 400);
    expect($this->factoryCalls)->toBe(0);
})->with(['unexpected', 'adopt', 'preview', 'apply', 'discard']);

it('does not accept a save nonce for sync', function(): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['fm_intent' => 'sync', '_wpnonce' => wp_create_nonce(ScriptSourceAdminWorkflow::ACTION)];

    expect(fn() => $this->page->prepare())->toThrow(RuntimeException::class, 'TEST_SOURCES_DENIED', 403);
    expect($this->factoryCalls)->toBe(0);
});

it('does not accept a save nonce for Assistant discovery', function(): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['fm_intent' => 'assistant', 'assistant_step' => 'files', '_wpnonce' => wp_create_nonce(ScriptSourceAdminWorkflow::ACTION)];

    expect(fn() => $this->page->prepare())->toThrow(RuntimeException::class, 'TEST_SOURCES_DENIED', 403);
    expect($this->factoryCalls)->toBe(0);
});