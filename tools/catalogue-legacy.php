<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueBootstrap;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\LegacyCacheMigration;
use FileMakerForms\Catalogue\WordPressCatalogueStore;
use FileMakerForms\Contracts\ContractViolation;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
    exit;
}

require_once dirname(__DIR__).'/vendor/autoload.php';

spl_autoload_register(static function(string $class): void {
    $prefix = 'FileMakerForms\\';

    if (str_starts_with($class, $prefix)) {
        require_once dirname(__DIR__).'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    }
});

try {
    if (is_multisite()) {
        throw new RuntimeException('CATALOGUE_MULTISITE_UNSUPPORTED');
    }

    global $wpdb;

    $tables = new CatalogueTables($wpdb->prefix);
    $db = new CatalogueConnection();
    $store = new WordPressCatalogueStore($db, $tables);
    $migration = new LegacyCacheMigration($store, static fn(): string => wp_generate_uuid4());
    $command = $args[0] ?? '';

    if ($command === 'install') {
        CatalogueBootstrap::install();
        $output = ['schema' => 'verified'];

    } elseif ($command === 'create' && count($args) === 2) {
        $id = wp_generate_uuid4();
        $store->createSource($id, 'Legacy cache', $args[1]);

        $output = ['source_id' => $id, 'generation' => 0];

    } elseif ($command === 'preview' && count($args) === 2) {
        $plan = $migration->preview($args[1]);

        $output = [
            'source_id' => $args[1],
            'generation' => $plan['generation'],
            'digest' => $plan['digest'],
            'forms' => count($plan['bindings'])
        ];

    } elseif ($command === 'apply' && count($args) === 4 && ctype_digit($args[2]) && preg_match('/^[a-f0-9]{64}$/D', $args[3]) === 1) {
        $output = $migration->apply($args[1], (int) $args[2], $args[3]);
    } else {
        throw new RuntimeException('Use install; create LOCALE; preview SOURCE_UUID; apply SOURCE_UUID GENERATION DIGEST.');
    }

    WP_CLI::line(json_encode($output, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
} catch (Throwable $e) {
    $message = $e instanceof ContractViolation ? $e->reason : 'CATALOGUE_OPERATION_FAILED';

    if ($e->getMessage() === 'CATALOGUE_COMMIT_UNCONFIRMED') {
        $message = 'CATALOGUE_COMMIT_UNCONFIRMED: inspect the source generation and records before any retry.';
    }

    WP_CLI::error($message);
}