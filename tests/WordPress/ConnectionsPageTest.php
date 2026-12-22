<?php

declare(strict_types=1);

use FileMakerForms\Admin\ConnectionsPage;
use FileMakerForms\Admin\SettingsNavigation;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Connections\ConnectionAdminWorkflow;
use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Connections\ConnectionSecretCipher;
use FileMakerForms\Connections\ConnectionStore;

beforeEach(function(): void {
    require_once ABSPATH.'wp-admin/includes/template.php';

    $this->oldUser = get_current_user_id();
    $this->oldGet = $_GET;
    $this->oldPost = $_POST;
    $this->oldServer = $_SERVER;
    $this->oldFiles = $_FILES;

    $GLOBALS['fm_access_test_users'] = [];
    wp_set_current_user(wordpressAccessUser('administrator'));

    $_GET = [];
    $_POST = [];
    $_FILES = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';

    $this->prefix = 'fmwt_'.bin2hex(random_bytes(6)).'_';
    $this->db = new CatalogueConnection();
    ConnectionSchema::install($this->db, $this->prefix);
    $this->table = ConnectionSchema::table($this->prefix);

    $this->store = new ConnectionStore($this->db, $this->prefix, static fn(): ConnectionSecretCipher => new ConnectionSecretCipher(str_repeat('k', 32)));
    $this->workflow = new ConnectionAdminWorkflow(fn(): ConnectionStore => $this->store);
    $this->factoryCalls = 0;
    $this->factory = function(): ConnectionAdminWorkflow {
        $this->factoryCalls++;

        return $this->workflow;
    };

    $this->redirect = static function(string $url): never {
        throw new ConnectionsTestRedirect($url);
    };

    $this->dieFilter = static fn(): Closure => static function($message, $title, $args): never {
        throw new RuntimeException('TEST_CONNECTIONS_DENIED', (int) ($args['response'] ?? 500));
    };

    add_filter('wp_die_handler', $this->dieFilter, PHP_INT_MAX);

    $this->httpCalls = 0;
    $this->httpFilter = function() {
        $this->httpCalls++;

        return new WP_Error('UNEXPECTED_CONNECTIONS_PAGE_HTTP');
    };

    add_filter('pre_http_request', $this->httpFilter, PHP_INT_MAX);
});

afterEach(function(): void {
    remove_filter('wp_die_handler', $this->dieFilter, PHP_INT_MAX);
    remove_filter('pre_http_request', $this->httpFilter, PHP_INT_MAX);

    if (isset($this->prefix, $this->db) && str_starts_with($this->prefix, 'fmwt_')) {
        $table = ConnectionSchema::table($this->prefix);
        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
    }

    wp_set_current_user(0);
    require_once ABSPATH.'wp-admin/includes/user.php';

    foreach ($GLOBALS['fm_access_test_users'] as $id) {
        delete_transient('fm_forms_connection_test_'.$id);
        wp_delete_user($id);
    }

    wp_set_current_user($this->oldUser);
    $_GET = $this->oldGet;
    $_POST = $this->oldPost;
    $_SERVER = $this->oldServer;
    $_FILES = $this->oldFiles;

    if (isset($this->db)) {
        $this->db->close();
    }
});

it('opens through navigation without remote calls', function(): void {
    $_GET['tab'] = 'connections';
    $page = new ConnectionsPage($this->factory, $this->redirect);
    $navigation = new SettingsNavigation(connections: $page);

    ob_start();

    try {
        $navigation->render();
        $html = (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }

    expect($html)->toContain('tab=connections', 'fm-connection-name', 'fm-connection-secret-action');
    expect($this->httpCalls)->toBe(0);
});

it('creates a connection and redirects before producing output', function(): void {
    connectionsPagePost();

    $result = connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect));

    expect($result['html'])->toBe('');
    expect($result['redirect'])->toContain('tab=connections', 'saved=1');
    expect($this->store->page(get_current_blog_id())['items'])->toHaveCount(1);
    expect($this->httpCalls)->toBe(0);
});

it('shows stored configuration with blank credential controls', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $_GET['connection'] = $saved['id'];
    $result = connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect));
    $html = $result['html'];

    expect($html)->toContain('Primary FileMaker', 'https://fm.example.test');
    expect($html)->not->toContain('private-api-user', 'private-api-password', 'fmcred1.');
    expect(fieldRenderNodes($html, '//input[@name="username" and @value=""]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//input[@name="password" and @value=""]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//select[@name="secret_action"]/option[@value="keep" and @selected]')->length)->toBe(1);
    expect($this->httpCalls)->toBe(0);
});

it('updates with keep and then clears credentials while disabling', function(): void {
    $saved = connectionWorkflowSave($this->workflow);

    connectionsPagePost(['id' => $saved['id'], 'revision' => '1', 'name' => 'Renamed', 'secret_action' => 'keep', 'username' => '', 'password' => '']);
    connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect));

    $updated = $this->store->find(get_current_blog_id(), $saved['id']);

    expect($updated['name'])->toBe('Renamed');
    expect($updated['revision'])->toBe(2);
    expect($updated['has_credentials'])->toBeTrue();

    connectionsPagePost(['id' => $saved['id'], 'revision' => '2', 'enabled' => '0', 'secret_action' => 'clear', 'username' => '', 'password' => '']);
    connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect));

    $cleared = $this->store->find(get_current_blog_id(), $saved['id']);

    expect($cleared['enabled'])->toBeFalse();
    expect($cleared['has_credentials'])->toBeFalse();
    expect($this->httpCalls)->toBe(0);
});

it('escapes stored connection names', function(): void {
    $saved = connectionWorkflowSave($this->workflow, ['name' => '<script>alert(1)</script>']);
    $_GET['connection'] = $saved['id'];
    $html = connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect))['html'];

    expect($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;');
    expect(fieldRenderNodes($html, '//script')->length)->toBe(0);
});

it('rejects stale edits without replacing the saved connection', function(): void {
    $saved = connectionWorkflowSave($this->workflow);

    connectionsPagePost(['id' => $saved['id'], 'revision' => '0', 'name' => 'Stale name']);

    try {
        connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect));
        test()->fail('Expected a stale revision rejection.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('TEST_CONNECTIONS_DENIED');
        expect($e->getCode())->toBe(409);
    }

    expect($this->store->find(get_current_blog_id(), $saved['id'])['name'])->toBe('Primary FileMaker');
});

it('denies unauthorized requests before opening the workflow', function(string $case, int $status): void {
    if ($case === 'guest') {
        wp_set_current_user(0);
    } elseif ($case === 'editor') {
        wp_set_current_user(wordpressAccessUser('editor'));
    } elseif ($case === 'nonce') {
        connectionsPagePost();
        $_POST['_wpnonce'] = 'forged';
    } elseif ($case === 'method') {
        $_SERVER['REQUEST_METHOD'] = 'DELETE';
    } elseif ($case === 'query') {
        $_GET['connection'] = ['invalid'];
    }

    try {
        connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect));
        test()->fail('Expected denial.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('TEST_CONNECTIONS_DENIED');
        expect($e->getCode())->toBe($status);
    }

    expect($this->factoryCalls)->toBe(0);
    expect($this->httpCalls)->toBe(0);
})->with([['guest', 403], ['editor', 403], ['nonce', 403], ['method', 405], ['query', 400]]);

it('runs an explicit test and displays only its safe result', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('page-session-token'), dataApiProtocolReply()]);

    $this->workflow = connectionProbeTestWorkflow($this->store, $wire);

    connectionsPageTestPost($saved['id']);

    $post = connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect));

    expect($post['html'])->toBe('');
    expect($post['redirect'])->toContain('connection='.$saved['id']);
    expect($wire->requests)->toHaveCount(2);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    $_GET = ['connection' => $saved['id']];

    $html = connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect))['html'];

    expect($html)->toContain('Authentication succeeded and the test session was closed.');
    expect($html)->not->toContain('page-session-token', 'private-api-user', 'private-api-password');
    expect($wire->requests)->toHaveCount(2);
});

it('creates and reopens an OData connection with its connector selected', function(): void {
    connectionsPagePost(['connector' => 'odata']);

    $post = connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect));

    expect($post['redirect'])->toContain('saved=1');

    $saved = $this->store->page(get_current_blog_id())['items'][0];

    expect($saved['connector'])->toBe('odata');

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    $_GET = ['connection' => $saved['id']];

    $html = connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect))['html'];

    expect(fieldRenderNodes($html, '//select[@name="connector"]/option[@value="odata" and @selected]')->length)->toBe(1);
    expect($html)->not->toContain('private-api-user', 'private-api-password', 'fmcred1.');
    expect($this->httpCalls)->toBe(0);
});

it('shows the OData test result without claiming a session was closed', function(): void {
    $saved = connectionWorkflowSave($this->workflow, ['connector' => 'odata']);

    set_transient('fm_forms_connection_test_'.get_current_user_id(), ['id' => $saved['id'], 'revision' => $saved['revision'], 'logout_confirmed' => true], 60);

    $_GET = ['connection' => $saved['id']];

    $html = connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect))['html'];
    
    expect($html)->toContain('Authentication succeeded and the selected database responded. No script was run.');
    expect($html)->not->toContain('Authentication succeeded and the test session was closed.');
});

it('saves and reopens DSN and database fields without a server URL', function(): void {
    connectionsPagePost(['connector' => 'odbc', 'base_url' => '', 'dsn' => 'FM Test', 'database' => 'Test File']);

    $post = connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect));

    expect($post['redirect'])->toContain('saved=1');

    $saved = $this->store->page(get_current_blog_id())['items'][0];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    $_GET = ['connection' => $saved['id']];

    $html = connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect))['html'];

    expect(fieldRenderNodes($html, '//input[@name="dsn" and @value="FM Test"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//input[@name="database" and @value="Test File"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//input[@name="base_url" and @value=""]')->length)->toBe(1);

    expect($html)->not->toContain('private-api-user', 'private-api-password', 'odbc://', '&quot;dsn&quot;');

    expect($this->httpCalls)->toBe(0);
});

it('opens Connections by default with the five approved sections', function(): void {
    $navigation = new SettingsNavigation(connections: new ConnectionsPage($this->factory, $this->redirect));

    ob_start();

    try {
        $navigation->render();
        $html = (string) ob_get_contents();

    } finally {
        ob_end_clean();

    }

    $links = fieldRenderNodes($html, '//nav[contains(@class, "fmforms-navigation")]/a');
    $labels = [];

    foreach ($links as $link) {
        $labels[] = trim($link->textContent);
    }

    expect($labels)->toBe(['Connections', 'Sync forms', 'Forms', 'JSON Validator', 'Journal']);
    expect(fieldRenderNodes($html, '//nav[contains(@class, "fmforms-navigation")]/a[@aria-current="page"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//nav[contains(@class, "fmforms-navigation")]/a[@aria-current="page"]')->item(0)?->getAttribute('href'))->toBe(SettingsNavigation::url('connections'));
    expect($this->httpCalls)->toBe(0);
});

it('marks the selected connection and keeps save and test separate', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $_GET['connection'] = $saved['id'];
    $html = connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect))['html'];
    $selected = fieldRenderNodes($html, '//a[contains(@class, "fmforms-connection-link")][@aria-current="true"]');

    expect($selected->length)->toBe(1);
    expect($selected->item(0)?->textContent)->toContain('Primary FileMaker');

    expect(fieldRenderNodes($html, '//form[@data-fmforms-connection-editor]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//form[@data-fmforms-connection-editor]//input[@name="intent" and @value="test"]')->length)->toBe(0);
    expect(fieldRenderNodes($html, '//form[not(@data-fmforms-connection-editor)]//input[@name="intent" and @value="test"]')->length)->toBe(1);

    expect($html)->not->toContain('private-api-user', 'private-api-password');
    expect($this->httpCalls)->toBe(0);
});

it('offers a blank new editor without selecting a saved connection', function(): void {
    connectionWorkflowSave($this->workflow);

    $html = connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect))['html'];

    expect(fieldRenderNodes($html, '//a[contains(@class, "fmforms-connection-link")][@aria-current="true"]')->length)->toBe(0);
    expect(fieldRenderNodes($html, '//form[@data-fmforms-connection-editor]//input[@name="id" and @value=""]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//input[@name="intent" and @value="test"]')->length)->toBe(0);

    expect($this->httpCalls)->toBe(0);
});

it('saves and renders network access through the connection editor', function(): void {
    connectionsPagePost(['connector' => 'odata', 'network_addresses' => '192.168.10.20']);

    $saveResult = connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect));

    expect($saveResult['redirect'])->toBeString();

    $saved = $this->workflow->page()['items'][0];
    expect($saved['network_addresses'])->toBe(['192.168.10.20']);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    $_GET['connection'] = $saved['id'];

    $result = connectionsPageRun(new ConnectionsPage($this->factory, $this->redirect));

    expect(fieldRenderNodes($result['html'], '//textarea[@name="network_addresses"]')->item(0)?->textContent)->toBe('192.168.10.20');
    expect($result['html'])->not->toContain('FILEMAKER_FORMS_NETWORK_ALLOWLIST');
    expect($this->httpCalls)->toBe(0);
});