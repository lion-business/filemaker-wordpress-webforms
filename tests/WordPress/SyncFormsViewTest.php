<?php

declare(strict_types=1);

use FileMakerForms\Admin\SettingsNavigation;

beforeEach(function(): void {
    require_once ABSPATH.'wp-admin/includes/template.php';
});

it('separates Assistant and Script with working navigation links', function(): void {
    $html = syncFormsView();

    expect(fieldRenderNodes($html, '//section[@id="fmforms-assistant" and not(@hidden)]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//section[@id="fmforms-script" and @hidden]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//nav[contains(@class, "fmforms-methods")]/a[contains(@href, "method=script")]')->length)->toBe(1);

    $script = syncFormsView(['method' => 'script']);

    expect(fieldRenderNodes($script, '//section[@id="fmforms-script" and not(@hidden)]')->length)->toBe(1);
    expect(fieldRenderNodes($script, '//section[@id="fmforms-assistant" and @hidden]')->length)->toBe(1);
});

it('preserves edit identity defaults and the non-JavaScript save action', function(): void {
    $html = syncFormsView([
        'assistant' => [
            'connection' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'database' => 'Contacts',
            'files' => [],
            'layouts' => [],
            'layout' => 'Incoming',
            'fields' => [['name' => 'Email', 'type' => 'text', 'required' => false, 'max_length' => '', 'choices' => '']]
        ],
        'assistantFormId' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
        'assistantFormRevision' => 7,
        'assistantFormName' => 'Contact form',
        'assistantSavedFields' => [
            'Email' => ['label' => 'Reply address', 'type' => 'email', 'required' => true, 'max_length' => '120', 'choices' => '', 'default_enabled' => true, 'default_value' => 'contact@example.test']
        ]
    ]);

    expect(fieldRenderNodes($html, '//input[@name="assistant_form_id" and @value="bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//input[@name="assistant_form_revision" and @value="7"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//tr[@data-fmforms-field-row]//input[@data-review-value="include" and @checked]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//textarea[@data-review-value="default_value"]')->item(0)?->textContent)->toBe('contact@example.test');
    expect(fieldRenderNodes($html, '//button[@data-fmforms-review-save and @type="submit" and not(@hidden)]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//button[@data-fmforms-review-next and @type="button" and @hidden]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//li[@data-fmforms-progress="3" and @aria-current="step"]')->length)->toBe(1);
});

it('escapes historical content and calculates sync totals correctly', function(): void {
    $html = syncFormsView([
        'listing' => [['name' => '<script>alert(1)</script>', 'url' => SettingsNavigation::url('sources')]],
        'syncResult' => [
            'added' => 1,
            'updated' => 2,
            'unchanged' => 4,
            'retired' => 0,
            'restored' => 3,
            'generation' => 1
        ]
    ]);

    expect($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;', 'Sync complete. Added: 1. Updated: 5. Unchanged: 4.');
    expect(fieldRenderNodes($html, '//script')->length)->toBe(0);
});