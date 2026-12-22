<?php

declare(strict_types=1);

namespace FileMakerForms\Admin;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Submission\FileMakerDeliveryService;
use FileMakerForms\Submission\FileMakerJournal;
use RuntimeException;
use stdClass;
use Throwable;

defined('ABSPATH') || exit;

final class SubmissionJournalPage
{
    public const ACTION = 'filemaker_forms_journal_resend';

    public function prepare(): void
    {
        if (!current_user_can('manage_options') || is_multisite()) {
            wp_die('', '', ['response' => 403]);
        }

        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if (!in_array($method, ['GET', 'POST'], true)) {
            wp_die('', '', ['response' => 405]);
        }

        if (!headers_sent()) {
            nocache_headers();
        }

        if ($method !== 'POST') {
            return;
        }

        $nonce = $_POST['_wpnonce'] ?? null;
        $requestId = $_POST['request_id'] ?? null;

        if (!is_string($nonce) || strlen($nonce) > 128 || !in_array(wp_verify_nonce(wp_unslash($nonce), self::ACTION), [1, 2], true)) {
            wp_die('', '', ['response' => 403]);
        }

        if ($_FILES !== [] || !is_string($requestId) || !CanonicalFormRecord::isUuid($requestId)) {
            wp_die('', '', ['response' => 400]);
        }

        global $wpdb;

        $db = new CatalogueConnection();

        try {
            (new FileMakerDeliveryService($db, new CatalogueTables($wpdb->prefix), wp_salt('auth')))->resend(get_current_blog_id(), $requestId, time());

        } catch (Throwable) {
            wp_die(esc_html__('Resend is unavailable. Check expiry, the original destination and its current connection settings.', 'filemaker-forms'), '', ['response' => 409]);

        } finally {
            $db->close();
        }

        $url = add_query_arg('entry', $requestId, SettingsNavigation::url('inbox'));

        if (!wp_safe_redirect($url, 303)) {
            wp_die('', '', ['response' => 500]);
        }

        exit;
    }

    public function render(): void
    {
        $this->prepare();
        $db = null;

        try {
            $pageText = $_GET['journal_page'] ?? '1';
            $selected = $_GET['entry'] ?? '';
            $formId = $_GET['journal_form'] ?? '';
            $state = $_GET['journal_status'] ?? '';
            $days = $_GET['journal_days'] ?? 'all';

            if (!is_string($pageText) || preg_match('/^[1-9][0-9]{0,3}$/D', $pageText) !== 1 || !is_string($selected) || ($selected !== '' && !CanonicalFormRecord::isUuid($selected)) || !is_string($formId)
                || ($formId !== '' && !CanonicalFormRecord::isUuid($formId)) || !is_string($state) || ($state !== '' && !in_array($state, FileMakerJournal::STATES, true)) || !is_string($days)
                || !in_array($days, ['all', '7', '30', '90'], true)) { 
                throw new RuntimeException('JOURNAL_QUERY_INVALID');
            }

            global $wpdb;

            $db = new CatalogueConnection();
            $journal = new FileMakerJournal($db, new CatalogueTables($wpdb->prefix), wp_salt('auth'));
            $now = time();
            $journal->cleanup($now);
            $page = (int) $pageText;
            $since = $days === 'all' ? 0 : max(0, $now - (int) $days * DAY_IN_SECONDS);
            $rows = $journal->listing(get_current_blog_id(), $page, $now, $formId, $state, $since);
            $forms = $journal->forms(get_current_blog_id(), $now);
            $entry = $selected === '' ? null : $journal->find(get_current_blog_id(), $selected);
            $answers = [];
            $history = [];
            $answersRetained = false;

            if ($entry !== null) {
                if ((int) $entry['answer_expires_at'] > $now && $entry['payload_json'] !== '') {
                    $payload = json_decode((string) $entry['payload_json'], false, 64, JSON_THROW_ON_ERROR);

                    if (!$payload instanceof stdClass || !is_string($payload->envelope ?? null) || !(($payload->labels ?? null) instanceof stdClass)) {
                        throw new RuntimeException('JOURNAL_PAYLOAD_INVALID');
                    }

                    $submission = json_decode($payload->envelope, false, 64, JSON_THROW_ON_ERROR);

                    if (!$submission instanceof stdClass || !(($submission->values ?? null) instanceof stdClass)) {
                        throw new RuntimeException('JOURNAL_PAYLOAD_INVALID');
                    }

                    foreach (get_object_vars($submission->values) as $key => $value) {
                        $label = $payload->labels->{$key} ?? (string) $key;

                        if (!is_string($label)) {
                            throw new RuntimeException('JOURNAL_PAYLOAD_INVALID');
                        }

                        $answers[] = ['label' => $label, 'value' => is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
                    }

                    $answersRetained = true;
                }

                $attempts = json_decode((string) $entry['attempt_history'], false, 64, JSON_THROW_ON_ERROR);

                if (!is_array($attempts) || !array_is_list($attempts)) {
                    throw new RuntimeException('JOURNAL_HISTORY_INVALID');
                }

                foreach ($attempts as $attempt) {
                    if (!$attempt instanceof stdClass || !is_int($attempt->at ?? null) || !is_string($attempt->status ?? null) || !is_string($attempt->code ?? null)) {
                        throw new RuntimeException('JOURNAL_HISTORY_INVALID');
                    }

                    $history[] = ['at' => gmdate('Y-m-d H:i:s', $attempt->at), 'status' => $this->status($attempt->status), 'code' => $attempt->code];
                }
            }

            $baseUrl = add_query_arg(['journal_form' => $formId, 'journal_status' => $state, 'journal_days' => $days, 'journal_page' => $page], SettingsNavigation::url('inbox'));
            $statuses = [];

            foreach (FileMakerJournal::STATES as $value) {
                $statuses[$value] = $this->status($value);
            }

            $status = fn(string $value): string => $this->status($value);

            require __DIR__.'/Views/submission-journal.php';

        } catch (Throwable) {
            echo '<div class="notice notice-error" role="alert"><p>'.esc_html__('The submission journal could not be loaded. Check the filters and database installation.', 'filemaker-forms').'</p></div>';

        } finally {
            $db?->close();

        }
    }

    private function status(string $state): string
    {
        return match ($state) {
            'pending' => __('Pending', 'filemaker-forms'),
            'sending' => __('In progress / outcome unconfirmed', 'filemaker-forms'),
            'delivered' => __('Delivered', 'filemaker-forms'),
            'not_sent' => __('Not sent', 'filemaker-forms'),
            'rejected' => __('Rejected', 'filemaker-forms'),
            'script_issue' => __('Record created with script issue', 'filemaker-forms'),
            default => __('Outcome unknown', 'filemaker-forms')
        };
    }
}