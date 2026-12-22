<?php

declare(strict_types=1);

use FileMakerForms\Admin\LocalInboxPage;
use FileMakerForms\Admin\SettingsNavigation;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Submission\LocalInboxReader;
use FileMakerForms\Submission\LocalInboxSchema;
use FileMakerForms\Submission\LocalInboxSettings;
use FileMakerForms\Submission\LocalInboxStore;
use FileMakerForms\Submission\SubmissionTables;

beforeEach(function(): void {
    if (!function_exists('wp_insert_user') || SHORTINIT) {
        throw new RuntimeException('Use the full WordPress test configuration.');
    }

    require_once ABSPATH.'wp-admin/includes/template.php';

    $this->oldUser = get_current_user_id();
    $this->oldGet = $_GET;
    $this->oldPost = $_POST;
    $this->oldServer = $_SERVER;
    $this->oldFiles = $_FILES;
    $this->oldDays = get_option(LocalInboxSettings::OPTION, null);

    delete_option(LocalInboxSettings::OPTION);

    $GLOBALS['fm_access_test_users'] = [];

    wp_set_current_user(wordpressAccessUser('administrator'));

    $_GET = [];
    $_POST = [];
    $_FILES = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';

    $this->tables = new SubmissionTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();

    LocalInboxSchema::install($this->db, $this->tables);

    $this->store = new LocalInboxStore($this->db, $this->tables);
    $this->reader = new LocalInboxReader($this->db, $this->tables);
    $this->factoryCalls = 0;

    $this->factory = function(): LocalInboxReader {
        $this->factoryCalls++;

        return $this->reader;
    };

    $this->dieHandler = static function($message, $title, $args): never {
        throw new RuntimeException('TEST_INBOX_DENIED', (int) ($args['response'] ?? 500));
    };

    $this->dieFilter = fn(): Closure => $this->dieHandler;

    add_filter('wp_die_handler', $this->dieFilter, PHP_INT_MAX);
});

afterEach(function(): void {
    if (!isset($this->oldServer)) {
        return;
    }

    remove_filter('wp_die_handler', $this->dieFilter, PHP_INT_MAX);

    if (isset($this->tables, $this->db)) {
        $table = LocalInboxSchema::table($this->tables);

        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
    }

    delete_option(LocalInboxSettings::OPTION);

    if ($this->oldDays !== null) {
        update_option(LocalInboxSettings::OPTION, $this->oldDays, false);
    }

    wp_set_current_user(0);

    require_once ABSPATH.'wp-admin/includes/user.php';

    foreach ($GLOBALS['fm_access_test_users'] as $id) {
        delete_transient('fm_forms_inbox_notice_'.$id);
        wp_delete_user($id);
    }

    wp_set_current_user($this->oldUser);

    $_GET = $this->oldGet;
    $_POST = $this->oldPost;
    $_SERVER = $this->oldServer;
    $_FILES = $this->oldFiles;
});

it('opens through navigation with retention unconfigured', function(): void {
    $_GET['tab'] = 'inbox';

    $page = new LocalInboxPage($this->factory, clock: static fn(): int => 1794902400);
    $navigation = new SettingsNavigation(inbox: $page);

    ob_start();

    try {
        $navigation->render();
        $html = (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }

    expect($html)->toContain('tab=inbox', 'fm-inbox-days', 'name="intent" value="retention"');
    expect((new LocalInboxSettings())->days())->toBeNull();
});

it('denies unauthorized operations before opening storage', function(string $case, int $status): void {
    $id = inboxAdminEntry()->requestId;

    $_GET['entry'] = $id;

    if (in_array($case, ['nonce', 'guest-delete', 'editor-delete', 'confirmation', 'bound-nonce'], true)) {
        inboxPagePost('erase', ['request_id' => $id, 'confirm' => '1']);
    }

    if (str_starts_with($case, 'guest')) {
        wp_set_current_user(0);
    }

    if (str_starts_with($case, 'editor')) {
        wp_set_current_user(wordpressAccessUser('editor'));
    }

    if ($case === 'nonce') {
        $_POST['_wpnonce'] = 'forged';
    }

    if ($case === 'bound-nonce') {
        $_POST['request_id'] = inboxAdminEntry(2)->requestId;
    }

    if ($case === 'confirmation') {
        unset($_POST['confirm']);
    }

    if ($case === 'method') {
        $_SERVER['REQUEST_METHOD'] = 'DELETE';
    }

    try {
        inboxPageRun(new LocalInboxPage($this->factory));

        test()->fail('Expected denial.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('TEST_INBOX_DENIED');
        expect($e->getCode())->toBe($status);
    }

    expect($this->factoryCalls)->toBe(0);
})->with([
    ['guest-detail', 403],
    ['editor-detail', 403],
    ['guest-delete', 403],
    ['editor-delete', 403],
    ['nonce', 403],
    ['bound-nonce', 403],
    ['confirmation', 400],
    ['method', 405]
]);

it('escapes historical names labels and answers', function(): void {
    $definition = sourceImportDefinition(name: '<script>name()</script>');
    $definition->fields[] = (object) [
        'key' => 'message',
        'type' => 'textarea',
        'label' => (object) ['en_US' => '<img src=x onerror="label()">']
    ];

    $form = editorProjectionRecord($definition, state: 'active');
    $keys = ['email', 'message'];
    $entry = inboxAdminEntry(1, [
        'form' => $form,
        'context' => contextTestPlacement($form, ['deployedKeys' => $keys, 'siteId' => get_current_blog_id()]),
        'deployedKeys' => $keys,
        'envelope' => inboxTestEnvelope(['values' => (object) ['email' => 'private@example.com', 'message' => '</pre><script>answer()</script>']])
    ]);

    $this->store->save($entry);

    $_GET['entry'] = $entry->requestId;

    $html = inboxPageRun(new LocalInboxPage($this->factory, clock: static fn(): int => 1794902400))['html'];

    expect($html)->toContain('&lt;script&gt;name()', '&lt;script&gt;answer()');
    expect(fieldRenderNodes($html, '//script | //img[@onerror]')->length)->toBe(0);
    expect(fieldRenderNodes($html, '//form[input[@name="intent" and @value="erase"]]//input[@name="confirm"]')->length)->toBe(1);
});

it('saves retention prospectively with a redirect', function(): void {
    $entry = inboxAdminEntry(1, ['context' => contextTestPlacement(editorProjectionRecord(state: 'active'), ['siteId' => get_current_blog_id()])]);

    $this->store->save($entry);

    inboxPagePost('retention', ['days' => '30',]);

    $result = inboxPageRun(new LocalInboxPage($this->factory, static function(string $url): never {
        throw new InboxTestRedirect($url);
    }));

    expect($result['redirect'])->toBe(SettingsNavigation::url('inbox'));
    expect($result['html'])->toBe('');
    expect((new LocalInboxSettings())->days())->toBe(30);
    expect($this->reader->detail(get_current_blog_id(), $entry->requestId, $entry->receivedAt)['summary']['expires_at'])->toBe($entry->expiresAt);
});

it('requires confirmed POST deletion and redirects before output', function(): void {
    $entry = inboxAdminEntry(1, ['context' => contextTestPlacement(editorProjectionRecord(state: 'active'), ['siteId' => get_current_blog_id()])]);

    $this->store->save($entry);

    $_GET['entry'] = $entry->requestId;

    inboxPageRun(new LocalInboxPage($this->factory, clock: static fn(): int => 1794902400));

    expect($this->reader->detail(get_current_blog_id(), $entry->requestId, $entry->receivedAt)['summary']['state'])->toBe('stored');

    inboxPagePost('erase', ['request_id' => $entry->requestId, 'confirm' => '1']);

    $result = inboxPageRun(new LocalInboxPage($this->factory, static function(string $url): never {
        throw new InboxTestRedirect($url);
    }, static fn(): int => 1794902401));

    expect($result['html'])->toBe('');
    expect($result['redirect'])->toBe(SettingsNavigation::url('inbox'));
    expect($this->reader->detail(get_current_blog_id(), $entry->requestId, 1794902401)['answers'])->toBe([]);
});

it('makes no remote calls and hides raw storage failures', function(): void {
    $http = 0;
    $spy = static function ($pre) use (&$http) {
        $http++;

        return new WP_Error('unexpected_http');
    };

    add_filter('pre_http_request', $spy);

    try {
        $result = inboxPageRun(new LocalInboxPage($this->factory, clock: static fn(): int => 1794902400));

        expect($result['html'])->toContain('fm-inbox-days');

        $broken = static function(): LocalInboxReader {
            throw new RuntimeException('password=private /internal/path');
        };

        $result = inboxPageRun(new LocalInboxPage($broken));

        expect($result['html'])->toContain('notice-error');
        expect($result['html'])->not->toContain('password=private', '/internal/path');

        expect($http)->toBe(0);
    } finally {
        remove_filter('pre_http_request', $spy);
    }
});

it('rejects invalid retention without changing the saved choice', function(): void {
    (new LocalInboxSettings())->save(90);

    inboxPagePost('retention', ['days' => '999']);

    try {
        inboxPageRun(new LocalInboxPage($this->factory));

        test()->fail('Expected invalid retention denial.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('TEST_INBOX_DENIED');
        expect($e->getCode())->toBe(400);
    }

    expect((new LocalInboxSettings())->days())->toBe(90);
    expect($this->factoryCalls)->toBe(0);
});