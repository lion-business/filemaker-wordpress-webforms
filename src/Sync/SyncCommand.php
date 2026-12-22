<?php

namespace FileMakerForms\Sync;

use Closure;
use FileMakerForms\Support\SafeDiagnostics;
use FileMakerForms\Sync\DTOs\FormSyncResult;
use Throwable;
use WP_CLI;

defined('ABSPATH') || exit;

class SyncCommand
{
    /** @var Closure(): FormSyncResult */
    private Closure $synchronize;
    /** @var Closure(string): void */
    private Closure $success;
    /** @var Closure(string): void */
    private Closure $error;
    /**
     * @param null|Closure(): FormSyncResult $synchronize
     * @param null|Closure(string): void $success
     * @param null|Closure(string): void $error
     */
    public function __construct(?Closure $synchronize = null, ?Closure $success = null, ?Closure $error = null) 
    {
        $this->synchronize = $synchronize ?? static fn (): FormSyncResult => (new FormSynchronizer())->sync();
        $this->success = $success ?? static function(string $message): void {
            WP_CLI::success($message);
        };
        $this->error = $error ?? static function(string $message): void {
            WP_CLI::error($message);
        };
    }

    public function sync(): void
    {
        try {
            $result = ($this->synchronize)();
            
        } catch (Throwable) {
            $reference = (new SafeDiagnostics())->record('SYNC_FAILED');
            $message = 'Synchronization failed.';

            if ($reference !== null) {
                $message .= " Reference: {$reference}.";
            }

            ($this->error)($message);

            return;
        }

        ($this->success)($result->summary());
    }
}