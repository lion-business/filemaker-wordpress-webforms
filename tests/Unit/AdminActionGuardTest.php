<?php

declare(strict_types=1);

use FileMakerForms\Security\AdminActionGuard;

it('rejects non-post methods before authorization callbacks', function(string $method): void {
    $calls = [];

    try {
        (new AdminActionGuard())->authorize($method, function() use(&$calls): bool {
            $calls[] = 'permission';
            return true;
        }, function() use(&$calls): bool {
            $calls[] = 'nonce';
            return true;
        });

        test()->fail('Expected authorization failure.');

    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('METHOD_NOT_ALLOWED');
        expect($e->getCode())->toBe(405);
    }

    expect($calls)->toBe([]);
})->with(['GET', 'PUT', 'DELETE', '']);

it('rejects insufficient permission before checking a nonce', function(): void {
    $nonceCalled = false;

    try {
        (new AdminActionGuard())->authorize('POST', fn(): bool => false, function() use(&$nonceCalled): bool {
            $nonceCalled = true;
            return true;
        });

        test()->fail('Expected authorization failure.');

    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('FORBIDDEN');
        expect($e->getCode())->toBe(403);
    }

    expect($nonceCalled)->toBeFalse();
});

it('rejects an invalid nonce', function(): void {
    expect(fn() => (new AdminActionGuard())->authorize('POST', fn(): bool => true, fn(): bool => false))->toThrow(RuntimeException::class, 'INVALID_NONCE');
});

it('accepts authorized post requests in the correct order', function(): void {
    $calls = [];

    (new AdminActionGuard())->authorize('POST', function() use(&$calls): bool {
        $calls[] = 'permission';
        return true;
    }, function() use(&$calls): bool {
        $calls[] = 'nonce';
        return true;
    });

    expect($calls)->toBe(['permission', 'nonce']);
});