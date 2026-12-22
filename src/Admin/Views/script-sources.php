<?php

declare(strict_types=1);

use FileMakerForms\Admin\ScriptSourcesPage;
use FileMakerForms\Admin\SettingsNavigation;
use FileMakerForms\Catalogue\ScriptImportWorkflow;
use FileMakerForms\Catalogue\ScriptSourceAdminWorkflow;

defined('ABSPATH') || exit;

/** @var string $url */
/** @var string|null $error */
/** @var bool $available */
/** @var string|null $nextUrl */
/** @var list<array{name: string, url: string}> $listing */
/** @var array{id: string, name: string, generation: int}|null $source */
/** @var array<string, string> $fields */
/** @var array<string, string> $labels */
/** @var list<array{id: string, name: string, base_url: string, connector: string}> $connections */
/** @var list<array{id: string, name: string, base_url: string, connector: string}> $assistantConnections */
/** @var string $scriptConnector */
/** @var array{added: int, updated: int, unchanged: int, retired: int, restored: int, generation: int}|null $syncResult */
/** @var array{
 *     connection: string,
 *     database: string,
 *     files: list<string>,
 *     layouts: list<string>,
 *     layout: string,
 *     fields: list<array{
 *         name: string,
 *         type: string,
 *         required: bool,
 *         max_length: string,
 *         choices: string
 *     }>
 * } $assistant */
/** @var string $assistantFormId */
/** @var int $assistantFormRevision */
/** @var string $assistantFormName */
/** @var array<string, array{label: string, type: string, required: bool, max_length: string, choices: string, default_enabled: bool, default_value: string}> $assistantSavedFields */
/** @var list<array{id: string, name: string, base_url: string, connector: string}> $scriptConnections */
/** @var 'assistant'|'script' $method */

$assistantStep = $assistant['fields'] !== [] ? 3 : ($assistant['connection'] !== '' ? 2 : 1);

$connectorLabels = ['data_api' => __('Data API', 'filemaker-forms'), 'odata' => __('OData', 'filemaker-forms'), 'odbc' => __('ODBC', 'filemaker-forms')];
?>

<div class="fmforms-sync">
    <h2 class="screen-reader-text"><?= esc_html__('Sync forms', 'filemaker-forms'); ?></h2>
    <div class="fmforms-sync-toolbar">
        <nav class="fmforms-methods" aria-label="<?= esc_attr__('Form import method', 'filemaker-forms'); ?>">
            <a href="<?= esc_url($url); ?>"<?php if ($method === 'assistant'): ?>aria-current="page"<?php endif; ?>><?= esc_html__('Assistant', 'filemaker-forms'); ?></a>
            <a href="<?= esc_url(add_query_arg('method', 'script', $url)); ?>"<?php if ($method === 'script'): ?>aria-current="page"<?php endif; ?>><?= esc_html__('Script', 'filemaker-forms'); ?></a>
        </nav>
        <p class="description"><?= esc_html__('Script sync is available for Data API and OData.', 'filemaker-forms'); ?>
        </p>
    </div>
    <?php if ($error !== null): ?>
        <div class="notice notice-error" role="alert"><p><?= esc_html($error); ?></p></div>
    <?php endif; ?>
    <?php if ($syncResult !== null): ?>
        <div class="notice notice-success" role="status">
            <p>
                <?php
                /* translators: 1: added forms, 2: updated forms, 3: unchanged forms. */
                echo esc_html(sprintf(__('Sync complete. Added: %1$d. Updated: %2$d. Unchanged: %3$d.', 'filemaker-forms'), $syncResult['added'], $syncResult['updated'] + $syncResult['restored'], $syncResult['unchanged']));
                ?>
            </p>
        </div>
    <?php endif; ?>
    <?php if ($available): ?>
        <section id="fmforms-assistant" class="fmforms-sync-panel" aria-label="<?= esc_attr__('Assistant', 'filemaker-forms'); ?>" <?php if ($method !== 'assistant'): ?>hidden<?php endif; ?>>
            <ol class="fmforms-progress" aria-label="<?= esc_attr__('Assistant progress', 'filemaker-forms'); ?>">
                <?php foreach ([1 => __('Connection', 'filemaker-forms'), 2 => __('File & table', 'filemaker-forms'), 3 => __('Fields', 'filemaker-forms'), 4 => __('Review', 'filemaker-forms')] as $number => $label): ?>
                    <li data-fmforms-progress="<?= esc_attr((string) $number); ?>" <?php if ($assistantStep === $number): ?>aria-current="step"<?php endif; ?>>
                        <span class="fmforms-progress-number"><?= esc_html((string) $number); ?></span>
                        <span><?= esc_html($label); ?></span>
                    </li>
                <?php endforeach; ?>
            </ol>
            <?php if ($assistantConnections === []): ?>
                <p>
                    <?= esc_html__('Add a connection before building a form.', 'filemaker-forms'); ?>
                    <a href="<?= esc_url(SettingsNavigation::url('connections')); ?>"><?= esc_html__('Manage connections', 'filemaker-forms'); ?></a>
                </p>
            <?php elseif ($source === null): ?>
                <?php if ($assistantStep > 1): ?>
                    <details class="fmforms-selection">
                        <summary><?= esc_html__('Connection selection', 'filemaker-forms'); ?></summary>
                <?php endif; ?>
                <form method="post" action="<?= esc_url($url); ?>" class="fmforms-discovery-form">
                    <input type="hidden" name="fm_intent" value="assistant">
                    <input type="hidden" name="assistant_step" value="files">
                    <?php wp_nonce_field(ScriptSourcesPage::ASSISTANT_ACTION, '_wpnonce', false); ?>
                    <label for="fm_assistant_connection"><?= esc_html__('Connection', 'filemaker-forms'); ?></label>
                    <select id="fm_assistant_connection" name="connection_id" required>
                        <option value=""><?= esc_html__('Choose a connection', 'filemaker-forms'); ?></option>
                        <?php foreach ($assistantConnections as $connection): ?>
                            <option value="<?= esc_attr($connection['id']); ?>"<?php selected($assistant['connection'], $connection['id']); ?>>
                                <?= esc_html($connection['name'].' ('.($connectorLabels[$connection['connector']] ?? $connection['connector']).')'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php submit_button(__('List files', 'filemaker-forms'), 'secondary', 'fm_assistant_files', false); ?>
                </form>
                <?php if ($assistantStep > 1): ?>
                    </details>
                <?php endif; ?>
                <?php if ($assistant['files'] !== []): ?>
                    <form method="post" action="<?= esc_url($url); ?>" class="fmforms-discovery-form">
                        <input type="hidden" name="fm_intent" value="assistant">
                        <input type="hidden" name="assistant_step" value="layouts">
                        <input type="hidden" name="connection_id" value="<?= esc_attr($assistant['connection']); ?>">
                        <?php wp_nonce_field(ScriptSourcesPage::ASSISTANT_ACTION, '_wpnonce', false); ?>
                        <label for="fm_assistant_database"><?= esc_html__('File', 'filemaker-forms'); ?></label>
                        <select id="fm_assistant_database" name="database" required>
                            <option value=""><?= esc_html__('Choose a file', 'filemaker-forms'); ?></option>
                            <?php foreach ($assistant['files'] as $database): ?>
                                <option value="<?= esc_attr($database); ?>"><?= esc_html($database); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php submit_button(__('List layouts or tables', 'filemaker-forms'), 'secondary', 'fm_assistant_layouts', false); ?>
                    </form>
                <?php endif; ?>
                <?php if ($assistant['layouts'] !== []): ?>
                    <p class="fmforms-selection-summary"><strong><?= esc_html__('File:', 'filemaker-forms'); ?></strong> <?= esc_html($assistant['database']); ?></p>
                    <form method="post" action="<?= esc_url($url); ?>" class="fmforms-discovery-form">
                        <input type="hidden" name="fm_intent" value="assistant">
                        <input type="hidden" name="assistant_step" value="fields">
                        <input type="hidden" name="connection_id" value="<?= esc_attr($assistant['connection']); ?>">
                        <input type="hidden" name="database" value="<?= esc_attr($assistant['database']); ?>">
                        <?php wp_nonce_field(ScriptSourcesPage::ASSISTANT_ACTION, '_wpnonce', false); ?>
                        <label for="fm_assistant_layout"><?= esc_html__('Layout or table', 'filemaker-forms'); ?></label>
                        <select id="fm_assistant_layout" name="layout" required>
                            <option value=""><?= esc_html__('Choose a layout or table', 'filemaker-forms'); ?></option>
                            <?php foreach ($assistant['layouts'] as $layout): ?>
                                <option value="<?= esc_attr($layout); ?>"><?= esc_html($layout); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php submit_button(__('List fields', 'filemaker-forms'), 'secondary', 'fm_assistant_fields', false); ?>
                    </form>
                <?php endif; ?>
                <?php if ($assistant['fields'] !== []): ?>
                    <p class="fmforms-selection-summary">
                        <strong><?= esc_html__('File:', 'filemaker-forms'); ?></strong>
                        <?= esc_html($assistant['database']); ?>
                        <span aria-hidden="true"> / </span>
                        <strong><?= esc_html__('Layout or table:', 'filemaker-forms'); ?></strong>
                        <?= esc_html($assistant['layout']); ?>
                    </p>
                    <form method="post" action="<?= esc_url($url); ?>" data-fmforms-assistant-wizard data-yes="<?= esc_attr__('Yes', 'filemaker-forms'); ?>" data-no="<?= esc_attr__('No', 'filemaker-forms'); ?>"
                        data-no-default="<?= esc_attr__('No default', 'filemaker-forms'); ?>">
                        <input type="hidden" name="fm_intent" value="assistant">
                        <input type="hidden" name="assistant_step" value="save-form">
                        <input type="hidden" name="connection_id" value="<?= esc_attr($assistant['connection']); ?>">
                        <input type="hidden" name="database" value="<?= esc_attr($assistant['database']); ?>">
                        <input type="hidden" name="layout" value="<?= esc_attr($assistant['layout']); ?>">
                        <?php wp_nonce_field(ScriptSourcesPage::ASSISTANT_ACTION, '_wpnonce', false); ?>
                        <?php if ($assistantFormId !== ''): ?>
                            <input type="hidden" name="assistant_form_id" value="<?= esc_attr($assistantFormId); ?>">
                            <input type="hidden" name="assistant_form_revision" value="<?= esc_attr((string) $assistantFormRevision); ?>">
                        <?php endif; ?>
                        <div data-fmforms-assistant-fields>
                            <p class="fmforms-name-field">
                                <label for="fm_assistant_name"><?= esc_html__('Form name', 'filemaker-forms'); ?></label>
                                <input id="fm_assistant_name" name="assistant_name" type="text" maxlength="255" value="<?= esc_attr($assistantFormId === '' ? $assistant['layout'] : $assistantFormName); ?>" required>
                            </p>
                            <p class="description"><?= esc_html__('Select the fields to include. Open Options to configure choices and maximum length.', 'filemaker-forms'); ?></p>
                            <?php $missingFields = array_diff(array_keys($assistantSavedFields), array_column($assistant['fields'], 'name')); ?>
                            <?php if ($missingFields !== []): ?>
                                <div class="notice notice-warning" role="status">
                                    <p>
                                        <?php
                                        /* translators: %s: unavailable field names. */
                                        echo esc_html(sprintf(__('These saved fields are unavailable and will be removed if you save: %s', 'filemaker-forms'), implode(', ', $missingFields)));
                                        ?>
                                    </p>
                                </div>
                            <?php endif; ?>
                            <div class="fmforms-table-scroll">
                                <table class="widefat fmforms-field-table">
                                    <thead>
                                        <tr>
                                            <th scope="col"><?= esc_html__('Include', 'filemaker-forms'); ?></th>
                                            <th scope="col"><?= esc_html__('Label', 'filemaker-forms'); ?></th>
                                            <th scope="col"><?= esc_html__('Input type', 'filemaker-forms'); ?></th>
                                            <th scope="col"><?= esc_html__('Required', 'filemaker-forms'); ?></th>
                                            <th scope="col"><?= esc_html__('Default', 'filemaker-forms'); ?></th>
                                            <th scope="col"><?= esc_html__('Options', 'filemaker-forms'); ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($assistant['fields'] as $index => $field): 
                                            $prefix = 'assistant_fields['.$index.']';
                                            $control = 'fm_assistant_field_'.$index;
                                            $saved = $assistantSavedFields[$field['name']] ?? null;?>
                                            <tr data-fmforms-field-row>
                                                <td>
                                                    <input type="hidden" name="<?= esc_attr($prefix.'[field]'); ?>" value="<?= esc_attr($field['name']); ?>" data-review-value="field">
                                                    <label>
                                                        <input type="checkbox" name="<?= esc_attr($prefix.'[include]'); ?>" value="1" data-review-value="include" <?php checked($saved !== null); ?>>
                                                        <span class="screen-reader-text"><?= esc_html__('Include field', 'filemaker-forms'); ?>: <?= esc_html($field['name']); ?></span>
                                                    </label>
                                                </td>
                                                <td>
                                                    <label class="screen-reader-text" for="<?= esc_attr($control.'_label'); ?>"><?= esc_html__('Label', 'filemaker-forms'); ?>: <?= esc_html($field['name']); ?></label>
                                                    <input id="<?= esc_attr($control.'_label'); ?>" type="text" name="<?= esc_attr($prefix.'[label]'); ?>" value="<?= esc_attr($saved['label'] ?? $field['name']); ?>" data-review-value="label">
                                                    <small class="fmforms-source-field"><?= esc_html($field['name']); ?></small>
                                                </td>
                                                <td>
                                                    <label class="screen-reader-text" for="<?= esc_attr($control.'_type'); ?>"><?= esc_html__('Input type', 'filemaker-forms'); ?>: <?= esc_html($field['name']); ?></label>
                                                    <select id="<?= esc_attr($control.'_type'); ?>" name="<?= esc_attr($prefix.'[type]'); ?>" data-review-value="type">
                                                        <?php foreach (\FileMakerForms\Catalogue\AssistantFormCreator::TYPES as $type): ?>
                                                            <option value="<?= esc_attr($type); ?>" <?php selected($saved['type'] ?? $field['type'], $type); ?>><?= esc_html($type); ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </td>
                                                <td>
                                                    <label>
                                                        <input type="checkbox" name="<?= esc_attr($prefix.'[required]'); ?>" value="1" data-review-value="required" <?php checked($saved['required'] ?? $field['required']); ?>>
                                                        <span class="screen-reader-text"><?= esc_html__('Required', 'filemaker-forms'); ?>: <?= esc_html($field['name']); ?></span>
                                                    </label>
                                                </td>
                                                <td>
                                                    <label>
                                                        <input type="checkbox" name="<?= esc_attr($prefix.'[default_enabled]'); ?>" value="1" data-review-value="default_enabled" <?php checked($saved['default_enabled'] ?? false); ?>>
                                                        <?= esc_html__('Use default', 'filemaker-forms'); ?>
                                                    </label>
                                                    <label class="screen-reader-text" for="<?= esc_attr($control.'_default'); ?>"><?= esc_html__('Default value', 'filemaker-forms'); ?>: <?= esc_html($field['name']); ?></label>
                                                    <textarea id="<?= esc_attr($control.'_default'); ?>" name="<?= esc_attr($prefix.'[default_value]'); ?>" rows="2" data-review-value="default_value"><?= esc_textarea($saved['default_value'] ?? ''); ?></textarea>
                                                </td>
                                                <td>
                                                    <details>
                                                        <summary><?= esc_html__('Options', 'filemaker-forms'); ?> <span class="screen-reader-text">: <?= esc_html($field['name']); ?></span></summary>
                                                        <label for="<?= esc_attr($control.'_length'); ?>"><?= esc_html__('Maximum length', 'filemaker-forms'); ?></label>
                                                        <input id="<?= esc_attr($control.'_length'); ?>" type="text" inputmode="numeric" name="<?= esc_attr($prefix.'[max_length]'); ?>" value="<?= esc_attr($saved['max_length'] ?? $field['max_length']); ?>" data-review-value="max_length">
                                                        <label for="<?= esc_attr($control.'_choices'); ?>"><?= esc_html__('Choices', 'filemaker-forms'); ?></label>
                                                        <textarea id="<?= esc_attr($control.'_choices'); ?>" name="<?= esc_attr($prefix.'[choices]'); ?>" rows="3" data-review-value="choices"><?= esc_textarea($saved['choices'] ?? $field['choices']); ?></textarea>
                                                    </details>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <p class="description">
                                <?= esc_html__('Choices: one value per line; use a tab between a value and a different display label. Defaults: use choice values, one per line for checkboxes. Uncheck Use default to remove a saved default.', 'filemaker-forms'); ?>
                            </p>
                        </div>
                        <div data-fmforms-assistant-review hidden>
                            <h3 tabindex="-1" data-fmforms-review-title></h3>
                            <p><?= esc_html__('Review the selected fields before saving. No form has been saved yet.', 'filemaker-forms'); ?></p>
                            <div class="fmforms-table-scroll">
                                <table class="widefat fmforms-review-table">
                                    <thead>
                                        <tr>
                                            <th scope="col"><?= esc_html__('Source field', 'filemaker-forms'); ?></th>
                                            <th scope="col"><?= esc_html__('Label', 'filemaker-forms'); ?></th>
                                            <th scope="col"><?= esc_html__('Input type', 'filemaker-forms'); ?></th>
                                            <th scope="col"><?= esc_html__('Required', 'filemaker-forms'); ?></th>
                                            <th scope="col"><?= esc_html__('Default', 'filemaker-forms'); ?></th>
                                            <th scope="col"><?= esc_html__('Maximum length', 'filemaker-forms'); ?></th>
                                            <th scope="col"><?= esc_html__('Choices', 'filemaker-forms'); ?></th>
                                        </tr>
                                    </thead>
                                    <tbody data-fmforms-review-rows></tbody>
                                </table>
                            </div>
                        </div>
                        <p role="alert" tabindex="-1" data-fmforms-selection-error hidden><?= esc_html__('Select at least one field before continuing.', 'filemaker-forms'); ?></p>
                        <input type="hidden" name="assistant_complete" value="1">
                        <div class="fmforms-wizard-actions">
                            <button type="button" class="button" data-fmforms-review-back hidden><?= esc_html__('Back to fields', 'filemaker-forms'); ?></button>
                            <button type="button" class="button button-primary" data-fmforms-review-next hidden><?= esc_html__('Review form', 'filemaker-forms'); ?></button>
                            <button type="submit" class="button button-primary" name="fm_assistant_save" data-fmforms-review-save>
                                <?= $assistantFormId === '' ? esc_html__('Save draft form', 'filemaker-forms') : esc_html__('Save form changes', 'filemaker-forms'); ?>
                            </button>
                        </div>
                    </form>
                <?php endif; ?>
                <?php if ($assistant['connection'] !== '' && $assistant['files'] === [] && $assistant['layouts'] === [] && $assistant['fields'] === []): ?>
                    <p role="status"><?= esc_html__('FileMaker returned no items for this selection.', 'filemaker-forms'); ?></p>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <section id="fmforms-script" class="fmforms-sync-panel" aria-label="<?= esc_attr__('Script', 'filemaker-forms'); ?>" <?php if ($method !== 'script'): ?>hidden<?php endif; ?>>
            <div class="fmforms-script-layout">
                <aside class="fmforms-script-list">
                    <h3><?= esc_html__('Script setups', 'filemaker-forms'); ?></h3>
                    <p>
                        <a class="button" href="<?= esc_url(add_query_arg('method', 'script', $url)); ?>"><?= esc_html__('New script setup', 'filemaker-forms'); ?></a>
                    </p>
                    <ul>
                        <?php foreach ($listing as $item): ?>
                            <li><a href="<?= esc_url($item['url']); ?>"><?= esc_html($item['name']); ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($listing === []): ?>
                        <p><?= esc_html__('No saved script setups.', 'filemaker-forms'); ?></p>
                    <?php endif; ?>
                    <?php if ($nextUrl !== null): ?>
                        <a href="<?= esc_url(add_query_arg('method', 'script', $nextUrl)); ?>"><?= esc_html__('Next page', 'filemaker-forms'); ?></a>
                    <?php endif; ?>
                </aside>
                <div class="fmforms-script-editor">
                    <h3><?= esc_html($source['name'] ?? __('New script setup', 'filemaker-forms')); ?></h3>
                    <p class="description"><?= esc_html__('Save the setup, then use Sync forms to fetch and validate its catalogue.', 'filemaker-forms'); ?></p>
                    <?php if ($scriptConnections === [] && $source === null): ?>
                        <p>
                            <?= esc_html__('Add a Data API or OData connection in Connections first.', 'filemaker-forms'); ?>
                            <a href="<?= esc_url(SettingsNavigation::url('connections')); ?>"><?= esc_html__('Manage connections', 'filemaker-forms'); ?></a>
                        </p>
                    <?php else: ?>
                        <form method="post" action="<?= esc_url(add_query_arg('method', 'script', $url)); ?>">
                            <input type="hidden" name="fm_intent" value="save">
                            <input type="hidden" name="id" value="<?= esc_attr($source['id'] ?? ''); ?>">
                            <input type="hidden" name="generation" value="<?= esc_attr((string) ($source['generation'] ?? 0)); ?>">
                            <?php wp_nonce_field(ScriptSourceAdminWorkflow::ACTION, '_wpnonce'); ?>
                            <table class="form-table" role="presentation">
                                <?php foreach ($fields as $key => $value): ?>
                                    <tr>
                                        <th scope="row"><label for="<?= esc_attr('fm_source_'.$key); ?>"><?= esc_html($labels[$key]); ?></label></th>
                                        <td>
                                            <?php if ($key === 'connection_id'): ?>
                                                <?php if ($source !== null): ?>
                                                    <input type="hidden" name="connection_id" value="<?= esc_attr($value); ?>">
                                                <?php endif; ?>
                                                <select id="fm_source_connection_id" name="connection_id" <?php if ($source !== null): ?>disabled<?php else: ?>required<?php endif; ?>>
                                                    <option value=""><?= esc_html__('Choose a connection', 'filemaker-forms'); ?></option>
                                                    <?php foreach ($scriptConnections as $connection): ?>
                                                        <option value="<?= esc_attr($connection['id']); ?>" <?php selected($value, $connection['id']); ?>>
                                                            <?= esc_html($connection['name'].' ('.($connectorLabels[$connection['connector']] ?? $connection['connector']).')'); ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            <?php else: ?>
                                                <input id="<?= esc_attr('fm_source_'.$key); ?>" name="<?= esc_attr($key); ?>" type="text" class="regular-text" value="<?= esc_attr($value); ?>"
                                                    <?php if ($key !== 'layout'): ?>required<?php endif; ?> <?php if ($source !== null && $key === 'database'): ?>readonly<?php endif; ?>>
                                                <?php if ($key === 'layout'): ?>
                                                    <p class="description"><?= esc_html__('Required for Data API. Leave empty for OData.', 'filemaker-forms'); ?></p>
                                                <?php elseif ($key === 'script'): ?>
                                                    <p class="description"><?= esc_html__('For OData, use a name beginning with a letter or underscore and containing only letters, digits and underscores.', 'filemaker-forms'); ?></p>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </table>
                            <?php if ($source !== null): ?>
                                <p class="description"><?= esc_html__('Create a new script setup to use a different connection or database.', 'filemaker-forms'); ?></p>
                            <?php endif; ?>
                            <?php submit_button(__('Save settings', 'filemaker-forms'), 'secondary', 'fm_save_settings'); ?>
                        </form>
                    <?php endif; ?>
                    <?php if ($source !== null): ?>
                        <form method="post" action="<?= esc_url(add_query_arg('method', 'script', $url)); ?>" class="fmforms-script-run">
                            <input type="hidden" name="fm_intent" value="sync">
                            <input type="hidden" name="id" value="<?= esc_attr($source['id']); ?>">
                            <input type="hidden" name="generation" value="<?= esc_attr((string) $source['generation']); ?>">
                            <?php wp_nonce_field(ScriptImportWorkflow::SYNC_ACTION, '_wpnonce', false); ?>
                            <?php submit_button(__('Sync forms', 'filemaker-forms'), 'primary', 'fm_run_sync'); ?>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    <?php endif; ?>
</div>