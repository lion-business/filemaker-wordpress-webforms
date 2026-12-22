<?php

declare(strict_types=1);

namespace FileMakerForms\Admin {

    use RuntimeException;

    function current_user_can(string $capability): bool
    {
        $GLOBALS['probe_permission_calls']++;

        return $capability === 'manage_options' && $GLOBALS['probe_allowed'];
    }

    function wp_verify_nonce(string $nonce, string $action): int|false
    {
        $GLOBALS['probe_nonce_calls']++;

        return $nonce === 'valid-nonce' && $action === 'filemaker_forms_sync' ? 2 : false;
    }

    function wp_unslash(string $value): string
    {
        return stripslashes($value);
    }

    function esc_html__(string $text, string $domain): string
    {
        return $text;
    }

    function wp_die(string $message, string $title, array $arguments): never 
    {
        throw new RuntimeException('PROBE_DENIED', $arguments['response']);
    }
}

namespace {

    use FileMakerForms\Admin\Admin;

    if (PHP_SAPI !== 'cli') {
        exit;
    }

    define('ABSPATH', dirname(__DIR__, 3).'/');

    spl_autoload_register(static function(string $class): void {
        $prefix = 'FileMakerForms\\';

        if (str_starts_with($class, $prefix)) {
            require ABSPATH.'src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        }
    });

    $input = json_decode($argv[1], true, 32, JSON_THROW_ON_ERROR);

    $_SERVER['REQUEST_METHOD'] = $input['method'];
    $_POST = $input['post'];
    $_GET = ['_wpnonce' => 'valid-nonce'];

    $GLOBALS['probe_allowed'] = $input['allowed'];
    $GLOBALS['probe_permission_calls'] = 0;
    $GLOBALS['probe_nonce_calls'] = 0;

    $status = 200;

    try {
        $class = new ReflectionClass(Admin::class);
        $class->getMethod('authorize')->invoke($class->newInstanceWithoutConstructor(), 'filemaker_forms_sync');

    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'PROBE_DENIED') {
            throw $e;
        }

        $status = $e->getCode();
    }

    echo json_encode(['status' => $status, 'permission_calls' => $GLOBALS['probe_permission_calls'], 'nonce_calls' => $GLOBALS['probe_nonce_calls']], JSON_THROW_ON_ERROR);
}