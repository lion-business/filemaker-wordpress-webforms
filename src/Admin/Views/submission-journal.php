<?php

declare(strict_types=1);

use FileMakerForms\Admin\SettingsNavigation;
use FileMakerForms\Admin\SubmissionJournalPage;

defined('ABSPATH') || exit;

/** @var list<array<string, mixed>> $rows */
/** @var list<array<string, mixed>> $forms */
/** @var array<string, mixed>|null $entry */
/** @var list<array{label: string, value: string}> $answers */
/** @var list<array{at: string, status: string, code: string}> $history */
/** @var array<string, string> $statuses */
/** @var Closure(string): string $status */
/** @var string $selected */
/** @var string $formId */
/** @var string $state */
/** @var string $days */
/** @var string $baseUrl */
/** @var int $page */
/** @var int $now */
/** @var bool $answersRetained */

$badge = static fn(string $value): string => match ($value) {
    'delivered' => 'fmforms-badge--success',
    'rejected' => 'fmforms-badge--danger',
    'pending' => 'fmforms-badge--neutral',
    default => 'fmforms-badge--warning'
};
?>
<section class="fmforms-journal" aria-label="<?= esc_attr__('Submission journal', 'filemaker-forms'); ?>">
    <form class="fmforms-journal-filters" method="get" action="<?= esc_url(admin_url('options-general.php')); ?>">
        <input type="hidden" name="page" value="<?= esc_attr(SettingsNavigation::SLUG); ?>">
        <input type="hidden" name="tab" value="inbox">
        <label for="fm-journal-form"><?= esc_html__('Form', 'filemaker-forms'); ?></label>
        <select id="fm-journal-form" name="journal_form">
            <option value=""><?= esc_html__('All forms', 'filemaker-forms'); ?></option>
            <?php foreach ($forms as $form): ?>
                <option value="<?= esc_attr((string) $form['form_id']); ?>" <?php selected($formId, (string) $form['form_id']); ?>><?= esc_html((string) $form['form_name']); ?></option>
            <?php endforeach; ?>
        </select>
        <label for="fm-journal-status"><?= esc_html__('Status', 'filemaker-forms'); ?></label>
        <select id="fm-journal-status" name="journal_status">
            <option value=""><?= esc_html__('All statuses', 'filemaker-forms'); ?></option>
            <?php foreach ($statuses as $value => $label): ?>
                <option value="<?= esc_attr($value); ?>" <?php selected($state, $value); ?>><?= esc_html($label); ?></option>
            <?php endforeach; ?>
        </select>
        <label for="fm-journal-days"><?= esc_html__('Date', 'filemaker-forms'); ?></label>
        <select id="fm-journal-days" name="journal_days">
            <option value="all" <?php selected($days, 'all'); ?>><?= esc_html__('All retained history', 'filemaker-forms'); ?></option>
            <option value="7" <?php selected($days, '7'); ?>><?= esc_html__('Last 7 days', 'filemaker-forms'); ?></option>
            <option value="30" <?php selected($days, '30'); ?>><?= esc_html__('Last 30 days', 'filemaker-forms'); ?></option>
            <option value="90" <?php selected($days, '90'); ?>><?= esc_html__('Last 90 days', 'filemaker-forms'); ?></option>
        </select>
        <button class="button" type="submit"><?= esc_html__('Filter', 'filemaker-forms'); ?></button>
        <a href="<?= esc_url(SettingsNavigation::url('inbox')); ?>"><?= esc_html__('Reset', 'filemaker-forms'); ?></a>
    </form>
    <div class="fmforms-journal-grid">
        <div class="fmforms-journal-list">
            <div class="fmforms-table-scroll fmforms-journal-scroll">
                <table class="widefat fmforms-journal-table">
                    <thead>
                        <tr>
                            <th scope="col"><?= esc_html__('Received - UTC', 'filemaker-forms'); ?></th>
                            <th scope="col"><?= esc_html__('Form', 'filemaker-forms'); ?></th>
                            <th scope="col"><?= esc_html__('Delivery', 'filemaker-forms'); ?></th>
                            <th scope="col"><?= esc_html__('Attempts', 'filemaker-forms'); ?></th>
                            <th scope="col"><?= esc_html__('Action', 'filemaker-forms'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_slice($rows, 0, 25) as $row): ?>
                            <tr<?php if ($selected === (string) $row['request_id']): ?> class="fmforms-journal-selected"<?php endif; ?>>
                                <td><?= esc_html(gmdate('Y-m-d H:i:s', (int) $row['received_at'])); ?></td>
                                <th scope="row"><?= esc_html((string) $row['form_name']); ?></th>
                                <td><span class="fmforms-badge <?= esc_attr($badge((string) $row['state'])); ?>"><?= esc_html($status((string) $row['state'])); ?></span></td>
                                <td><?= esc_html((string) $row['attempts']); ?></td>
                                <td>
                                    <a href="<?= esc_url(add_query_arg('entry', (string) $row['request_id'], $baseUrl).'#fmforms-journal-detail'); ?>"<?php if ($selected === (string) $row['request_id']): ?> aria-current="true"<?php endif; ?>>
                                        <?= $row['state'] === 'not_sent' && (int) $row['answer_expires_at'] > $now ? esc_html__('Review & resend', 'filemaker-forms') : esc_html__('View', 'filemaker-forms'); ?>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($rows === []): ?>
                            <tr><td colspan="5"><?= esc_html__('No submissions match these filters.', 'filemaker-forms'); ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <nav class="fmforms-pagination" aria-label="<?= esc_attr__('Journal pages', 'filemaker-forms'); ?>">
                <?php if ($page > 1): ?>
                    <a class="button" href="<?= esc_url(add_query_arg('journal_page', $page - 1, $baseUrl)); ?>"><?= esc_html__('Previous', 'filemaker-forms'); ?></a>
                <?php endif; ?>
                <?php if (count($rows) > 25 && $page < 9999): ?>
                    <a class="button" href="<?= esc_url(add_query_arg('journal_page', $page + 1, $baseUrl)); ?>"><?= esc_html__('Next', 'filemaker-forms'); ?></a>
                <?php endif; ?>
            </nav>
        </div>
        <section id="fmforms-journal-detail" class="fmforms-journal-detail" aria-labelledby="fmforms-journal-detail-title">
            <?php if ($entry === null): ?>
                <h2 id="fmforms-journal-detail-title"><?= esc_html__('Submission details', 'filemaker-forms'); ?></h2>
                <p><?= $selected === '' ? esc_html__('Choose View beside a submission.', 'filemaker-forms') : esc_html__('This submission is unavailable or its retention period has ended.', 'filemaker-forms'); ?></p>
            <?php else: ?>
                <div class="fmforms-journal-detail-heading">
                    <h2 id="fmforms-journal-detail-title"><?= esc_html((string) $entry['form_name']); ?></h2>
                    <span class="fmforms-badge <?= esc_attr($badge((string) $entry['state'])); ?>"><?= esc_html($status((string) $entry['state'])); ?></span>
                </div>
                <p class="fmforms-journal-receipt">
                    <span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
                    <?= esc_html__('Received by WordPress', 'filemaker-forms'); ?>
                </p>
                <p><?= esc_html__('FileMaker delivery:', 'filemaker-forms'); ?> <?= esc_html($status((string) $entry['state'])); ?></p>
                <h3><?= esc_html__('Answers', 'filemaker-forms'); ?></h3>
                <?php if ($answersRetained): ?>
                    <table class="widefat fmforms-answer-table">
                        <tbody>
                            <?php foreach ($answers as $answer): ?>
                                <tr>
                                    <th scope="row"><?= esc_html($answer['label']); ?></th>
                                    <td><?= esc_html($answer['value']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if ($answers === []): ?>
                                <tr><td><?= esc_html__('No submitted values.', 'filemaker-forms'); ?></td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <p><?= $entry['state'] === 'delivered' ? esc_html__('Answers removed after successful delivery.', 'filemaker-forms') : esc_html__('Answers are no longer retained.', 'filemaker-forms'); ?></p>
                <?php endif; ?>
                <h3><?= esc_html__('Attempt history - UTC', 'filemaker-forms'); ?></h3>
                <table class="widefat fmforms-history-table">
                    <tbody>
                        <?php foreach ($history as $attempt): ?>
                            <tr>
                                <th scope="row"><?= esc_html($attempt['at']); ?></th>
                                <td><?= esc_html($attempt['status']); ?><br><code><?= esc_html($attempt['code']); ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($history === []): ?>
                            <tr><td><?= esc_html__('No delivery attempts yet.', 'filemaker-forms'); ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
                <?php if ($entry['state'] === 'not_sent' && $answersRetained): ?>
                    <form method="post" action="<?= esc_url(SettingsNavigation::url('inbox')); ?>">
                        <?php wp_nonce_field(SubmissionJournalPage::ACTION, '_wpnonce', false); ?>
                        <input type="hidden" name="request_id" value="<?= esc_attr($selected); ?>">
                        <?php submit_button(__('Resend to original destination', 'filemaker-forms'), 'primary'); ?>
                    </form>
                <?php endif; ?>
                <details class="fmforms-journal-diagnostics">
                    <summary><?= esc_html__('Technical details', 'filemaker-forms'); ?></summary>
                    <p><?= esc_html__('Remote record ID:', 'filemaker-forms'); ?> <?= esc_html((string) $entry['record_id']); ?></p>
                    <p><?= esc_html__('Diagnostic code:', 'filemaker-forms'); ?> <code><?= esc_html((string) $entry['code']); ?></code></p>
                </details>
            <?php endif; ?>
        </section>
    </div>
    <p class="description"><?= esc_html__('Answers: up to 7 days. History: 90 days. Delivered answers are removed. Dates are shown in UTC.', 'filemaker-forms'); ?></p>
</section>