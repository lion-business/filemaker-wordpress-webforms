<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\WordPressCatalogueStore;
use FileMakerForms\Editor\EditorFormsRestController;
use FileMakerForms\Editor\WordPressEditorCatalogue;

beforeEach(function(): void {
    if (!function_exists('wp_insert_user') || SHORTINIT) {
        throw new RuntimeException('Use the full WordPress test configuration.');
    }

    $this->oldUser = get_current_user_id();
    $this->oldServer = $_SERVER;
    $this->oldCookies = $_COOKIE;
    $this->oldRequest = $_REQUEST;
    $this->oldRestServer = rest_get_server();
    $this->hadAuthCookie = array_key_exists('wp_rest_auth_cookie', $GLOBALS);
    $this->oldAuthCookie = $GLOBALS['wp_rest_auth_cookie'] ?? null;
    $this->oldHooks = [];

    foreach (['rest_post_dispatch', 'rest_send_nocache_headers'] as $name) {
        $this->oldHooks[$name] = isset($GLOBALS['wp_filter'][$name]) ? clone $GLOBALS['wp_filter'][$name] : null;
    }

    require_once __DIR__.'/../Support/EditorRestTestServer.php';

    $GLOBALS['wp_rest_server'] = new EditorRestTestServer();
    $GLOBALS['fm_access_test_users'] = [];
    $GLOBALS['fm_access_test_posts'] = [];

    $this->admin = wordpressAccessUser('administrator');
    wordpressAccessLogin($this->admin);
    update_user_meta($this->admin, 'locale', 'en_US');

    $this->postId = wordpressAccessPost(['post_author' => $this->admin]);
    wp_create_nonce('wp_rest');

    $this->tables = new CatalogueTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();

    CatalogueSchema::install($this->db, $this->tables);

    $this->store = new WordPressCatalogueStore($this->db, $this->tables);
    $this->source = 'a0000000-0000-4000-8000-000000000001';
    $this->store->createManualSource($this->source, 'Private source');

    $definition = sourceImportDefinition('form_1');
    $definition->name = (object) ['en_US' => 'Contact', 'fr_FR' => 'Contact français'];
    $definition->fields[] = (object) [
        'key' => 'campaign',
        'type' => 'hidden',
        'label' => (object) ['en_US' => 'Campaign'],
        'default' => 'server-only-marker'
    ];

    $this->record = editorRestRecord(definition: $definition);
    editorRestSave($this->store, $this->record);

    $this->reader = new WordPressEditorCatalogue($this->db, $this->tables);
    $this->calls = 0;
    $this->controller = new EditorFormsRestController(function(): WordPressEditorCatalogue {
        $this->calls++;

        return $this->reader;
    });
    $this->controller->register();
});

afterEach(function(): void {
    if (!isset($this->oldRestServer)) {
        return;
    }

    foreach ($this->oldHooks as $name => $hook) {
        if ($hook === null) {
            unset($GLOBALS['wp_filter'][$name]);
        } else {
            $GLOBALS['wp_filter'][$name] = $hook;
        }
    }

    $GLOBALS['wp_rest_server'] = $this->oldRestServer;

    if ($this->hadAuthCookie) {
        $GLOBALS['wp_rest_auth_cookie'] = $this->oldAuthCookie;
    } else {
        unset($GLOBALS['wp_rest_auth_cookie']);
    }

    wp_set_current_user(0);

    foreach ($GLOBALS['fm_access_test_posts'] as $id) {
        wp_delete_post($id, true);
    }

    require_once ABSPATH.'wp-admin/includes/user.php';

    foreach ($GLOBALS['fm_access_test_users'] as $id) {
        wp_delete_user($id);
    }

    if (isset($this->db, $this->tables) && str_starts_with($this->tables->prefix, 'fmwt_')) {
        foreach ([$this->tables->legacyMap, $this->tables->forms, $this->tables->sources] as $table) {
            $this->db->run("DROP TABLE IF EXISTS `{$table}`");
        }
    }

    wp_set_current_user($this->oldUser);
    $_SERVER = $this->oldServer;
    $_COOKIE = $this->oldCookies;
    $_REQUEST = $this->oldRequest;
});

it('lists safe summaries and returns only projected fields in detail', function(): void {
    expect($this->calls)->toBe(0);

    $list = editorRestRequest(EditorFormsRestController::ROUTE, ['post_id' => $this->postId]);

    expect($list->get_status())->toBe(200);
    expect($list->get_data()['items'][0]['id'])->toBe($this->record->id);
    expect($list->get_data()['next_after'])->toBeNull();
    expect($list->get_headers()['Cache-Control'])->toContain('no-store');

    $detail = editorRestRequest(EditorFormsRestController::ROUTE.'/'.$this->record->id, ['post_id' => $this->postId]);

    expect($detail->get_status())->toBe(200);
    expect(array_column($detail->get_data()['fields'], 'key'))->toBe(['email']);

    $json = json_encode([$list->get_data(), $detail->get_data()], JSON_THROW_ON_ERROR);

    expect($json)->not->toContain('server-only-marker', 'source_id', 'definition_json', 'Private source', $this->source);
});

it('paginates by UUID and excludes retired forms while preserving current states', function(): void {
    editorRestSave($this->store, editorRestRecord(2, state: 'disabled'));
    editorRestSave($this->store, editorRestRecord(3, state: 'active'));

    $retired = editorRestRecord(4, present: false);
    editorRestSave($this->store, $retired);

    $params = ['post_id' => $this->postId, 'per_page' => '2'];
    $first = editorRestRequest(EditorFormsRestController::ROUTE, $params)->get_data();

    expect(array_column($first['items'], 'state'))->toBe(['draft', 'disabled']);
    expect($first['next_after'])->toBe($first['items'][1]['id']);

    $second = editorRestRequest(EditorFormsRestController::ROUTE, [...$params, 'after' => $first['next_after']])->get_data();

    expect(array_column($second['items'], 'state'))->toBe(['active']);
    expect($second['next_after'])->toBeNull();

    expect(editorRestRequest(EditorFormsRestController::ROUTE.'/'.$retired->id, $params)->get_status())->toBe(404);
});

it('uses the authenticated user locale rather than a caller supplied locale', function(): void {
    update_user_meta($this->admin, 'locale', 'fr_FR');

    $result = editorRestRequest(EditorFormsRestController::ROUTE.'/'.$this->record->id, ['post_id' => $this->postId, 'locale' => 'he_IL']);

    expect($result->get_data()['locale'])->toBe('fr_FR');
    expect($result->get_data()['name'])->toBe('Contact français');
});

it('denies guests and users who cannot edit the requested post before opening the catalogue', function(string $role, int $status): void {
    if ($role === 'guest') {
        wp_set_current_user(0);
    } else {
        wordpressAccessLogin(wordpressAccessUser($role));
    }

    $response = editorRestRequest(EditorFormsRestController::ROUTE, ['post_id' => $this->postId]);

    expect($response->get_status())->toBe($status);
    expect($response->get_headers()['Cache-Control'])->toContain('no-store');
    expect($this->calls)->toBe(0);
})->with([['guest', 401], ['subscriber', 403], ['author', 403]]);

it('allows an author to load forms for their own editable post', function(): void {
    $author = wordpressAccessUser('author');
    wordpressAccessLogin($author);

    $post = wordpressAccessPost(['post_type' => 'post', 'post_status' => 'draft', 'post_author' => $author]);

    expect(editorRestRequest(EditorFormsRestController::ROUTE, ['post_id' => $post])->get_status())->toBe(200);
});

it('uses core REST cookie nonce checks before endpoint access', function(string $nonce, int $status): void {
    $result = editorRestRequest(EditorFormsRestController::ROUTE, ['post_id' => $this->postId], $nonce);

    expect($result->get_status())->toBe($status);
    expect($this->calls)->toBe(0);
})->with([['', 401], ['invalid', 403]]);

it('rejects malformed pagination before opening the catalogue', function(array $changes): void {
    $result = editorRestRequest(EditorFormsRestController::ROUTE, array_replace(['post_id' => $this->postId], $changes));

    expect($result->get_status())->toBe(400);
    expect($this->calls)->toBe(0);
})->with([
    [['per_page' => 0]],
    [['per_page' => 21]],
    [['per_page' => '1.0']],
    [['per_page' => true]],
    [['per_page' => ['1']]],
    [['after' => '../private']],
    [['after' => ['private']]]
]);

it('does not accept malformed post contexts', function(mixed $id): void {
    expect(editorRestRequest(EditorFormsRestController::ROUTE, ['post_id' => $id])->get_status())->toBe(403);
    expect($this->calls)->toBe(0);
})->with([[0], ['1.0'], [true], [['1']], ['999999999999999999999']]);

it('returns 400 for an invalid UUID and 404 for an unknown UUID', function(): void {
    $params = ['post_id' => $this->postId];

    expect(editorRestRequest(EditorFormsRestController::ROUTE.'/123', $params)->get_status())->toBe(400);
    expect($this->calls)->toBe(0);
    expect(editorRestRequest(EditorFormsRestController::ROUTE.'/cccccccc-cccc-4ccc-8ccc-cccccccccccc', $params)->get_status())->toBe(404);
});

it('takes form identity from the route rather than a query override', function(): void {
    $response = editorRestRequest(EditorFormsRestController::ROUTE.'/'.$this->record->id,['post_id' => $this->postId, 'form_id' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc']);

    expect($response->get_status())->toBe(200);
    expect($response->get_data()['id'])->toBe($this->record->id);
});

it('does not write catalogue data or make HTTP requests while reading forms', function(): void {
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
        expect(editorRestRequest(EditorFormsRestController::ROUTE, ['post_id' => $this->postId])->get_status())->toBe(200);
        expect(editorRestRequest(EditorFormsRestController::ROUTE.'/'.$this->record->id, ['post_id' => $this->postId])->get_status())->toBe(200);

        expect($http)->toBe(0);
        expect($writes)->toBe([]);
    } finally {
        remove_filter('pre_http_request', $httpFilter);
        remove_filter('query', $queryFilter);
    }
});

it('returns generic backend errors without exception details', function(): void {
    $GLOBALS['wp_rest_server'] = new EditorRestTestServer();

    $controller = new EditorFormsRestController(static function(): WordPressEditorCatalogue {
        throw new RuntimeException('password=private /internal/database');
    });
    $controller->register();

    $result = editorRestRequest(EditorFormsRestController::ROUTE, ['post_id' => $this->postId]);

    expect($result->get_status())->toBe(503);
    expect($result->get_data()['code'])->toBe('fm_forms_editor_unavailable');
    expect(json_encode($result->get_data(), JSON_THROW_ON_ERROR))->not->toContain('password', '/internal');
});

it('rejects oversized stored definitions without exposing partial JSON', function(): void {
    $this->db->run($this->db->sql("UPDATE `{$this->tables->forms}` SET definition_json=%s WHERE id=%s", str_repeat('x', 1048577), $this->record->id));

    $result = editorRestRequest(EditorFormsRestController::ROUTE.'/'.$this->record->id, ['post_id' => $this->postId]);

    expect($result->get_status())->toBe(413);
    expect($result->get_data()['code'])->toBe('fm_forms_editor_too_large');
});

it('bounds aggregate catalogue reads and allows a smaller page', function(): void {
    $definition = sourceImportDefinition();
    $definition->fields = [];

    for ($i = 0; $i < 200; $i++) {
        $definition->fields[] = (object) [
            'key' => 'field_'.$i,
            'type' => 'text',
            'label' => (object) ['en_US' => str_repeat('L', 2000)],
            'help' => (object) ['en_US' => str_repeat('H', 2000)]
        ];
    }

    for ($i = 1; $i <= 3; $i++) {
        $definition->key = 'form_'.$i;
        editorRestSave($this->store, editorRestRecord($i, $definition));
    }

    $params = ['post_id' => $this->postId];

    expect(editorRestRequest(EditorFormsRestController::ROUTE, $params)->get_status())->toBe(413);
    expect(editorRestRequest(EditorFormsRestController::ROUTE, [...$params, 'per_page' => 1])->get_status())->toBe(200);
});