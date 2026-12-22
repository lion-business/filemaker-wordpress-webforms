<?php

declare(strict_types=1);

use FileMakerForms\Sync\DTOs\FormSyncResult;
use FileMakerForms\Sync\SyncCommand;

it('reports actual synchronization counts once', function(): void {
    $calls = 0;
    $messages = [];
    $errors = [];

    $command = new SyncCommand(function() use(&$calls): FormSyncResult {
        $calls++;
        return new FormSyncResult(2, 3, 4, 5);
    }, function(string $message) use(&$messages): void {
        $messages[] = $message;
    }, function(string $message) use(&$errors): void {
        $errors[] = $message;
    });

    $command->sync();

    expect($calls)->toBe(1);
    expect($messages)->toBe(['Synchronization completed: 2 added, 3 updated, 4 deleted, 5 unchanged.']);
    expect($errors)->toBe([]);
});

it('reports a failed synchronization without exposing the exception message', function(): void {
    $messages = [];
    $errors = [];

    $command = new SyncCommand(function(): FormSyncResult {
        throw new RuntimeException('password=private database internal details');
    }, function(string $message) use(&$messages): void {
        $messages[] = $message;
    }, function(string $message) use(&$errors): void {
        $errors[] = $message;
    });

    $command->sync();

    expect($messages)->toBe([]);
    expect($errors)->toHaveCount(1);
    expect($errors[0])->toStartWith('Synchronization failed.');
    expect($errors[0])->not->toContain('private');
    expect($errors[0])->not->toContain('internal details');
});

it('does not relabel a successful sync as failed when its reporter throws', function(): void {
    $errors = [];

    $command = new SyncCommand(fn(): FormSyncResult => new FormSyncResult(1, 0, 0, 0), function(string $message): void {
        throw new RuntimeException('reporter failed');
    }, function(string $message) use(&$errors): void {
        $errors[] = $message;
    });

    expect(fn() => $command->sync())->toThrow(RuntimeException::class, 'reporter failed');
    expect($errors)->toBe([]);
});