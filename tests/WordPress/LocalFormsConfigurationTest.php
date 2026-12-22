<?php

declare(strict_types=1);

use FileMakerForms\Admin\LocalFormsPage;
use FileMakerForms\Admin\SettingsNavigation;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\WordPressCatalogueStore;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Editor\WordPressEditorCatalogue;
use FileMakerForms\Submission\LocalFormsWorkflow;
use FileMakerForms\Submission\LocalInboxBootstrap;
use FileMakerForms\Submission\LocalInboxSchema;
use FileMakerForms\Submission\LocalInboxSettings;
use FileMakerForms\Submission\LocalRoutingSchema;
use FileMakerForms\Submission\LocalRoutingStore;
use FileMakerForms\Submission\SubmissionTables;

beforeEach(function(): void {
    if (!function_exists('wp_insert_user') || SHORTINIT) {
        throw new RuntimeException('Use the full WordPress test configuration.');
    }

    require_once ABSPATH.'wp-admin/includes/template.php';

    $this->oldUser = get_current_user_id();
    $this->oldGet = $_GET;
    $this->oldPost = $_POST;
    $this->oldFiles = $_FILES;
    $this->oldServer = $_SERVER;
    $this->oldDays = get_option(LocalInboxSettings::OPTION, null);

    delete_option(LocalInboxSettings::OPTION);

    $GLOBALS['fm_access_test_users'] = [];

    wp_set_current_user(wordpressAccessUser('administrator'));

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = [];
    $_POST = [];
    $_FILES = [];

    $this->site = get_current_blog_id();

    $prefix = 'fmwt_'.bin2hex(random_bytes(6)).'_';

    $this->tables = new CatalogueTables($prefix);
    $this->submissionTables = new SubmissionTables($prefix);
    $this->db = new CatalogueConnection();

    CatalogueSchema::install($this->db, $this->tables);

    try {
        LocalInboxBootstrap::install($this->db, $this->submissionTables);
    } catch (RuntimeException $e) {
        throw new RuntimeException('LOCAL_ROUTING_SCHEMA_SETUP_FAILED: '.$this->db->last_error, 0, $e);
    }

    $this->catalogue = new WordPressCatalogueStore($this->db, $this->tables);
    $this->forms = new WordPressEditorCatalogue($this->db, $this->tables);
    $this->routes = new LocalRoutingStore($this->db, $this->submissionTables, static fn(): string => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd');
    $this->workflow = new LocalFormsWorkflow($this->catalogue, $this->forms, $this->routes, $this->site);
    $this->form = editorProjectionRecord();
    $this->catalogue->createSource($this->form->sourceId, 'Local test');

    editorRestSave($this->catalogue, $this->form);

    $this->calls = 0;
    $this->factory = function(): LocalFormsWorkflow {
        $this->calls++;

        return $this->workflow;
    };

    $this->dieHandler = static function($message, $title, $args): never {
        throw new RuntimeException('TEST_FORMS_DENIED', (int) ($args['response'] ?? 500));
    };

    $this->dieFilter = fn(): Closure => $this->dieHandler;

    add_filter('wp_die_handler', $this->dieFilter, PHP_INT_MAX);
});

afterEach(function(): void {
    if (!isset($this->oldServer)) {
        return;
    }

    remove_filter('wp_die_handler', $this->dieFilter, PHP_INT_MAX);

    if (isset($this->tables, $this->submissionTables, $this->db)) {
        foreach ([LocalRoutingSchema::table($this->submissionTables), LocalInboxSchema::table($this->submissionTables), $this->submissionTables->requests, $this->submissionTables->limits, 
            $this->tables->legacyMap, $this->tables->forms, $this->tables->sources] as $table) {
            $this->db->run("DROP TABLE IF EXISTS `{$table}`");
        }
    }

    delete_option(LocalInboxSettings::OPTION);

    if ($this->oldDays !== null) {
        update_option(LocalInboxSettings::OPTION, $this->oldDays, false);
    }

    wp_set_current_user(0);

    require_once ABSPATH.'wp-admin/includes/user.php';

    foreach ($GLOBALS['fm_access_test_users'] as $id) {
        wp_delete_user($id);
    }

    wp_set_current_user($this->oldUser);

    $_GET = $this->oldGet;
    $_POST = $this->oldPost;
    $_FILES = $this->oldFiles;
    $_SERVER = $this->oldServer;
});

it('starts unconfigured and requires explicit retention', function(): void {
    expect($this->workflow->route())->toBe(['revision' => 0, 'enabled' => false, 'destination_id' => null]);

    expect($this->routes->current($this->site))->toBeNull();
    expect(fn() => $this->workflow->configure(true, 0))->toThrow(ContractViolation::class, 'INBOX_RETENTION_REQUIRED');
    expect($this->workflow->route()['revision'])->toBe(0);
    expect($this->forms->find($this->form->id)->state)->toBe('draft');
});

it('persists routing revisions and rejects stale changes', function(): void {
    (new LocalInboxSettings())->save(90);

    $this->workflow->configure(true, 0);

    $first = $this->workflow->route();

    expect($first['revision'])->toBe(1);
    expect($this->routes->current($this->site)->policy->days)->toBe(90);
    expect($this->routes->current($this->site + 1))->toBeNull();

    $this->workflow->configure(false, 1);

    expect($this->routes->current($this->site))->toBeNull();
    expect(fn() => $this->workflow->configure(true, 1))->toThrow(ContractViolation::class, 'LOCAL_ROUTE_CHANGED');
    expect($this->workflow->route()['revision'])->toBe(2);
    expect($this->workflow->route()['destination_id'])->toBe($first['destination_id']);

    $this->workflow->configure(true, 2);

    LocalInboxBootstrap::install($this->db, $this->submissionTables);

    expect($this->workflow->route()['revision'])->toBe(3);
    expect($this->workflow->route()['enabled'])->toBeTrue();
});

it('activates explicitly and rejects stale form reviews', function(): void {
    $digest = hash('sha256', $this->form->definitionJson);

    expect(fn() => $this->workflow->setState($this->form->id, 'active', 0, $digest))->toThrow(ContractViolation::class, 'LOCAL_ROUTE_REQUIRED');
    expect($this->forms->find($this->form->id)->state)->toBe('draft');

    (new LocalInboxSettings())->save(90);

    $this->workflow->configure(true, 0);
    $this->workflow->setState($this->form->id, 'active', 0, $digest);

    expect($this->forms->find($this->form->id)->state)->toBe('active');
    expect((int) $this->catalogue->source($this->form->sourceId)['generation'])->toBe(1);
    expect(fn() => $this->workflow->setState($this->form->id, 'disabled', 0, $digest))->toThrow(ContractViolation::class, 'SOURCE_CHANGED');

    $this->workflow->configure(false, 1);
    $this->workflow->setState($this->form->id, 'disabled', 1, $digest);

    expect($this->forms->find($this->form->id)->state)->toBe('disabled');
});

it('rejects changed definitions and password activation atomically', function(): void {
    (new LocalInboxSettings())->save(90);

    $this->workflow->configure(true, 0);

    expect(fn() => $this->workflow->setState($this->form->id, 'active', 0, str_repeat('0', 64)))->toThrow(ContractViolation::class, 'FORM_CHANGED');

    $definition = sourceImportDefinition();
    $definition->fields[] = (object) ['key' => 'password', 'type' => 'password', 'label' => (object) ['en_US' => 'Password']];
    $form = editorProjectionRecord($definition);

    editorRestSave($this->catalogue, $form);

    expect(fn() => $this->workflow->setState($form->id, 'active', 0, hash('sha256', $form->definitionJson)))->toThrow(ContractViolation::class, 'INBOX_PASSWORD_FIELD_UNSUPPORTED');
    expect($this->forms->find($form->id)->state)->toBe('draft');
    expect((int) $this->catalogue->source($form->sourceId)['generation'])->toBe(0);
});

it('denies unauthorized actions before opening the workflow', function(string $case, int $status): void {
    localFormsPagePost(['intent' => 'route', 'enabled' => '1', 'revision' => '0']);

    if ($case === 'guest') {
        wp_set_current_user(0);
    }

    if ($case === 'editor') {
        wp_set_current_user(wordpressAccessUser('editor'));
    }

    if ($case === 'nonce') {
        $_POST['_wpnonce'] = 'forged';
    }

    if ($case === 'method') {
        $_SERVER['REQUEST_METHOD'] = 'DELETE';
    }

    try {
        localFormsPageRun(new LocalFormsPage($this->factory));

        test()->fail('Expected denial.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('TEST_FORMS_DENIED');
        expect($e->getCode())->toBe($status);
    }

    expect($this->calls)->toBe(0);
})->with([['guest', 403], ['editor', 403], ['nonce', 403], ['method', 405]]);

it('renders escaped names through navigation without remote calls', function(): void {
    $form = editorProjectionRecord(sourceImportDefinition(name: '<script>form()</script>'));

    editorRestSave($this->catalogue, $form);

    $_GET['tab'] = 'forms';
    $http = 0;
    $spy = static function($pre) use(&$http) {
        $http++;

        return new WP_Error('unexpected_http');
    };

    add_filter('pre_http_request', $spy);

    ob_start();

    try {
        (new SettingsNavigation(forms: new LocalFormsPage($this->factory)))->render();

        $html = (string) ob_get_contents();

        expect($html)->toContain('&lt;script&gt;form()');
        expect(fieldRenderNodes($html, '//table[contains(@class, "fmforms-forms-table")]/thead/tr/th')->length)->toBe(5);
        expect(fieldRenderNodes($html, '//input[@name="intent" and @value="state"]')->length)->toBe(1);
        expect(fieldRenderNodes($html, '//input[@name="confirm" and @required]')->length)->toBe(1);
        expect(fieldRenderNodes($html, '//script')->length)->toBe(0);
        expect($http)->toBe(0);
    } finally {
        ob_end_clean();

        remove_filter('pre_http_request', $spy);
    }
});

it('redirects after saving and requires activation confirmation', function(): void {
    (new LocalInboxSettings())->save(90);

    localFormsPagePost(['intent' => 'route', 'enabled' => '1', 'revision' => '0']);

    $redirect = static function(string $url): never {
        throw new InboxTestRedirect($url);
    };

    $result = localFormsPageRun(new LocalFormsPage($this->factory, $redirect));

    expect($result['html'])->toBe('');
    expect($result['redirect'])->toBe(SettingsNavigation::url('forms'));

    localFormsPagePost(['intent' => 'state', 'form_id' => $this->form->id, 'state' => 'active', 'generation' => '0', 'digest' => hash('sha256', $this->form->definitionJson)]);

    try {
        localFormsPageRun(new LocalFormsPage($this->factory, $redirect));

        test()->fail('Expected confirmation denial.');
    } catch (RuntimeException $e) {
        expect($e->getCode())->toBe(400);
    }

    expect($this->forms->find($this->form->id)->state)->toBe('draft');

    $_POST['confirm'] = '1';
    $result = localFormsPageRun(new LocalFormsPage($this->factory, $redirect));

    expect($result['html'])->toBe('');
    expect($this->forms->find($this->form->id)->state)->toBe('active');
});

it('rejects malformed destination references before opening the workflow', function(mixed $reference): void {
    $_GET['target_form'] = $reference;

    try {
        (new LocalFormsPage($this->factory))->prepare();
        test()->fail('Expected invalid destination reference rejection.');

    } catch (RuntimeException $error) {
        expect($error->getMessage())->toBe('TEST_FORMS_DENIED');
        expect($error->getCode())->toBe(400);

    }

    expect($this->calls)->toBe(0);

})->with(['empty' => [''], 'invalid' => ['invalid'], 'array' => [['invalid']]]);

it('loads the list for destination requests without handling their POST as an availability change', function(): void {
    $_GET['target_form'] = $this->form->id;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['target_step' => 'fields'];

    $page = new LocalFormsPage($this->factory);
    $page->prepare();
    $page->prepare();

    expect($this->calls)->toBe(1);
    expect($this->forms->find($this->form->id)->state)->toBe('draft');
});