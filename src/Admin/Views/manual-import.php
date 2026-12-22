<?php

declare(strict_types=1);

use FileMakerForms\Admin\ManualImportPage;

defined('ABSPATH') || exit;

/** @var string $url */
/** @var string $selected */
/** @var string $json */
/** @var string $sourceName */
/** @var string $exampleUrl */
/** @var ?string $nextUrl */
/** @var array<string, string> $labels */
/** @var list<array{id: string, name: string, generation: int}> $sources */
/** @var null|array{id: string, name: string, generation: int} $source */
/** @var null|array{code: string, path: string, offset: ?int} $error */
/** @var null|array{kind: string, counts: array<string, int>} $notice */
/** @var null|array{counts: array<string, int>, changes: list<array{key: string, action: string, from: ?int, to: ?int}>, token: string} $preview */
?>
<div class="wrap">
    <h1><?= esc_html_e('Manual catalogue import', 'filemaker-forms'); ?></h1>
    <p><?= esc_html_e('Manual sources require no FileMaker connection. New forms are imported as Draft.', 'filemaker-forms'); ?></p>
    <?php if ($error !== null): ?>
        <div class="notice notice-error" role="alert">
            <p><?= esc_html_e('The operation could not be completed or confirmed. Review the selected source before trying again. Edited JSON, another source or an expired review requires a new preview.', 'filemaker-forms'); ?></p>
            <p>
                <code><?= esc_html($error['code']); ?></code>
                <?php if ($error['path'] !== ''): ?>
                    - <code><?= esc_html($error['path']); ?></code>
                <?php endif; ?>
                <?php if ($error['offset'] !== null): ?>
                    (<?= esc_html((string) $error['offset']); ?>)
                <?php endif; ?>
            </p>
        </div>
    <?php endif; ?>
    <?php if ($notice !== null): ?>
        <div class="notice notice-success" role="status">
            <p><?= $notice['kind'] === 'created' ? esc_html__('Manual source created.', 'filemaker-forms') : esc_html__('Catalogue import completed.', 'filemaker-forms'); ?></p>
            <?php if ($notice['kind'] === 'imported'): ?>
                <ul>
                    <?php foreach ($labels as $key => $label): ?>
                        <li><?= esc_html($label); ?>: <?= esc_html((string) $notice['counts'][$key]); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <h2><?= esc_html_e('Create a manual source', 'filemaker-forms'); ?></h2>
    <form method="post" action="<?= esc_url($url); ?>" autocomplete="off">
        <?php wp_nonce_field(ManualImportPage::CREATE_ACTION, 'fm_create_nonce', false); ?>
        <p>
            <label for="fm_source_name"><?= esc_html_e('Source name', 'filemaker-forms'); ?></label><br>
            <input id="fm_source_name" name="fm_source_name" class="regular-text" required maxlength="191" value="<?= esc_attr($sourceName); ?>">
        </p>
        <p>
            <button class="button" name="fm_intent" value="create" type="submit"><?= esc_html_e('Create source', 'filemaker-forms'); ?></button>
        </p>
    </form>
    <h2><?= esc_html_e('Preview and import', 'filemaker-forms'); ?></h2>
    <form method="post" action="<?= esc_url($url); ?>" autocomplete="off">
        <?php wp_nonce_field(ManualImportPage::IMPORT_ACTION, 'fm_import_nonce', false); ?>
        <p>
            <label for="fm_source_id"><?= esc_html_e('Manual source', 'filemaker-forms'); ?></label><br>
            <select id="fm_source_id" name="fm_source_id" required>
                <option value=""><?= esc_html_e('Select a source', 'filemaker-forms'); ?></option>
                <?php foreach ($sources as $row): ?>
                    <option value="<?= esc_attr($row['id']); ?>" <?php selected($selected, $row['id']); ?>><?= esc_html($row['name'].' - '.$row['id']); ?></option>
                <?php endforeach; ?>
            </select>
        </p>
        <?php if ($source !== null): ?>
            <p><?= esc_html_e('Current source generation:', 'filemaker-forms'); ?> <?= esc_html((string) $source['generation']); ?></p>
        <?php endif; ?>
        <?php if ($nextUrl !== null): ?>
            <p><a href="<?= esc_url($nextUrl); ?>"><?= esc_html_e('Browse more sources', 'filemaker-forms'); ?></a></p>
        <?php endif; ?>
        <p id="fm_forms_json_help">
            <?= esc_html_e('Select your source before pasting. Paste a complete canonical catalogue, up to 1 MiB. Preview does not save the JSON. Navigating away clears the editor.', 'filemaker-forms'); ?>
            <a href="<?= esc_url($exampleUrl); ?>"><?= esc_html_e('Load example into editor', 'filemaker-forms'); ?></a>
        </p>
        <p><label for="fm_forms_json"><?= esc_html_e('Catalogue JSON', 'filemaker-forms'); ?></label></p>
        <textarea id="fm_forms_json" name="fm_forms_json" class="large-text code" rows="20" required spellcheck="false" autocomplete="off" aria-describedby="fm_forms_json_help"><?= esc_textarea($json); ?></textarea>
        <?php if ($preview !== null): ?>
            <h3><?= esc_html_e('Review changes', 'filemaker-forms'); ?></h3>
            <ul>
                <?php foreach ($labels as $key => $label): ?>
                    <li><?= esc_html($label); ?>: <?= esc_html((string) $preview['counts'][$key]); ?></li>
                <?php endforeach; ?>
            </ul>
            <table class="widefat striped">
                <caption class="screen-reader-text"><?= esc_html_e('Changes in the reviewed catalogue', 'filemaker-forms'); ?></caption>
                <thead>
                    <tr>
                        <th scope="col"><?= esc_html_e('Form key', 'filemaker-forms'); ?></th>
                        <th scope="col"><?= esc_html_e('Change', 'filemaker-forms'); ?></th>
                        <th scope="col"><?= esc_html_e('Previous revision', 'filemaker-forms'); ?></th>
                        <th scope="col"><?= esc_html_e('Imported revision', 'filemaker-forms'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($preview['changes'] as $change): ?>
                        <tr>
                            <th scope="row"><code><?= esc_html($change['key']); ?></code></th>
                            <td><?= esc_html($labels[$change['action']] ?? $change['action']); ?></td>
                            <td><?= esc_html($change['from'] === null ? '-' : (string) $change['from']); ?></td>
                            <td><?= esc_html($change['to'] === null ? '-' : (string) $change['to']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <input type="hidden" name="fm_review_token" value="<?= esc_attr($preview['token']); ?>">
            <p><?= esc_html_e('Apply imports only this review. Editing the JSON or changing the source requires a new preview. Reviews expire after 15 minutes.', 'filemaker-forms'); ?></p>
        <?php endif; ?>
        <p>
            <button class="button" name="fm_intent" value="preview" type="submit"><?= esc_html_e('Preview changes', 'filemaker-forms'); ?></button>
            <?php if ($preview !== null): ?>
                <button class="button button-primary" name="fm_intent" value="apply" type="submit"><?= esc_html_e('Apply reviewed import', 'filemaker-forms'); ?></button>
            <?php endif; ?>
        </p>
    </form>
</div>