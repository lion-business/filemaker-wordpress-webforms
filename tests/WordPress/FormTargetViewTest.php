<?php

declare(strict_types=1);

use FileMakerForms\Admin\FormTargetPage;
use FileMakerForms\Admin\SettingsNavigation;

beforeEach(function(): void {
    require_once ABSPATH.'wp-admin/includes/template.php';
});

function formTargetView(array $changes = []): string
{
    $definition = sourceImportDefinition();
    $record = editorProjectionRecord($definition);
    $data = array_replace([
        'url' => add_query_arg('target_form', $record->id, SettingsNavigation::url('forms')),
        'formName' => 'Contact form',
        'notice' => '',
        'options' => [['id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'name' => 'Accounting']],
        'connectionId' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        'database' => 'Accounting',
        'layout' => 'Incoming',
        'mode' => 'table',
        'script' => '',
        'scriptParameter' => '',
        'scriptPayload' => 'manual',
        'files' => [],
        'layouts' => [],
        'remoteFields' => ['Email'],
        'scripts' => [],
        'mapping' => ['email' => 'Email'],
        'isOData' => false,
        'isTableConnector' => true,
        'definition' => $definition,
        'record' => $record,
        'saved' => ['revision' => 4],
        'connection' => ['revision' => 7]
    ], $changes);

    ob_start();

    try {
        (static function(array $variables): void {
            extract($variables, EXTR_SKIP);
            require dirname(__DIR__, 2).'/src/Admin/Views/form-target.php';
        })($data);

        return (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

it('keeps mapping identity revision guards and nonce in the destination form', function(): void {
    $html = formTargetView();

    expect(fieldRenderNodes($html, '//section[@id="fmforms-destination"]//form')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//select[@name="map_0"]/option[@value="Email" and @selected]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//input[@name="target_revision" and @value="4"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//input[@name="connection_revision" and @value="7"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//input[@name="form_revision"]')->item(0)?->getAttribute('value'))->toBe('1');
    expect(fieldRenderNodes($html, '//input[@name="mapping_complete" and @value="1"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//input[@name="_wpnonce"]')->item(0)?->getAttribute('value'))->toBe(wp_create_nonce(FormTargetPage::ACTION));
    expect(fieldRenderNodes($html, '//button[@name="target_step" and @value="save"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//select[@name="target_mode"]/option')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//select[@name="target_mode"]/option[@value="table"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//select//button')->length)->toBe(0);
});

it('shows unavailable saved fields explicitly instead of silently selecting an empty mapping', function(): void {
    $html = formTargetView(['mapping' => ['email' => 'RemovedEmail']]);

    expect(fieldRenderNodes($html, '//select[@name="map_0"]/option[@value="RemovedEmail" and @selected]')->length)->toBe(1);
    expect($html)->toContain('Unavailable; choose another field');
});

it('does not offer saving until fields or script-only delivery are loaded', function(): void {
    $html = formTargetView(['remoteFields' => []]);

    expect(fieldRenderNodes($html, '//button[@value="save"]')->length)->toBe(0);
    expect(fieldRenderNodes($html, '//button[@value="fields"]')->length)->toBe(1);
});

it('renders script-only and layout-script controls for their supported modes', function(): void {
    $odata = formTargetView(['isOData' => true, 'mode' => 'odata_script', 'remoteFields' => [], 'layout' => '', 'script' => 'ReceiveSubmission']);

    expect(fieldRenderNodes($odata, '//select[starts-with(@name, "map_")]')->length)->toBe(0);
    expect(fieldRenderNodes($odata, '//input[@name="script" and @value="ReceiveSubmission" and @required]')->length)->toBe(1);
    expect(fieldRenderNodes($odata, '//input[@name="script_payload" and @value="all_fields"]')->length)->toBe(1);

    $api = formTargetView(['isTableConnector' => false, 'mode' => 'layout_script', 'scripts' => ['ProcessContact'], 'script' => 'ProcessContact']);

    expect(fieldRenderNodes($api, '//select[@name="script"]/option[@value="ProcessContact" and @selected]')->length)->toBe(1);
    expect(fieldRenderNodes($api, '//textarea[@name="script_parameter"]')->length)->toBe(1);
});

it('escapes form names field names and manual script parameters', function(): void {
    $html = formTargetView([
        'formName' => '<script>name()</script>',
        'isTableConnector' => false,
        'mode' => 'layout_script',
        'remoteFields' => ['<script>field()</script>'],
        'scriptParameter' => '</textarea><script>parameter()</script>'
    ]);

    expect(fieldRenderNodes($html, '//script')->length)->toBe(0);
    expect($html)->toContain('&lt;script&gt;name()', '&lt;script&gt;field()');
    expect(fieldRenderNodes($html, '//textarea[@name="script_parameter"]')->item(0)?->textContent)->toBe('</textarea><script>parameter()</script>');
});