<?php

declare(strict_types=1);

use FileMakerForms\Admin\FormTargetPage;
use FileMakerForms\Admin\SettingsNavigation;

defined('ABSPATH') || exit;

/** @var string $url */
/** @var string $formName */
/** @var string $notice */
/** @var list<array{id: string, name: string}> $options */
/** @var string $connectionId */
/** @var string $database */
/** @var string $layout */
/** @var string $mode */
/** @var string $script */
/** @var string $scriptParameter */
/** @var string $scriptPayload */
/** @var list<string> $files */
/** @var list<string> $layouts */
/** @var list<string> $remoteFields */
/** @var list<string> $scripts */
/** @var array<string, string> $mapping */
/** @var bool $isOData */
/** @var bool $isTableConnector */
/** @var stdClass $definition */
/** @var \FileMakerForms\Catalogue\CanonicalFormRecord $record */
/** @var array{revision: int}|null $saved */
/** @var array{revision: int}|null $connection */
?>
<section id="fmforms-destination" class="fmforms-destination" aria-labelledby="fmforms-destination-title">
    <h2 id="fmforms-destination-title"><?= esc_html__('Destination:', 'filemaker-forms'); ?> <?= esc_html($formName); ?></h2>
    <p><a href="<?= esc_url(SettingsNavigation::url('forms')); ?>"><?= esc_html__('Return to Forms', 'filemaker-forms'); ?></a></p>
    <?php if ($notice !== ''): ?>
        <div class="notice notice-success" role="status"><p><?= esc_html($notice); ?></p></div>
    <?php endif; ?>
    <?php if ($options === []): ?>
        <p class="fmforms-information">
            <?= esc_html__('No enabled connection with saved credentials is available.', 'filemaker-forms'); ?>
            <a href="<?= esc_url(SettingsNavigation::url('connections')); ?>"><?= esc_html__('Manage connections', 'filemaker-forms'); ?></a>
        </p>
    <?php endif; ?>
    <form method="post" action="<?= esc_url($url); ?>">
        <?php wp_nonce_field(FormTargetPage::ACTION, '_wpnonce', false); ?>
        <div class="fmforms-destination-grid">
            <div class="fmforms-destination-settings">
                <p>
                    <label for="fm-target-connection"><?= esc_html__('Connection', 'filemaker-forms'); ?></label>
                    <select id="fm-target-connection" name="connection" required>
                        <option value=""><?= esc_html__('Choose a connection', 'filemaker-forms'); ?></option>
                        <?php foreach ($options as $option): ?>
                            <option value="<?= esc_attr($option['id']); ?>" <?php selected($connectionId, $option['id']); ?>><?= esc_html($option['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="button" name="target_step" value="files" formnovalidate><?= esc_html__('List files', 'filemaker-forms'); ?></button>
                </p>
                <?php if ($files !== []): ?>
                    <p>
                        <label for="fm-target-database"><?= esc_html__('File', 'filemaker-forms'); ?></label>
                        <select id="fm-target-database" name="database">
                            <?php foreach ($files as $file): ?>
                                <option value="<?= esc_attr($file); ?>"><?= esc_html($file); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button class="button" name="target_step" value="layouts" formnovalidate><?= $isTableConnector ? esc_html__('List tables', 'filemaker-forms') : esc_html__('List layouts', 'filemaker-forms'); ?></button>
                        <?php if ($isOData): ?>
                            <button class="button" name="target_step" value="script" formnovalidate><?= esc_html__('Configure Script only', 'filemaker-forms'); ?></button>
                        <?php endif; ?>
                    </p>
                <?php else: ?>
                    <input type="hidden" name="database" value="<?= esc_attr($database); ?>">
                <?php endif; ?>
                <?php if ($layouts !== []): ?>
                    <p>
                        <label for="fm-target-layout"><?= $isTableConnector ? esc_html__('Table', 'filemaker-forms') : esc_html__('Layout', 'filemaker-forms'); ?></label>
                        <select id="fm-target-layout" name="layout">
                            <?php foreach ($layouts as $item): ?>
                                <option value="<?= esc_attr($item); ?>"><?= esc_html($item); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button class="button" name="target_step" value="fields" formnovalidate><?= esc_html__('List destination fields', 'filemaker-forms'); ?></button>
                    </p>
                <?php else: ?>
                    <input type="hidden" name="layout" value="<?= esc_attr($layout); ?>">
                    <?php if ($database !== '' && $layout !== '' && $remoteFields === []): ?>
                        <p><?= esc_html($database.' / '.$layout); ?></p>
                        <button class="button" name="target_step" value="fields" formnovalidate><?= esc_html__('Load destination fields', 'filemaker-forms'); ?></button>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($remoteFields !== [] || $mode === 'odata_script'): ?>
                    <p><?= esc_html($database.' / '.$layout); ?></p>
                    <p>
                        <label for="fm-target-mode"><?= esc_html__('Submission mode', 'filemaker-forms'); ?></label>
                        <select id="fm-target-mode" name="target_mode">
                            <?php if ($isTableConnector): ?>
                                <option value="table" <?php selected($mode, 'table'); ?>><?= esc_html__('Table', 'filemaker-forms'); ?></option>
                                <?php if ($isOData): ?>
                                    <option value="odata_script" <?php selected($mode, 'odata_script'); ?>><?= esc_html__('Script only', 'filemaker-forms'); ?></option>
                                <?php endif; ?>
                            <?php else: ?>
                                <option value="layout" <?php selected($mode, 'layout'); ?>><?= esc_html__('Layout', 'filemaker-forms'); ?></option>
                                <option value="layout_script" <?php selected($mode, 'layout_script'); ?>><?= esc_html__('Layout + Script', 'filemaker-forms'); ?></option>
                                <option value="script" disabled><?= esc_html__('Script only - encryption verification pending', 'filemaker-forms'); ?></option>
                            <?php endif; ?>
                        </select>
                        <button class="button" name="target_step" value="fields" formnovalidate><?= esc_html__('Apply mode', 'filemaker-forms'); ?></button>
                    </p>
                    <?php if ($isTableConnector): ?>
                        <?php if ($mode === 'odata_script'): ?>
                            <p>
                                <label for="fm-target-odata-script"><?= esc_html__('Submission script', 'filemaker-forms'); ?></label>
                                <input id="fm-target-odata-script" name="script" class="regular-text" maxlength="255" value="<?= esc_attr($script); ?>" required>
                            </p>
                            <input type="hidden" name="script_payload" value="all_fields">
                            <input type="hidden" name="script_parameter" value="">
                            <p class="description"><?= esc_html__('Receives the full submission JSON by POST. The script owns record creation and processing and must return a result containing the original request ID.', 'filemaker-forms'); ?></p>
                        <?php else: ?>
                            <input type="hidden" name="script" value="">
                            <input type="hidden" name="script_payload" value="manual">
                            <input type="hidden" name="script_parameter" value="">
                            <p class="description"><?= esc_html__('Creates a record using mapped values.', 'filemaker-forms'); ?></p>
                        <?php endif; ?>
                    <?php elseif ($mode === 'layout_script'): ?>
                        <p>
                            <label for="fm-target-script"><?= esc_html__('Script after record creation', 'filemaker-forms'); ?></label>
                            <select id="fm-target-script" name="script">
                                <option value=""><?= esc_html__('Choose a script', 'filemaker-forms'); ?></option>
                                <?php if ($script !== '' && !in_array($script, $scripts, true)): ?>
                                    <option value="<?= esc_attr($script); ?>" selected><?= esc_html($script.' - '.__('Unavailable; choose another script', 'filemaker-forms')); ?></option>
                                <?php endif; ?>
                                <?php foreach ($scripts as $scriptName): ?>
                                    <option value="<?= esc_attr($scriptName); ?>" <?php selected($script, $scriptName); ?>><?= esc_html($scriptName); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </p>
                        <p>
                            <label for="fm-target-script-payload"><?= esc_html__('Script parameter', 'filemaker-forms'); ?></label>
                            <select id="fm-target-script-payload" name="script_payload">
                                <option value="manual" <?php selected($scriptPayload, 'manual'); ?>><?= esc_html__('Manual text', 'filemaker-forms'); ?></option>
                                <option value="all_fields" <?php selected($scriptPayload, 'all_fields'); ?>><?= esc_html__('All submission fields - JSON', 'filemaker-forms'); ?></option>
                            </select>
                        </p>
                        <p>
                            <label for="fm-target-script-parameter"><?= esc_html__('Manual text parameter', 'filemaker-forms'); ?></label>
                            <textarea id="fm-target-script-parameter" name="script_parameter" rows="3"><?= esc_textarea($scriptParameter); ?></textarea>
                        </p>
                        <details>
                            <summary><?= esc_html__('How Layout + Script works', 'filemaker-forms'); ?></summary>
                            <p><?= esc_html__('Mapped values create a new record. The selected script then runs with either your manual text or the complete submission JSON, including all submitted field values, form information and request ID. Manual text is ignored when JSON is selected.', 'filemaker-forms'); ?></p>
                        </details>
                    <?php else: ?>
                        <input type="hidden" name="script" value="">
                        <input type="hidden" name="script_payload" value="manual">
                        <input type="hidden" name="script_parameter" value="">
                    <?php endif; ?>
            </div>
            <div class="fmforms-destination-mapping">
                <?php if ($mode !== 'odata_script'): ?>
                    <table class="widefat fmforms-mapping-table">
                        <caption class="screen-reader-text"><?= esc_html__('Submission field mapping', 'filemaker-forms'); ?></caption>
                        <thead>
                            <tr>
                                <th scope="col"><?= esc_html__('Form field', 'filemaker-forms'); ?></th>
                                <th scope="col"><?= esc_html__('Destination field', 'filemaker-forms'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($definition->fields as $index => $field): ?>
                                <?php $mapped = $mapping[$field->key] ?? ''; ?>
                                <tr>
                                    <th scope="row"><label for="<?= esc_attr('fm-target-map-'.$index); ?>"><?= esc_html($field->label->{$definition->default_locale} ?? $field->key); ?></label></th>
                                    <td>
                                        <select id="<?= esc_attr('fm-target-map-'.$index); ?>" name="<?= esc_attr('map_'.$index); ?>">
                                            <option value=""><?= esc_html__('Do not send this field', 'filemaker-forms'); ?></option>
                                            <?php if ($mapped !== '' && !in_array($mapped, $remoteFields, true)): ?>
                                                <option value="<?= esc_attr($mapped); ?>" selected><?= esc_html($mapped.' - '.__('Unavailable; choose another field', 'filemaker-forms')); ?></option>
                                            <?php endif; ?>
                                            <?php foreach ($remoteFields as $remote): ?>
                                                <option value="<?= esc_attr($remote); ?>" <?php selected($mapped, $remote); ?>><?= esc_html($remote); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="description"><?= esc_html__('Creates one new record from mapped values.', 'filemaker-forms'); ?></p>
                <?php else: ?>
                    <p class="fmforms-information"><?= esc_html__('The script receives all submission fields as JSON and owns record creation. Field mapping is not used.', 'filemaker-forms'); ?></p>
                <?php endif; ?>
            </div>
        </div>
        <input type="hidden" name="form_revision" value="<?= esc_attr((string) $record->revision); ?>">
        <input type="hidden" name="target_revision" value="<?= esc_attr((string) ($saved['revision'] ?? 0)); ?>">
        <input type="hidden" name="connection_revision" value="<?= esc_attr((string) ($connection['revision'] ?? 0)); ?>">
        <input type="hidden" name="mapping_complete" value="1">
        <button class="button button-primary" name="target_step" value="save"><?= esc_html__('Save submission destination', 'filemaker-forms'); ?></button>
                <?php else: ?>
            </div>
            <div class="fmforms-destination-mapping">
                <p class="fmforms-empty"><?= esc_html__('Choose a connection, file and layout or table, then load destination fields to review the mapping.', 'filemaker-forms'); ?></p>
            </div>
        </div>
                <?php endif; ?>
    </form>
</section>