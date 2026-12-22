<?php

declare(strict_types=1);

use FileMakerForms\Forms\Form;


it('exposes synchronized FileMaker inputs', function (): void {
    $form = new Form(
        id: 1,
        filemakerId: 76,
        key: 'Analyse de budget',
        name: '100000 ADBG',
        version: 1,
        schemaVersion: 1,
        schema: [
            'inputs' => [
                [
                    'key' => '398',
                    'type' => 'text',
                    'label' => 'Prénom'
                ],
                [
                    'key' => '399',
                    'type' => 'email',
                    'label' => 'Email'
                ]
            ]
        ],
        syncedAt: '2026-09-15 10:00:00'
    );

    expect($form->inputs())->toHaveCount(2);
    expect($form->inputByKey('399'))->toBeArray()->and($form->inputByKey('399')['type'])->toBe('email');
    expect($form->inputByKey('999'))->toBeNull();
});