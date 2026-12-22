<?php

declare(strict_types=1);

use FileMakerForms\Admin\FormTargetPage;

it('rejects unauthorized target requests before opening storage', function(string $role, string $method, int $status): void {
    $oldUser = get_current_user_id();
    $oldServer = $_SERVER;
    $oldPost = $_POST;

    $handler = static function($message, $title, $args): never {
        throw new RuntimeException('TARGET_TEST_DENIED', (int) ($args['response'] ?? 500));
    };
    $filter = static fn(): Closure => $handler;

    add_filter('wp_die_handler', $filter, PHP_INT_MAX);

    try {
        wp_set_current_user($role === 'guest' ? 0 : wordpressAccessUser($role));
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST = ['_wpnonce' => 'invalid'];

        try {
            (new FormTargetPage())->render();
            throw new LogicException('Expected authorization rejection.');

        } catch (RuntimeException $error) {
            expect($error->getMessage())->toBe('TARGET_TEST_DENIED');
            expect($error->getCode())->toBe($status);
        }
    } finally {
        remove_filter('wp_die_handler', $filter, PHP_INT_MAX);
        wp_set_current_user($oldUser);
        $_SERVER = $oldServer;
        $_POST = $oldPost;
    }
})->with([
    'guest' => ['guest', 'GET', 403],
    'editor' => ['editor', 'GET', 403],
    'invalid nonce' => ['administrator', 'POST', 403],
    'unsupported method' => ['administrator', 'PUT', 405]
]);