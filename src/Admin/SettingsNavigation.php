<?php

declare(strict_types=1);

namespace FileMakerForms\Admin;

use InvalidArgumentException;

defined('ABSPATH') || exit;

final class SettingsNavigation
{
    public const SLUG = 'filemaker-forms';
    private const TABS = ['settings', 'json-tester', 'manual-import', 'inbox', 'forms', 'connections', 'sources'];
    private SettingsPage $settings;
    private JsonTesterPage $tester;
    private ManualImportPage $manual;
    private LocalInboxPage|SubmissionJournalPage $inbox;
    private LocalFormsPage $forms;
    private ConnectionsPage $connections;
    private readonly ScriptSourcesPage $sources;
    private ?string $tab = null;

    public function __construct(
        ?SettingsPage $settings = null, 
        ?JsonTesterPage $tester = null, 
        ?ManualImportPage $manual = null, 
        ?LocalInboxPage $inbox = null, 
        ?LocalFormsPage $forms = null, 
        ?ConnectionsPage $connections = null,
        ?ScriptSourcesPage $sources = null
    ) 
    {
        $this->settings = $settings ?? new SettingsPage();
        $this->tester = $tester ?? new JsonTesterPage();
        $this->manual = $manual ?? new ManualImportPage();
        $this->inbox = $inbox ?? new SubmissionJournalPage();
        $this->forms = $forms ?? new LocalFormsPage();
        $this->connections = $connections ?? new ConnectionsPage();
        $this->sources = $sources ?? new ScriptSourcesPage();
    }

    public static function url(string $tab): string
    {
        if (!in_array($tab, self::TABS, true)) {
            throw new InvalidArgumentException('ADMIN_TAB_INVALID');
        }

        return admin_url('options-general.php?page='.self::SLUG.'&tab='.$tab);
    }

    public function prepare(): void
    {
        $this->requirePermission();

        if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'POST'], true)) {
            wp_die(esc_html__('This request method is not supported.', 'filemaker-forms'), '', ['response' => 405]);
        }

        if ($this->tab === null) {
            $tab = $_GET['tab'] ?? 'connections';

            if (!is_string($tab) || !in_array($tab, self::TABS, true)) {
                wp_die(esc_html__('The requested section is invalid.', 'filemaker-forms'), '', ['response' => 400]);
            }

            $this->tab = $tab;
        }

        $this->activeTool()?->prepare();
    }

    public function render(): void
    {
        $this->prepare();

        $tabs = [
            'connections' => __('Connections', 'filemaker-forms'),
            'sources' => __('Sync forms', 'filemaker-forms'),
            'forms' => __('Forms', 'filemaker-forms'),
            'json-tester' => __('JSON Validator', 'filemaker-forms'),
            'inbox' => __('Journal', 'filemaker-forms')
        ];
        ?>
        <div class="wrap fmforms-admin">
            <h1><?= esc_html__('FileMaker Forms', 'filemaker-forms'); ?></h1>
            <nav class="fmforms-navigation" aria-label="<?= esc_attr__('FileMaker Forms sections', 'filemaker-forms'); ?>">
                <?php foreach ($tabs as $tab => $label): ?>
                    <a href="<?= esc_url(self::url($tab)); ?>"<?php if ($this->tab === $tab): ?> aria-current="page"<?php endif; ?>><?= esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>
            <div class="fmforms-content"><?php ($this->activeTool() ?? $this->settings)->render(); ?></div>
        </div>
        <?php
    }

    private function activeTool(): JsonTesterPage|ManualImportPage|LocalInboxPage|LocalFormsPage|ConnectionsPage|ScriptSourcesPage|SubmissionJournalPage|null
    {
        return match ($this->tab) {
            'json-tester' => $this->tester,
            'manual-import' => $this->manual,
            'inbox' => $this->inbox,
            'forms' => $this->forms,
            'connections' => $this->connections,
            'sources' => $this->sources,
            default => null
        };
    }

    private function requirePermission(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage FileMaker Forms.', 'filemaker-forms'), '', ['response' => 403]);
        }
    }
}