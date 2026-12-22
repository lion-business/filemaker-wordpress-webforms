<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

if (getenv('FM_FORMS_ALLOW_DB_TESTS') !== '1') {
    throw new RuntimeException('FM_FORMS_ALLOW_DB_TESTS must be set to 1.');
}

$root = getenv('FM_FORMS_TEST_WP_ROOT');

if (!is_string($root) || $root === '') {
    throw new RuntimeException('FM_FORMS_TEST_WP_ROOT is missing.');
}

$root = rtrim($root, '/');

if (!is_readable($root.'/wp-load.php')) {
    throw new RuntimeException('FM_FORMS_TEST_WP_ROOT does not contain a readable wp-load.php.');
}

$expectedDb = getenv('FM_FORMS_TEST_DB_NAME');

if (!is_string($expectedDb) || $expectedDb === '') {
    throw new RuntimeException('FM_FORMS_TEST_DB_NAME is missing.');
}

if (!defined('ABSPATH')) {
    define('ABSPATH', $root.'/');
}

if (realpath(ABSPATH) !== realpath($root)) {
    throw new RuntimeException('ABSPATH points outside the configured WordPress test installation. Check its definition in tests/Pest.php.');
}

$fullWordPress = getenv('FM_FORMS_TEST_FULL_WP') === '1';

if (!defined('SHORTINIT')) {
    define('SHORTINIT', !$fullWordPress);
}

if (SHORTINIT !== !$fullWordPress) {
    throw new RuntimeException('WordPress bootstrap mode does not match the requested test suite.');
}

if ($fullWordPress && !defined('DISABLE_WP_CRON')) {
    define('DISABLE_WP_CRON', true);
}

require_once $root.'/wp-load.php';

if (!defined('DB_NAME') || DB_NAME !== $expectedDb) {
    throw new RuntimeException('WordPress DB_NAME does not match FM_FORMS_TEST_DB_NAME. Use a separately configured test installation.');
}

require_once dirname(__DIR__, 2).'/vendor/autoload.php';