<?php
declare(strict_types=1);

use FileMakerForms\Admin\JsonTesterPage;
use FileMakerForms\Json\JsonDefinitionTester;

beforeEach(function(): void {
    if (!function_exists('wp_insert_user') || SHORTINIT) {
        throw new RuntimeException('Use the full WordPress test configuration.');
    }

    require_once ABSPATH.'wp-admin/includes/template.php';

    $this->oldUser = get_current_user_id();
    $this->oldServer = $_SERVER;
    $this->oldPost = $_POST;
    $this->oldGet = $_GET;
    $this->oldFiles = $_FILES;
    $this->oldCookies = $_COOKIE;

    $GLOBALS['fm_access_test_users'] = [];

    wp_set_current_user(wordpressAccessUser('administrator'));

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = [];
    $_POST = [];
    $_FILES = [];

    // Warm nonce salts before the no-write assertion.
    wp_create_nonce(JsonTesterPage::ACTION);

    $this->dieHandler = static function($message, $title, $args): never {
        throw new RuntimeException('TEST_ADMIN_DENIED', (int) ($args['response'] ?? 500));
    };

    $this->dieFilter = fn(): Closure => $this->dieHandler;

    add_filter('wp_die_handler', $this->dieFilter, PHP_INT_MAX);
});

afterEach(function(): void {
    if (!isset($this->oldServer)) {
        return;
    }

    remove_filter('wp_die_handler', $this->dieFilter, PHP_INT_MAX);

    wp_set_current_user(0);
    require_once ABSPATH.'wp-admin/includes/user.php';

    foreach ($GLOBALS['fm_access_test_users'] as $id) {
        wp_delete_user($id);
    }

    wp_set_current_user($this->oldUser);

    $_SERVER = $this->oldServer;
    $_POST = $this->oldPost;
    $_GET = $this->oldGet;
    $_FILES = $this->oldFiles;
    $_COOKIE = $this->oldCookies;
});

it('registers its menu callback without performing validation', function(): void {
    $calls = 0;

    $tester = new JsonDefinitionTester(function(string $json) use(&$calls): stdClass {
        $calls++;
        throw new RuntimeException('Unexpected validation.');
    });

    $page = new JsonTesterPage($tester);
    $page->register();

    try {
        expect(has_action('admin_menu', [$page, 'registerMenu']))->not->toBeFalse();
        expect($calls)->toBe(0);
    } finally {
        remove_action('admin_menu', [$page, 'registerMenu']);
    }
});

it('shows an empty labelled editor and loads the example only on request', function(): void {
    $html = testerPageOutput(new JsonTesterPage());

    expect(testerTextarea($html))->toBe('');
    expect($html)->toContain('for="fm_forms_json"', 'name="_wpnonce"', 'aria-describedby="fm_forms_json_help"');

    $_GET['example'] = '1';

    $example = testerTextarea(testerPageOutput(new JsonTesterPage()));

    expect((new JsonDefinitionTester())->validate($example)['valid'])->toBeTrue();
});

it('validates a posted catalogue without altering JSON escape sequences', function(): void {
    $json = (new JsonDefinitionTester())->example();
    $json = str_replace('Contact', 'Contact \\u00e9 \\n \\\\ path', $json);

    testerPost($json);
    $html = testerPageOutput(new JsonTesterPage());

    expect($html)->toContain('notice-success');
    expect(testerTextarea($html))->toBe($json);
});

it('escapes hostile textarea content while preserving the submitted JSON', function(): void {
    $form = sourceImportDefinition();
    $form->name = (object) ['en_US' => '</textarea><script>alert("private")</script>'];
    $catalogue = json_decode(sourceImportJson([$form]), false, 64, JSON_THROW_ON_ERROR);
    $json = json_encode($catalogue, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    expect($json)->toContain('</textarea><script>');

    testerPost($json);
    $html = testerPageOutput(new JsonTesterPage());

    expect($html)->toContain('notice-success');
    expect($html)->not->toContain('</textarea><script>', '<script>alert');
    expect(testerTextarea($html))->toBe($json);
});

it('shows a stable error and preserves invalid input for correction', function(): void {
    testerPost('{ invalid');

    $html = testerPageOutput(new JsonTesterPage());

    expect($html)->toContain('notice-error', 'JSON_INVALID');
    expect(testerTextarea($html))->toBe('{ invalid');
});

it('rejects guests editors missing nonces and other methods before validation', function(string $case, int $status): void {
    $calls = 0;
    $tester = new JsonDefinitionTester(function(string $json) use(&$calls): stdClass {
        $calls++;
        throw new RuntimeException('Unexpected validation.');
    });

    testerPost('{}');

    if ($case === 'guest') {
        wp_set_current_user(0);
    }

    if ($case === 'editor') {
        wp_set_current_user(wordpressAccessUser('editor'));
    }

    if ($case === 'nonce') {
        $_POST['_wpnonce'] = 'invalid';
    }

    if ($case === 'method') {
        $_SERVER['REQUEST_METHOD'] = 'PUT';
    }

    try {
        testerPageOutput(new JsonTesterPage($tester));
        test()->fail('Expected denial.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('TEST_ADMIN_DENIED');
        expect($e->getCode())->toBe($status);
    }

    expect($calls)->toBe(0);
})->with([
    ['guest', 403],
    ['editor', 403],
    ['nonce', 403],
    ['method', 405]
]);

it('rejects array input uploads and oversized text without retaining it', function(string $case): void {
    testerPost('{}');

    if ($case === 'array') {
        $_POST['fm_forms_json'] = ['private'];
    }

    if ($case === 'upload') {
        $_FILES = ['unexpected' => ['name' => 'private.json']];
    }

    if ($case === 'large') {
        $_POST['fm_forms_json'] = str_repeat('x', 1048577);
    }

    $html = testerPageOutput(new JsonTesterPage());

    expect($html)->toContain('notice-error', $case === 'large' ? 'JSON_TOO_LARGE' : 'JSON_INPUT_INVALID');
    expect(testerTextarea($html))->toBe('');
})->with(['array', 'upload', 'large']);

it('does not make HTTP requests or write catalogue settings transients or pasted data', function(): void {
    testerPost((new JsonDefinitionTester())->example());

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
        expect(testerPageOutput(new JsonTesterPage()))->toContain('notice-success');
        expect($http)->toBe(0);
        expect($writes)->toBe([]);
    } finally {
        remove_filter('pre_http_request', $httpFilter);
        remove_filter('query', $queryFilter);
    }
});

it('places the result after the editor and distinguishes an empty catalogue', function(): void {
    testerPost('{"kind":"fm_forms.catalogue","schema_version":1,"forms":[]}');

    $html = testerPageOutput(new JsonTesterPage());

    expect($html)->toContain('Valid structure', 'Empty catalogue: validation succeeded. Nothing has been imported.');

    expect(fieldRenderNodes($html, '//section[contains(@class,"fmforms-validator-result")]//div[@role="status"]')->length)->toBe(1);
    expect(strpos($html, 'id="fmforms-validator-result-title"'))->toBeGreaterThan(strpos($html, '</textarea>'));

    expect(fieldRenderNodes($html, '//form//button[@type="submit"]')->length)->toBe(1);
});