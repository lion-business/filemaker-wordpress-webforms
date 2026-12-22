<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Support\SafeDiagnostics;
use Throwable;

defined('ABSPATH') || exit;

final class LocalInboxMaintenance
{
    public const HOOK = 'filemaker_forms_local_inbox_cleanup';
    private const BATCH_SIZE = 500;
    private const MAX_BATCHES = 5;

    public function __construct(private ?LocalInboxStore $store = null) 
    {}

    public function register(): void
    {
        add_action('init', [$this, 'schedule']);
        add_action(self::HOOK, [$this, 'run']);
    }

    public function schedule(): void
    {
        if (!$this->ready()) {
            return;
        }

        if (wp_next_scheduled(self::HOOK) !== false) {
            return;
        }

        $scheduled = wp_schedule_event(time() + 60, 'hourly', self::HOOK, [], true);

        if ($scheduled !== true) {
            (new SafeDiagnostics())->record('INBOX_CLEANUP_SCHEDULE_FAILED');
        }
    }

    public function run(?int $now = null): void
    {
        if (!$this->ready()) {
            return;
        }

        try {
            $now ??= time();
            LocalInboxPolicy::assertClock($now);

            $store = $this->store;

            if ($store === null) {
                global $wpdb;

                $db = new CatalogueConnection();
                $store = new LocalInboxStore($db, new SubmissionTables($wpdb->prefix));

                if (get_option(LocalInboxBootstrap::OPTION) === LocalInboxBootstrap::VERSION) {
                    (new FileMakerJournal($db, new CatalogueTables($wpdb->prefix), wp_salt('auth')))->cleanup($now);
                }
            }

            for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
                $result = $store->cleanup($now, self::BATCH_SIZE);

                if ($result['erased'] < self::BATCH_SIZE && $result['purged'] < self::BATCH_SIZE) {
                    break;
                }
            }
        } catch (Throwable) {
            (new SafeDiagnostics())->record('INBOX_CLEANUP_FAILED');
        }
    }

    public static function deactivate(): void
    {
        $cleared = wp_clear_scheduled_hook(self::HOOK, [], true);

        if (is_wp_error($cleared)) {
            (new SafeDiagnostics())->record('INBOX_CLEANUP_UNSCHEDULE_FAILED');
        }
    }

    private function ready(): bool
    {
        return !is_multisite() && in_array(get_option(LocalInboxBootstrap::OPTION), ['1', '2', LocalInboxBootstrap::VERSION], true);
    }
}