<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\AssistantFormCreator;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Connections\ConnectionSecretCipher;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\DataApiFormTarget;
use FileMakerForms\Submission\DataApiFormTargetStore;

it('updates an Assistant form in place and rejects stale edits', function(): void {
    $tables = new CatalogueTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $db = new CatalogueConnection();
    $connectionsTable = ConnectionSchema::table($tables->prefix);

    try {
        CatalogueSchema::install($db, $tables);
        ConnectionSchema::install($db, $tables->prefix);

        $siteId = get_current_blog_id();
        $connections = new ConnectionStore($db, $tables->prefix, static fn(): ConnectionSecretCipher => new ConnectionSecretCipher(str_repeat('k', 32)));
        $connection = $connections->save($siteId, null, 0, 'Assistant test', 'https://fm.example.test', true, 'replace', 'api', 'test-password');
        $metadata = (object) [
            'fieldMetaData' => [
                (object) ['name' => 'Email', 'type' => 'normal', 'result' => 'text'],
                (object) ['name' => 'Message', 'type' => 'normal', 'result' => 'text']
            ]
        ];
        $email = ['include' => '1', 'field' => 'Email', 'label' => 'Your email', 'type' => 'email', 'required' => '1'];
        $message = ['include' => '1', 'field' => 'Message', 'label' => 'Your message', 'type' => 'textarea'];
        $creator = new AssistantFormCreator($db, $tables);
        $formId = $creator->create($siteId, $connection['id'], $connection['revision'], 'Test File', 'Contact', $metadata, 'Contact form', [$email]);
        $before = $creator->load($formId)['record'];
        $beforeDefinition = json_decode($before->definitionJson, false, 32, JSON_THROW_ON_ERROR);
        $email['label'] = 'Reply address';
        $updatedId = $creator->create($siteId, $connection['id'], $connection['revision'], 'Test File', 'Contact', $metadata, 'Updated contact form', [$email, $message], $formId, $before->revision);
        $after = $creator->load($formId)['record'];
        $definition = json_decode($after->definitionJson, false, 32, JSON_THROW_ON_ERROR);

        expect($updatedId)->toBe($formId);
        expect($after->sourceId)->toBe($before->sourceId);
        expect($after->key)->toBe($before->key);
        expect($after->state)->toBe($before->state);
        expect($after->revision)->toBe($before->revision + 1);
        expect($definition->name->en_US)->toBe('Updated contact form');
        expect($definition->fields)->toHaveCount(2);
        expect($definition->fields[0]->key)->toBe($beforeDefinition->fields[0]->key);
        expect($definition->fields[0]->label->en_US)->toBe('Reply address');
        expect($definition->fields[1]->label->en_US)->toBe('Your message');
        expect($db->scalar("SELECT COUNT(*) FROM `{$tables->forms}`"))->toBe('1');
        expect($db->scalar("SELECT COUNT(*) FROM `{$tables->sources}`"))->toBe('1');

        expect(fn() => $creator->create($siteId, $connection['id'], $connection['revision'], 'Test File', 'Contact', $metadata, 'Stale form name', [$email], $formId, $before->revision))->toThrow(ContractViolation::class, 'ASSISTANT_FORM_CHANGED');

                $email['default_enabled'] = '1';
        $email['default_value'] = 'contact@example.com';
        $message['type'] = 'checkbox';
        $message['choices'] = "first\tFirst choice\nsecond\tSecond choice";
        $message['default_enabled'] = '1';
        $message['default_value'] = "first\nsecond";

        $creator->create($siteId, $connection['id'], $connection['revision'], 'Test File', 'Contact', $metadata, 'Updated contact form', [$email, $message], $formId, $after->revision);

        $withDefaults = $creator->load($formId)['record'];
        $defaultsDefinition = json_decode($withDefaults->definitionJson, false, 32, JSON_THROW_ON_ERROR);

        expect($defaultsDefinition->fields[0]->default)->toBe('contact@example.com');
        expect($defaultsDefinition->fields[1]->default)->toBe(['first', 'second']);
        expect($defaultsDefinition->fields[0]->key)->toBe($definition->fields[0]->key);

        $message['default_value'] = 'missing';

        expect(fn() => $creator->create($siteId, $connection['id'], $connection['revision'], 'Test File', 'Contact', $metadata, 'Invalid defaults', [$email, $message], $formId, $withDefaults->revision))
            ->toThrow(ContractViolation::class, 'DEFAULT_OPTION_INVALID');

        expect($creator->load($formId)['record']->definitionJson)->toBe($withDefaults->definitionJson);

        $message['default_value'] = 'second';

        $creator->create($siteId, $connection['id'], $connection['revision'], 'Test File', 'Contact', $metadata, 'Updated contact form', [$email, $message], $formId, $withDefaults->revision);

        $replaced = $creator->load($formId)['record'];
        $replacedDefinition = json_decode($replaced->definitionJson, false, 32, JSON_THROW_ON_ERROR);

        expect($replacedDefinition->fields[0]->default)->toBe('contact@example.com');
        expect($replacedDefinition->fields[1]->default)->toBe(['second']);

        unset($email['default_enabled'], $message['default_enabled']);

        $creator->create($siteId, $connection['id'], $connection['revision'], 'Test File', 'Contact', $metadata, 'Updated contact form', [$email, $message], $formId, $replaced->revision);

        $after = $creator->load($formId)['record'];
        $clearedDefinition = json_decode($after->definitionJson, false, 32, JSON_THROW_ON_ERROR);

        expect(property_exists($clearedDefinition->fields[0], 'default'))->toBeFalse();
        expect(property_exists($clearedDefinition->fields[1], 'default'))->toBeFalse();
        expect($after->sourceId)->toBe($before->sourceId);

        $saved = $creator->load($formId)['record'];

        expect($saved->revision)->toBe($after->revision);
        expect($saved->definitionJson)->toBe($after->definitionJson);

        $targets = new DataApiFormTargetStore($db, $tables);
        $targets->install();

        expect($targets->find($siteId, $formId))->toBeNull();

        $currentDefinition = json_decode($saved->definitionJson, false, 32, JSON_THROW_ON_ERROR);
        $fieldKey = $currentDefinition->fields[0]->key;

        $target = new DataApiFormTarget($connection['id'], 'Destination file', 'Incoming contacts', 'layout', [$fieldKey => 'Email']);
        $targetRevision = $targets->save($siteId, $formId, $saved->revision, 0, $connection['revision'], $target);

        expect($targetRevision)->toBe(1);

        $storedTarget = $targets->find($siteId, $formId);

        expect($storedTarget)->not->toBeNull();
        expect($storedTarget['revision'])->toBe(1);
        expect($storedTarget['target']->database)->toBe('Destination file');
        expect($storedTarget['target']->mapping)->toBe([$fieldKey => 'Email']);

        expect(fn() => $targets->save($siteId, $formId, $saved->revision, 0, $connection['revision'], $target))->toThrow(ContractViolation::class, 'TARGET_CHANGED');
        expect(fn() => $targets->save($siteId, $formId, $saved->revision - 1, 1, $connection['revision'], $target))->toThrow(ContractViolation::class, 'TARGET_FORM_CHANGED');

        $invalidMapping = new DataApiFormTarget($connection['id'], 'Destination file', 'Incoming contacts', 'layout', ['removed_field' => 'Email']);

        expect(fn() => $targets->save($siteId, $formId, $saved->revision, 1, $connection['revision'], $invalidMapping))->toThrow(ContractViolation::class, 'TARGET_NEEDS_REMAPPING');
        expect(fn() => $targets->save($siteId, $formId, $saved->revision, 1, $connection['revision'] + 1, $target))->toThrow(ContractViolation::class, 'TARGET_CONNECTION_CHANGED');

        expect($targets->find($siteId, $formId)['revision'])->toBe(1);

        $updatedTarget = new DataApiFormTarget($connection['id'], 'Destination file', 'Incoming contacts', 'layout_script', [$fieldKey => 'Email'], 'Process incoming contact', 'Website');

        expect($targets->save($siteId, $formId, $saved->revision, 1, $connection['revision'], $updatedTarget))->toBe(2);

        $reloadedTarget = $targets->find($siteId, $formId);

        expect($reloadedTarget['target']->mode)->toBe('layout_script');
        expect($reloadedTarget['target']->scriptParameter)->toBe('Website');
        expect($reloadedTarget['target']->scriptPayload)->toBe('manual');

        $jsonTarget = new DataApiFormTarget($connection['id'], 'Destination file', 'Incoming contacts', 'layout_script', [$fieldKey => 'Email'], 'Process incoming contact', '', 'all_fields');

        expect($targets->save($siteId, $formId, $saved->revision, 2, $connection['revision'], $jsonTarget))->toBe(3);

        $reloadedJsonTarget = $targets->find($siteId, $formId);

        expect($reloadedJsonTarget['target']->scriptPayload)->toBe('all_fields');
        expect($reloadedJsonTarget['target']->scriptParameter)->toBe('');
        expect($creator->load($formId)['record']->definitionJson)->toBe($saved->definitionJson);
    } finally {
        try {
            foreach ([$tables->prefix.'fm_form_targets', $tables->legacyMap, $tables->forms, $tables->sources, $connectionsTable] as $table) {
                $db->run("DROP TABLE IF EXISTS `{$table}`");
            }
        } finally {
            $db->close();
        }
    }
});