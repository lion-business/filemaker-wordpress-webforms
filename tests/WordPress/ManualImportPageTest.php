<?php

declare(strict_types=1);

use FileMakerForms\Admin\ManualImportPage;
use FileMakerForms\Admin\SettingsNavigation;
use FileMakerForms\Admin\SettingsPage;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\ManualCatalogueWorkflow;
use FileMakerForms\Catalogue\WordPressCatalogueStore;

beforeEach(function(): void {
    if (!function_exists('wp_insert_user') || SHORTINIT) {
        throw new RuntimeException('Use the full WordPress test configuration.');
    }

    $this->oldUser = get_current_user_id();
    $this->oldServer = $_SERVER;
    $this->oldPost = $_POST;
    $this->oldGet = $_GET;
    $this->oldFiles = $_FILES;
    $this->oldCookies = $_COOKIE;

    $GLOBALS['fm_access_test_users'] = [];

    $this->admin = wordpressAccessUser('administrator');
    wordpressAccessLogin($this->admin);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    $_GET = [];
    $_FILES = [];

    wp_create_nonce(ManualImportPage::CREATE_ACTION);
    wp_create_nonce(ManualImportPage::IMPORT_ACTION);

    $scope = hash('sha256', json_encode([get_current_blog_id(), $this->admin, wp_get_session_token()], JSON_THROW_ON_ERROR));

    $this->noticeKey = 'fm_forms_manual_notice_'.hash('sha256', $scope);
    $this->tables = new CatalogueTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();

    CatalogueSchema::install($this->db, $this->tables);

    $this->store = new WordPressCatalogueStore($this->db, $this->tables);
    $this->workflow = manualWorkflowTest($this->store);
    $this->source = $this->workflow->createSource('Manual Україна עברית');
    $this->json = sourceImportJson([sourceImportDefinition()]);
    $this->calls = 0;

    $factory = function(): ManualCatalogueWorkflow {
        $this->calls++;

        return $this->workflow;
    };

    $redirect = static function(string $url): never {
        throw new ManualImportTestRedirect($url);
    };

    $this->page = static fn(): ManualImportPage => new ManualImportPage($factory, $redirect);
    $this->dieFilter = static fn(): Closure => static function ($message, $title, $args): never {
        throw new RuntimeException('TEST_ADMIN_DENIED', (int) ($args['response'] ?? 500));
    };

    add_filter('wp_die_handler', $this->dieFilter, PHP_INT_MAX);
});

afterEach(function(): void {
    if (!isset($this->oldServer)) {
        return;
    }

    remove_filter('wp_die_handler', $this->dieFilter, PHP_INT_MAX);
    delete_transient($this->noticeKey);

    wp_set_current_user(0);

    require_once ABSPATH.'wp-admin/includes/user.php';

    foreach ($GLOBALS['fm_access_test_users'] as $id) {
        wp_delete_user($id);
    }

    if (isset($this->tables, $this->db) && str_starts_with($this->tables->prefix, 'fmwt_')) {
        foreach ([$this->tables->legacyMap, $this->tables->forms, $this->tables->sources] as $table) {
            $this->db->run("DROP TABLE IF EXISTS `{$table}`");
        }
    }

    wp_set_current_user($this->oldUser);

    $_SERVER = $this->oldServer;
    $_POST = $this->oldPost;
    $_GET = $this->oldGet;
    $_FILES = $this->oldFiles;
    $_COOKIE = $this->oldCookies;
});

it('registers lazily and renders an empty labelled editor', function(): void {
    $page = ($this->page)();
    $page->register();

    try {
        expect(has_action('admin_menu', [$page, 'registerMenu']))->not->toBeFalse();
        expect($this->calls)->toBe(0);
    } finally {
        remove_action('admin_menu', [$page, 'registerMenu']);
    }

    $html = manualPageRun($page)['html'];

    expect(testerTextarea($html))->toBe('');
    expect($html)->toContain('for="fm_forms_json"', 'aria-describedby="fm_forms_json_help"');
    expect(manualPageReviewToken($html))->toBe('');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->sources}`"))->toBe('1');
});

it('creates a manual source and redirects without repeating creation on refresh', function(): void {
    manualPagePost('create', ['fm_source_name' => 'New manual source']);

    $result = manualPageRun(($this->page)());

    expect($result['redirect'])->not->toBeNull();

    parse_str((string) parse_url($result['redirect'], PHP_URL_QUERY), $query);

    expect(array_keys($query))->toBe(['page', 'tab', 'source']);
    expect($query['page'])->toBe('filemaker-forms');
    expect($query['tab'])->toBe('manual-import');
    expect($this->store->source($query['source'])['method'])->toBe('manual');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->sources}`"))->toBe('2');

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    $_GET = $query;

    expect(manualPageRun(($this->page)())['html'])->toContain('notice-success');
    expect(manualPageRun(($this->page)())['html'])->not->toContain('notice-success');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->sources}`"))->toBe('2');
});

it('previews exact JSON without HTTP requests or database writes', function(): void {
    $json = $this->json." \n";

    manualPagePost('preview', ['fm_source_id' => $this->source, 'fm_forms_json' => $json]);

    $http = 0;
    $writes = [];

    $httpFilter = function($pre) use(&$http) {
        $http++;

        return new WP_Error('unexpected_http');
    };

    $queryFilter = function(string $query) use(&$writes): string {
        if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP|TRUNCATE)\b/i', $query) === 1) {
            $writes[] = $query;
        }

        return $query;
    };

    add_filter('pre_http_request', $httpFilter);
    add_filter('query', $queryFilter);

    try {
        $result = manualPageRun(($this->page)());

        expect($result['redirect'])->toBeNull();
        expect(manualPageReviewToken($result['html']))->not->toBe('');
        expect(testerTextarea($result['html']))->toBe($json);
        expect($result['html'])->toContain('contact', 'value="apply"');
        expect($writes)->toBe([]);
        expect($http)->toBe(0);
    } finally {
        remove_filter('pre_http_request', $httpFilter);
        remove_filter('query', $queryFilter);
    }

    expect($this->store->source($this->source)['generation'])->toBe('0');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
});

it('applies only a reviewed import as Draft and rejects replay', function(): void {
    $fields = ['fm_source_id' => $this->source, 'fm_forms_json' => $this->json];

    manualPagePost('preview', $fields);

    $fields['fm_review_token'] = manualPageReviewToken(manualPageRun(($this->page)())['html']);

    manualPagePost('apply', $fields);

    $redirect = manualPageRun(($this->page)())['redirect'];

    expect($redirect)->not->toBeNull();

    parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);

    expect(array_keys($query))->toBe(['page', 'tab', 'source']);
    expect($query['page'])->toBe('filemaker-forms');
    expect($query['tab'])->toBe('manual-import');
    expect($this->store->source($this->source)['generation'])->toBe('1');
    expect($this->db->rows("SELECT state,present FROM `{$this->tables->forms}`"))->toBe([['state' => 'draft', 'present' => '1']]);

    $flash = get_transient($this->noticeKey);

    expect(array_keys($flash))->toBe(['source', 'kind', 'counts']);
    expect($flash['counts']['added'])->toBe(1);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    $_GET = $query;

    expect(manualPageRun(($this->page)())['html'])->toContain('notice-success');
    expect(manualPageRun(($this->page)())['html'])->not->toContain('notice-success');

    manualPagePost('apply', $fields);

    $result = manualPageRun(($this->page)());

    expect($result['redirect'])->toBeNull();
    expect($result['html'])->toContain('SOURCE_CHANGED');
    expect(manualPageReviewToken($result['html']))->toBe('');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('1');
});

it('requires a fresh review after editing JSON switching source tampering or changing session', function(string $case): void {
    $fields = ['fm_source_id' => $this->source, 'fm_forms_json' => $this->json];

    manualPagePost('preview', $fields);

    $fields['fm_review_token'] = manualPageReviewToken(manualPageRun(($this->page)())['html']);

    if ($case === 'json') {
        $fields['fm_forms_json'] .= ' ';
    }

    if ($case === 'source') {
        $fields['fm_source_id'] = $this->workflow->createSource('Other');
    }

    if ($case === 'token') {
        $fields['fm_review_token'] .= 'x';
    }

    if ($case === 'session') {
        wordpressAccessLogin($this->admin);
    }

    if ($case === 'user') {
        wordpressAccessLogin(wordpressAccessUser('administrator'));
    }

    manualPagePost('apply', $fields);

    $result = manualPageRun(($this->page)());

    expect($result['html'])->toContain('IMPORT_PREVIEW_INVALID');
    expect(testerTextarea($result['html']))->toBe($fields['fm_forms_json']);
    expect(manualPageReviewToken($result['html']))->toBe('');
    expect($this->store->source($this->source)['generation'])->toBe('0');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
})->with(['json', 'source', 'token', 'session', 'user']);

it('denies access before opening the catalogue service', function(string $case, int $status): void {
    manualPagePost('preview', ['fm_source_id' => $this->source, 'fm_forms_json' => $this->json]);

    if ($case === 'guest') {
        wp_set_current_user(0);
    }

    if ($case === 'editor') {
        wordpressAccessLogin(wordpressAccessUser('editor'));
    }

    if ($case === 'nonce') {
        $_POST['fm_import_nonce'] = 'invalid';
    }

    if ($case === 'missing') {
        unset($_POST['fm_import_nonce']);
    }

    if ($case === 'cross') {
        $_POST['fm_import_nonce'] = wp_create_nonce(ManualImportPage::CREATE_ACTION);
    }

    if ($case === 'method') {
        $_SERVER['REQUEST_METHOD'] = 'PUT';
    }

    if ($case === 'intent') {
        $_POST['fm_intent'] = 'delete';
    }

    try {
        manualPageRun(($this->page)());
        test()->fail('Expected denial.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('TEST_ADMIN_DENIED');
        expect($e->getCode())->toBe($status);
    }

    expect($this->calls)->toBe(0);
})->with([
    ['guest', 403],
    ['editor', 403],
    ['nonce', 403],
    ['missing', 403],
    ['cross', 403],
    ['method', 405],
    ['intent', 400]
]);

it('rejects malformed input without importing', function(string $case, string $error): void {
    manualPagePost('preview', ['fm_source_id' => $this->source, 'fm_forms_json' => $this->json]);

    if ($case === 'array') {
        $_POST['fm_forms_json'] = ['private'];
    }

    if ($case === 'upload') {
        $_FILES = ['unexpected' => ['name' => 'private.json']];
    }

    if ($case === 'large') {
        $_POST['fm_forms_json'] = str_repeat('x', 1048577);
    }

    if ($case === 'syntax') {
        $_POST['fm_forms_json'] = '{ invalid';
    }

    $result = manualPageRun(($this->page)());

    expect($result['html'])->toContain('notice-error', $error);
    expect(testerTextarea($result['html']))->toBe($case === 'syntax' ? '{ invalid' : '');
    expect(manualPageReviewToken($result['html']))->toBe('');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
})->with([
    ['array', 'FORM_INPUT_INVALID'],
    ['upload', 'FORM_INPUT_INVALID'],
    ['large', 'JSON_TOO_LARGE'],
    ['syntax', 'JSON_INVALID']
]);

it('requires a real administrator session before creating a source', function(): void {
    unset($_COOKIE[LOGGED_IN_COOKIE]);

    manualPagePost('create', ['fm_source_name' => 'No session']);

    $result = manualPageRun(($this->page)());

    expect($result['redirect'])->toBeNull();
    expect($result['html'])->toContain('MANUAL_OPERATION_UNCONFIRMED');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->sources}`"))->toBe('1');
});

it('does not expose nonmanual sources or accept them through a forged selection', function(): void {
    $other = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    $this->store->createSource($other, 'API source');

    expect(manualPageRun(($this->page)())['html'])->not->toContain($other);

    manualPagePost('preview', ['fm_source_id' => $other, 'fm_forms_json' => $this->json]);

    $html = manualPageRun(($this->page)())['html'];

    expect($html)->toContain('SOURCE_NOT_MANUAL');
    expect(manualPageReviewToken($html))->toBe('');
    expect($this->store->source($other)['generation'])->toBe('0');
});

it('escapes source names and hostile textarea content without altering JSON', function(): void {
    $source = $this->workflow->createSource('<script>alert("source")</script>');
    $form = sourceImportDefinition();

    $form->name = (object) ['en_US' => '</textarea><script>alert("private")</script>'];

    $json = json_encode(json_decode(sourceImportJson([$form]), false, 64, JSON_THROW_ON_ERROR), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    manualPagePost('preview', ['fm_source_id' => $source, 'fm_forms_json' => $json]);

    $html = manualPageRun(($this->page)())['html'];

    expect($html)->not->toContain('<script>', '</textarea><script>');
    expect(testerTextarea($html))->toBe($json);
    expect(manualPageReviewToken($html))->not->toBe('');
});

it('keeps a selected source visible beyond the first listing page', function(): void {
    for ($i = 0; $i < 21; $i++) {
        $last = $this->workflow->createSource('Source '.$i);
    }

    manualPagePost('preview', ['fm_source_id' => $last, 'fm_forms_json' => $this->json]);

    $html = manualPageRun(($this->page)())['html'];
    $dom = new DOMDocument();

    $dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

    $selected = (new DOMXPath($dom))->query('//select[@name="fm_source_id"]/option[@selected]');

    expect($selected->length)->toBe(1);
    expect($selected->item(0)->getAttribute('value'))->toBe($last);
    expect(manualPageReviewToken($html))->not->toBe('');
});

it('does not report a committed import as failed if its success notice cannot be stored', function(): void {
    $fields = ['fm_source_id' => $this->source, 'fm_forms_json' => $this->json];

    manualPagePost('preview', $fields);

    $fields['fm_review_token'] = manualPageReviewToken(manualPageRun(($this->page)())['html']);

    manualPagePost('apply', $fields);

    $filter = static function(): never {
        throw new RuntimeException('NOTICE_STORAGE_FAILED');
    };

    add_filter('pre_set_transient_'.$this->noticeKey, $filter);

    try {
        expect(manualPageRun(($this->page)())['redirect'])->not->toBeNull();
    } finally {
        remove_filter('pre_set_transient_'.$this->noticeKey, $filter);
    }

    expect($this->store->source($this->source)['generation'])->toBe('1');
});

it('loads the example explicitly and does not trust success flags in the URL', function(): void {
    $_GET = ['source' => $this->source, 'example' => '1', 'notice' => 'imported'];
    $html = manualPageRun(($this->page)())['html'];

    expect(testerTextarea($html))->not->toBe('');
    expect($html)->not->toContain('notice-success');
    expect(manualPageReviewToken($html))->toBe('');
    expect($this->store->source($this->source)['generation'])->toBe('0');
});

it('keeps the explicit settings route outside the primary navigation', function(): void {
    $_GET = ['tab' => 'settings'];
    $settings = new class extends SettingsPage {
        public function render(): void
        {
            echo 'existing-settings-screen';
        }
    };

    $html = manualPageRun(new SettingsNavigation(settings: $settings, manual: ($this->page)()))['html'];

    expect($this->calls)->toBe(0);
    expect($html)->toContain('existing-settings-screen', 'JSON Validator', 'Sync forms');

    expect(fieldRenderNodes($html, '//nav[contains(@class, "fmforms-navigation")]/a')->length)->toBe(5);
    expect(fieldRenderNodes($html, '//nav[contains(@class, "fmforms-navigation")]/a[contains(@href, "manual-import")]')->length)->toBe(0);

    expect($html)->not->toContain('name="fm_source_id"', 'name="fm_forms_json"');
});

it('posts JSON validation to the selected tab without importing', function(): void {
    $_GET = ['tab' => 'json-tester'];
    testerPost($this->json);

    $html = manualPageRun(new SettingsNavigation(manual: ($this->page)()))['html'];

    expect($html)->toContain('notice-success');
    expect(testerTextarea($html))->toBe($this->json);
    expect($this->calls)->toBe(0);
    expect($html)->toContain(esc_url(SettingsNavigation::url('json-tester')));
});

it('previews and applies through the manual tab then redirects back to that tab', function(): void {
    $_GET = ['tab' => 'manual-import'];
    $fields = ['fm_source_id' => $this->source, 'fm_forms_json' => $this->json];

    manualPagePost('preview', $fields);

    $preview = manualPageRun(new SettingsNavigation(manual: ($this->page)()));

    expect($preview['redirect'])->toBeNull();
    expect($preview['html'])->toContain(esc_url(SettingsNavigation::url('manual-import')));

    $fields['fm_review_token'] = manualPageReviewToken($preview['html']);
    expect($fields['fm_review_token'])->not->toBe('');

    manualPagePost('apply', $fields);

    $result = manualPageRun(new SettingsNavigation(manual: ($this->page)()));

    expect($result['html'])->toBe('');
    expect($result['redirect'])->not->toBeNull();

    parse_str((string) parse_url($result['redirect'], PHP_URL_QUERY), $query);

    expect($query)->toBe(['page' => SettingsNavigation::SLUG, 'tab' => 'manual-import', 'source' => $this->source]);
    expect($this->store->source($this->source)['generation'])->toBe('1');

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    $_GET = $query;

    expect(manualPageRun(new SettingsNavigation(manual: ($this->page)()))['html'])->toContain('notice-success');
});

it('rejects invalid settings routes before opening the manual source connection', function(mixed $tab): void {
    $_GET = ['tab' => $tab];

    try {
        manualPageRun(new SettingsNavigation(manual: ($this->page)()));

        test()->fail('Expected denial.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('TEST_ADMIN_DENIED');
        expect($e->getCode())->toBe(400);
    }

    expect($this->calls)->toBe(0);
})->with([['unknown'], ['../manual-import'], [['manual-import']]]);

it('protects the shared settings page before rendering either tool', function(): void {
    wp_set_current_user(0);
    $_GET = ['tab' => 'manual-import'];

    try {
        manualPageRun(new SettingsNavigation(manual: ($this->page)()));

        test()->fail('Expected denial.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('TEST_ADMIN_DENIED');
        expect($e->getCode())->toBe(403);
    }

    expect($this->calls)->toBe(0);
});