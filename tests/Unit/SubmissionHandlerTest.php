<?php

declare(strict_types=1);

use FileMakerForms\Forms\Form;
use FileMakerForms\Forms\SubmissionHandler;

beforeEach(function (): void {
    $this->originalPost = $_POST;
    $_POST = [];

    $this->form = new Form(
        id: 1,
        filemakerId: 76,
        key: 'subscription',
        name: 'Subscription',
        version: 1,
        schemaVersion: 1,
        schema: [
            'inputs' => [
                [
                    'key' => 'email',
                    'type' => 'email',
                    'required' => true
                ],
                [
                    'key' => 'interests',
                    'type' => 'checkbox',
                    'options' => [
                        ['value' => 'budget', 'label' => 'Budget']
                    ]
                ],
                [
                    'key' => 'source',
                    'type' => 'hidden',
                    'default' => 'website'
                ]
            ]
        ],
        syncedAt: '2026-09-17 10:00:00',
    );

    $this->collect = function (): array {
        $method = new ReflectionMethod(SubmissionHandler::class, 'collectValues');

        return $method->invoke(new SubmissionHandler(), $this->form, ['email', 'interests', 'source']);
    };
});

afterEach(function (): void {
    $_POST = $this->originalPost;
});

it('preserves posted values and uses the configured hidden value', function (): void {
    $_POST = [
        'email' => 'test@example.com',
        'interests' => ['budget'],
        'source' => 'forged'
    ];

    expect(($this->collect)())->toBe([
        'email' => 'test@example.com',
        'interests' => ['budget'],
        'source' => 'website'
    ]);
});

it('accepts an omitted optional checkbox group', function (): void {
    $_POST = ['email' => 'test@example.com'];

    expect(($this->collect)()['interests'])->toBe([]);
});

it('rejects a missing required field', function (): void {
    expect(fn () => ($this->collect)())->toThrow(RuntimeException::class, 'Required field missing.');
});

it('rejects an invalid posted email', function (): void {
    $_POST = ['email' => 'invalid'];

    expect(fn () => ($this->collect)())->toThrow(RuntimeException::class, 'Invalid email address.');
});

it('rejects an unknown checkbox option', function (): void {
    $_POST = [
        'email' => 'test@example.com',
        'interests' => ['forged']
    ];

    expect(fn () => ($this->collect)())->toThrow(RuntimeException::class, 'Invalid checkbox option submitted.');
});