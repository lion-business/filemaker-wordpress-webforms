<?php

declare(strict_types=1);

use FileMakerForms\Admin\SettingsNavigation;

beforeEach(function(): void {
    require_once ABSPATH.'wp-admin/includes/template.php';
});

function submissionJournalView(array $changes = []): string
{
    $id = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $row = ['request_id' => $id,
        'form_id' => $id,
        'form_name' => 'Contact',
        'state' => 'not_sent',
        'attempts' => 1,
        'received_at' => time(),
        'answer_expires_at' => time() + 3600,
        'record_id' => '',
        'code' => 'CONNECTION_FAILED'
    ];

    $data = array_replace([
        'rows' => [$row],
        'forms' => [['form_id' => $id, 'form_name' => 'Contact']],
        'entry' => $row,
        'answers' => [['label' => 'Email', 'value' => 'user@example.test']],
        'history' => [['at' => '2026-11-27 12:00:00', 'status' => 'Not sent', 'code' => 'CONNECTION_FAILED']],
        'statuses' => ['not_sent' => 'Not sent', 'delivered' => 'Delivered'],
        'status' => static fn(string $value): string => $value,
        'selected' => $id,
        'formId' => $id,
        'state' => 'not_sent',
        'days' => '7',
        'baseUrl' => add_query_arg(['journal_form' => $id, 'journal_status' => 'not_sent', 'journal_days' => '7', 'journal_page' => 2], SettingsNavigation::url('inbox')),
        'page' => 2,
        'now' => time(),
        'answersRetained' => true
    ], $changes);

    ob_start();

    try {
        (static function(array $variables): void {
            extract($variables, EXTR_SKIP);
            require dirname(__DIR__, 2).'/src/Admin/Views/submission-journal.php';
        })($data);

        return (string) ob_get_contents();

    } finally {
        ob_end_clean();
    }
}

it('preserves filters in selection links and resets pagination when filtering', function(): void {
    $html = submissionJournalView();
    $link = fieldRenderNodes($html, '//a[@aria-current="true"]')->item(0)?->getAttribute('href');

    parse_str((string) parse_url((string) $link, PHP_URL_QUERY), $query);

    expect($query['journal_status'])->toBe('not_sent');
    expect($query['journal_days'])->toBe('7');
    expect($query['journal_page'])->toBe('2');

    expect(fieldRenderNodes($html, '//form[@method="get"]//input[@name="journal_page"]')->length)->toBe(0);
    expect(fieldRenderNodes($html, '//form[@method="get"]//input[@name="page" and @value="filemaker-forms"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//form[@method="get"]//input[@name="tab" and @value="inbox"]')->length)->toBe(1);
});

it('offers resend only for not-sent entries with retained answers', function(string $state, bool $retained, int $expected): void {
    $html = submissionJournalView([
        'entry' => ['state' => $state, 'form_name' => 'Contact', 'record_id' => '', 'code' => 'TEST'],
        'answersRetained' => $retained
    ]);

    expect(fieldRenderNodes($html, '//form[@method="post"]//input[@name="request_id"]')->length)->toBe($expected);
})->with([
    ['not_sent', true, 1],
    ['not_sent', false, 0],
    ['sending', true, 0],
    ['outcome_unknown', true, 0],
    ['script_issue', true, 0],
    ['delivered', false, 0]
]);

it('escapes answers and distinguishes empty results from unavailable selection', function(): void {
    $html = submissionJournalView(['answers' => [['label' => '<script>label()</script>', 'value' => '<img src=x onerror=alert(1)>']]]);

    expect(fieldRenderNodes($html, '//script|//img')->length)->toBe(0);
    expect($html)->toContain('&lt;script&gt;label()', '&lt;img');

    $empty = submissionJournalView(['rows' => [], 'entry' => null]);

    expect($empty)->toContain('No submissions match these filters.', 'This submission is unavailable or its retention period has ended.');
});