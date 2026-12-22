<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Presentation\WordPressSavedPlacementReader;

defined('ABSPATH') || exit;

final class LocalSubmissionRuntime
{
    public LocalSubmissionBridge|FileMakerSubmissionBridge $bridge;
    public SubmissionRequestHandler $handler;

    public function __construct(CatalogueConnection $db, SubmissionTables $tables, WordPressSavedPlacementReader $placements, string $secret, ?FileMakerSubmissionBridge $fileMaker = null)
    {
        $routes = new LocalRoutingStore($db, $tables);

        $this->bridge = $fileMaker ?? new LocalSubmissionBridge($placements, new LocalInboxStore($db, $tables), static fn(int $site): ?LocalSubmissionRoute => $routes->current($site), $secret,
            static fn(): int => time());

        $store = new SubmissionAdmissionStore($db, $tables, new SubmissionRatePolicy($secret));
        $access = new WordPressSubmissionAccess(new SubmissionContextToken($secret), new SubmissionBrowserScope($secret));
        $delivery = new SubmissionDeliveryCoordinator($store, $this->bridge, new SubmissionReceiptToken($secret), $secret);

        $this->handler = new SubmissionRequestHandler($access, $delivery, $store, $this->bridge);
    }

    public static function fromWordPress(): self
    {
        global $wpdb;

        $db = new CatalogueConnection();
        $tables = new SubmissionTables($wpdb->prefix);
        $placements = new WordPressSavedPlacementReader();
        $secret = wp_salt('auth');
        $delivery = new FileMakerDeliveryService($db, new CatalogueTables($wpdb->prefix), $secret);

        return new self($db, $tables, $placements, $secret, new FileMakerSubmissionBridge($placements, $delivery));
    }
}