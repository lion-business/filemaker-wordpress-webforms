<?php

declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Presentation\CanonicalFormRenderer;
use FileMakerForms\Presentation\CanonicalPublicBlocks;
use FileMakerForms\Presentation\ResolvedCanonicalPlacement;
use FileMakerForms\Presentation\SavedPlacementIndex;

beforeEach(function(): void {
    if (!function_exists('wp_insert_post') || SHORTINIT) {
        throw new RuntimeException('Use the full WordPress test configuration.');
    }

    $this->oldUser = get_current_user_id();
    $this->oldCookies = $_COOKIE;
    $this->oldPost = $GLOBALS['post'] ?? null;
    $this->oldStyles = clone wp_styles();
    $this->oldPreRender = isset($GLOBALS['wp_filter']['pre_render_block']) ? clone $GLOBALS['wp_filter']['pre_render_block'] : null;

    remove_all_filters('pre_render_block');

    $GLOBALS['fm_access_test_posts'] = [];
    $GLOBALS['fm_access_test_users'] = [];

    wp_set_current_user(0);

    unset($_COOKIE[LOGGED_IN_COOKIE], $_COOKIE['wp-postpass_'.COOKIEHASH]);
});

afterEach(function(): void {
    if (!isset($this->oldCookies)) {
        return;
    }

    if ($this->oldPreRender === null) {
        unset($GLOBALS['wp_filter']['pre_render_block']);
    } else {
        $GLOBALS['wp_filter']['pre_render_block'] = $this->oldPreRender;
    }

    wp_set_current_user(0);

    foreach ($GLOBALS['fm_access_test_posts'] as $id) {
        wp_delete_post($id, true);
    }

    require_once ABSPATH.'wp-admin/includes/user.php';

    foreach ($GLOBALS['fm_access_test_users'] as $id) {
        wp_delete_user($id);
    }

    $_COOKIE = $this->oldCookies;
    wp_set_current_user($this->oldUser);
    $GLOBALS['wp_styles'] = $this->oldStyles;

    if ($this->oldPost === null) {
        unset($GLOBALS['post']);
    } else {
        $GLOBALS['post'] = $this->oldPost;
    }
});

it('resolves the current saved placement and survives WordPress serialization', function(): void {
    $calls = 0;
    $fixture = publicPlacementFixture(placementTestContent(), function(string $id) use(&$calls) {
        $calls++;

        return editorProjectionRecord(state: 'active');
    });

    $reader = $fixture['reader'];
    $site = get_current_blog_id();
    $roundtrip = parse_blocks(serialize_blocks([$fixture['block']]))[0];
    $resolved = $reader->resolve($site, $fixture['page'], $fixture['id'], $roundtrip);

    expect($resolved)->toBeInstanceOf(ResolvedCanonicalPlacement::class);
    expect($resolved->plan['keys'])->toBe(['email']);
    expect($resolved->context->fieldsDigest)->toBe(hash('sha256', '["email"]'));
    expect($calls)->toBe(1);

    $changed = $roundtrip;
    $changed['attrs']['className'] = 'forged';

    expect($reader->resolve($site, $fixture['page'], $fixture['id'], $changed))->toBeNull();
    expect($reader->resolve($site + 1, $fixture['page'], $fixture['id']))->toBeNull();
    expect($reader->resolve($site, $fixture['page'], 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))->toBeNull();
    expect($calls)->toBe(1);
});

it('invalidates old identities after edits and rechecks cached page access', function(): void {
    $calls = 0;
    $fixture = publicPlacementFixture(placementTestContent(), function(string $id) use(&$calls) {
        $calls++;

        return editorProjectionRecord(state: 'active');
    });

    $reader = $fixture['reader'];
    $site = get_current_blog_id();
    $page = $fixture['page'];

    expect($reader->resolve($site, $page, $fixture['id']))->not->toBeNull();

    wp_update_post(['ID' => $page, 'post_content' => placementTestContent().'<!-- wp:paragraph --><p>Edited</p><!-- /wp:paragraph -->']);

    expect($reader->resolve($site, $page, $fixture['id']))->toBeNull();
    expect($calls)->toBe(1);

    $newId = array_key_first($reader->snapshot($site, $page)['index']['placements']);

    expect($newId)->not->toBe($fixture['id']);

    wp_update_post(['ID' => $page, 'post_status' => 'private']);

    expect($reader->resolve($site, $page, $newId))->toBeNull();
    expect($calls)->toBe(1);

    wp_set_current_user(wordpressAccessUser('editor'));

    expect($reader->resolve($site, $page, $newId))->not->toBeNull();

    wp_set_current_user(0);

    expect($reader->resolve($site, $page, $newId))->toBeNull();
    expect($calls)->toBe(2);
});

it('denies password protected unpublished and oversized content before catalogue reads', function(string $case): void {
    $calls = 0;
    $fixture = publicPlacementFixture(placementTestContent(), function(string $id) use(&$calls) {
        $calls++;

        return editorProjectionRecord(state: 'active');
    });

    $change = match ($case) {
        'password' => ['post_password' => 'secret'],
        'large' => ['post_content' => str_repeat('x', 1048577)],
        default => ['post_status' => $case]
    };

    wp_update_post(['ID' => $fixture['page']] + $change);

    expect($fixture['reader']->resolve(get_current_blog_id(), $fixture['page'], $fixture['id']))->toBeNull();
    expect($calls)->toBe(0);
})->with(['password', 'draft', 'pending', 'trash', 'large']);

it('renders distinct disabled instances while preserving saved layout and exact defaults', function(): void {
    $definition = sourceImportDefinition();

    $definition->fields[] = (object) [
        'key' => 'message',
        'type' => 'textarea',
        'label' => (object) ['en_US' => 'Message'],
        'default' => 'Text &amp; </textarea><script>alert(1)</script>'
    ];

    $definition->fields[] = (object) [
        'key' => 'campaign',
        'type' => 'hidden',
        'label' => (object) ['en_US' => 'Campaign'],
        'default' => 'private-marker'
    ];

    $content = placementTestContent('<!-- wp:group --><div class="wp-block-group custom-layout"><!-- wp:filemaker/input {"inputKey":"email","showLabel":false} /--><!-- wp:filemaker/input {"inputKey":"message"} /-->
        </div><!-- /wp:group --><!-- wp:filemaker/submit {"label":"Send","alignment":"right","fullWidth":true} /-->');
    $html = publicPlacementRender($content.$content, static fn(string $id) => editorProjectionRecord($definition, state: 'active'));

    expect(fieldRenderNodes($html, '//div[@data-fm-placement]')->length)->toBe(2);
    expect(fieldRenderNodes($html, '//textarea')->length)->toBe(2);
    expect(fieldRenderElement($html, '//textarea')->textContent)->toBe($definition->fields[1]->default);
    expect(fieldRenderNodes($html, '//input[not(@disabled)] | //textarea[not(@disabled)] | //button[not(@disabled)]')->length)->toBe(0);
    expect(fieldRenderNodes($html, '//form | //script | //*[@name="_wpnonce"] | //*[@type="hidden"]')->length)->toBe(0);

    $ids = [];

    foreach (fieldRenderNodes($html, '//*[@id]') as $element) {
        $ids[] = $element->getAttribute('id');
    }

    expect(array_unique($ids))->toHaveCount(count($ids));
    expect($html)->toContain('custom-layout', 'filemaker-submit--right', 'filemaker-submit--full', 'screen-reader-text');
    expect($html)->not->toContain('private-marker', 'definition_json', SavedPlacementIndex::MARKER, 'fm_context', 'fm_request_id');
});

it('rejects runtime forgeries and unsaved content without exposing catalogue details', function(): void {
    $calls = 0;
    $fixture = publicPlacementFixture(placementTestContent(), function(string $id) use(&$calls) {
        $calls++;

        throw new RuntimeException('password=private /internal/path');
    });

    $bridge = new CanonicalPublicBlocks($fixture['reader']);

    expect($bridge->prepareContent(placementTestContent().'unsaved'))->toBe(placementTestContent().'unsaved');

    $block = $fixture['block'];
    $block['attrs']['className'] = 'forged';

    expect($bridge->render(null, $block, null))->toContain('filemaker-form__unavailable');
    expect($calls)->toBe(0);

    $html = $bridge->render(null, $fixture['block'], null);

    expect($html)->toContain('filemaker-form__unavailable');
    expect($html)->not->toContain('password', 'private', '/internal/path');
    expect($calls)->toBe(1);
    expect($bridge->render('earlier-filter', $fixture['block'], null))->toBe('earlier-filter');
    expect($bridge->render(null, ['blockName' => 'filemaker/form', 'attrs' => ['formId' => 42]], null))->toBeNull();
});

it('never exposes Draft or Disabled definitions', function(string $state): void {
    $fixture = publicPlacementFixture(placementTestContent(), static fn(string $id) => editorProjectionRecord(state: $state));
    $bridge = new CanonicalPublicBlocks($fixture['reader']);
    $html = $bridge->render(null, $fixture['block'], null);

    expect($html)->toContain('filemaker-form__unavailable');
    expect(fieldRenderNodes($html, '//input | //label')->length)->toBe(0);
})->with(['draft', 'disabled']);

it('rehydrates a changed definition even when the saved post snapshot is cached', function(): void {
    $form = editorProjectionRecord(state: 'active');
    $fixture = publicPlacementFixture(placementTestContent(), function(string $id) use(&$form) {
        return $form;
    });

    $bridge = new CanonicalPublicBlocks($fixture['reader']);

    expect($bridge->render(null, $fixture['block'], null))->toContain('values[email]');

    $form = editorProjectionRecord(state: 'disabled');

    expect($bridge->render(null, $fixture['block'], null))->toContain('filemaker-form__unavailable');
});

it('does not invoke child dynamic callbacks inside a canonical placement', function(): void {
    $calls = 0;

    register_block_type('fm-test/remote', ['render_callback' => function() use(&$calls): string {
        $calls++;

        return 'private-remote-result';
    }]);

    try {
        $html = publicPlacementRender(placementTestContent('<!-- wp:filemaker/input {"inputKey":"email"} /--><!-- wp:fm-test/remote /-->'));

        expect($html)->toContain('filemaker-form__unavailable');
        expect($html)->not->toContain('private-remote-result');
        expect($calls)->toBe(0);
    } finally {
        unregister_block_type('fm-test/remote');
    }
});

it('rejects raw controls unsafe tags duplicate IDs and broken layout slots', function(string $raw): void {
    $block = parse_blocks(placementTestContent($raw.'<!-- wp:filemaker/input {"inputKey":"email"} /-->'))[0];

    $placement = new ResolvedCanonicalPlacement(editorProjectionRecord(state: 'active'), $block, get_current_blog_id(), 1, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', hash('sha256', 'fixture'));

    expect(fn() => (new CanonicalFormRenderer())->render($placement, 'en_US'))->toThrow(ContractViolation::class, 'FORM_LAYOUT_INVALID');
})->with([
    '<input name="extra">',
    '<form action="https://example.test">',
    '</fieldset>',
    '<script>alert(1)</script>',
    '<style>input{display:none}</style>',
    '<p id="same">One</p><p id="same">Two</p>',
    '<div>'
]);

it('preserves supported root and input spacing without allowing injected attributes', function(): void {
    $block = parse_blocks(placementTestContent())[0];
    $block['attrs']['className'] = 'custom-form" onmouseover="alert(1)';
    $block['attrs']['style'] = ['spacing' => ['padding' => '12px']];
    $block['innerBlocks'][0]['attrs']['style'] = ['spacing' => ['margin' => ['top' => '8px']]];

    $placement = new ResolvedCanonicalPlacement(editorProjectionRecord(state: 'active'), $block, get_current_blog_id(), 1, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', hash('sha256', 'fixture'));
    $html = (new CanonicalFormRenderer())->render($placement, 'en_US');

    expect($html)->toContain('padding:12px', 'margin-top:8px');
    expect(fieldRenderNodes($html, '//*[@onmouseover]')->length)->toBe(0);
});

it('rejects missing child slots instead of silently dropping or duplicating controls', function(): void {
    $block = parse_blocks(placementTestContent())[0];
    $block['innerContent'] = ['<div></div>'];

    $placement = new ResolvedCanonicalPlacement(editorProjectionRecord(state: 'active'), $block, get_current_blog_id(), 1, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', hash('sha256', 'fixture'));

    expect(fn() => (new CanonicalFormRenderer())->render($placement, 'en_US'))->toThrow(ContractViolation::class, 'FORM_LAYOUT_INVALID');
});

it('does not make HTTP requests write plugin data or change saved post content while rendering', function(): void {
    $fixture = publicPlacementFixture(placementTestContent());
    $bridge = new CanonicalPublicBlocks($fixture['reader']);
    $saved = get_post($fixture['page'])->post_content;
    $cookies = $_COOKIE;
    $http = 0;
    $writes = [];

    $httpSpy = static function($pre) use(&$http) {
        $http++;

        return $pre;
    };

    $querySpy = static function(string $sql) use(&$writes): string {
        if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)\b/i', $sql)) {
            $writes[] = $sql;
        }

        return $sql;
    };

    add_filter('pre_http_request', $httpSpy);
    add_filter('query', $querySpy);
    $bridge->register();

    try {
        $html = do_blocks($bridge->prepareContent($saved));

        expect($html)->toContain('values[email]');
        expect($http)->toBe(0);
        expect($writes)->toBe([]);
        expect($_COOKIE)->toBe($cookies);
        expect(get_post($fixture['page'])->post_content)->toBe($saved);
        expect($saved)->not->toContain(SavedPlacementIndex::MARKER);
    } finally {
        remove_filter('pre_http_request', $httpSpy);
        remove_filter('query', $querySpy);
        remove_filter('the_content', [$bridge, 'prepareContent'], 8);
        remove_filter('pre_render_block', [$bridge, 'render'], 10);
    }
});