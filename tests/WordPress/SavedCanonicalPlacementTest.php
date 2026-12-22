<?php

declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Presentation\CanonicalPlacementValidator;

beforeEach(function(): void {
    if (!function_exists('wp_insert_post') || SHORTINIT) {
        throw new RuntimeException('Use the full WordPress test configuration.');
    }

    $GLOBALS['fm_access_test_posts'] = [];
});

afterEach(function(): void {
    foreach ($GLOBALS['fm_access_test_posts'] ?? [] as $id) {
        wp_delete_post($id, true);
    }
});

it('validates the actual WordPress parser output from a saved post', function(): void {
    $content = placementTestContent('<!-- wp:group --><div class="wp-block-group"><!-- wp:filemaker/input {"inputKey":"email","showLabel":false} /--></div><!-- /wp:group --><!-- wp:filemaker/submit /-->');
    $id = wordpressAccessPost(['post_content' => $content]);
    $saved = get_post($id);
    $blocks = parse_blocks($saved->post_content);
    $plan = (new CanonicalPlacementValidator())->validate(editorProjectionRecord(state: 'active'), $blocks[0]);

    expect($plan)->toBe(['keys' => ['email'], 'show_labels' => ['email' => false], 'submit_count' => 1]);
});

it('rejects a saved placement after its required input is removed', function(): void {
    $id = wordpressAccessPost(['post_content' => placementTestContent()]);
    $validator = new CanonicalPlacementValidator();
    $form = editorProjectionRecord(state: 'active');

    expect($validator->validate($form, parse_blocks(get_post($id)->post_content)[0])['keys'])->toBe(['email']);
    
    wp_update_post(['ID' => $id, 'post_content' => placementTestContent('')]);

    expect(fn() => $validator->validate($form, parse_blocks(get_post($id)->post_content)[0]))->toThrow(ContractViolation::class, 'PLACEMENT_REQUIRED_FIELD_MISSING');
});

it('rechecks saved fields against a new authoritative definition revision', function(): void {
    $id = wordpressAccessPost(['post_content' => placementTestContent()]);
    $definition = sourceImportDefinition(revision: 2);
    $definition->fields[] = (object) ['key' => 'phone', 'type' => 'phone', 'required' => true, 'label' => (object) ['en_US' => 'Phone']];

    expect(fn() => (new CanonicalPlacementValidator())->validate(editorProjectionRecord($definition, state: 'active'), parse_blocks(get_post($id)->post_content)[0]))->toThrow(ContractViolation::class, 'PLACEMENT_REQUIRED_FIELD_MISSING');
});