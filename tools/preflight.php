<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

$root = dirname(__DIR__);
$extensions = [];

foreach (['json', 'mbstring', 'dom', 'curl', 'openssl', 'sodium', 'mysqli'] as $extension) {
    $extensions[$extension] = extension_loaded($extension);
}

$packages = [];
$lockPath = $root.'/composer.lock';

if (is_file($lockPath)) {
    $lock = json_decode((string) file_get_contents($lockPath), true, 512, JSON_THROW_ON_ERROR);

    foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
        if (in_array($package['name'], ['pestphp/pest', 'opis/json-schema', 'phpstan/phpstan'], true)) {
            $packages[$package['name']] = [
                'version' => $package['version'],
                'php_requirement' => $package['require']['php'] ?? null
            ];
        }
    }
}

global $wp_version;

echo json_encode([
    'php' => PHP_VERSION,
    'extensions' => $extensions,
    'proc_open_available' => function_exists('proc_open'),
    'wordpress' => isset($wp_version) ? $wp_version : null,
    'multisite' => function_exists('is_multisite') ? is_multisite() : null,
    'composer_lock_present' => is_file($lockPath),
    'package_lock_present' => is_file($root.'/package-lock.json'),
    'locked_dev_packages' => $packages
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;