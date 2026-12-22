<?php

declare(strict_types=1);

it('uses a ten attempt limit', function (): void {
    expect(rateLimitPolicy()->maxAttempts())->toBe(10);
});

it('uses a five minute window', function (): void {
    expect(rateLimitPolicy()->windowSeconds())->toBe(300);
});

it('allows the first ten attempts', function (int $attempts): void {
    rateLimitPolicy()->assertAllowed($attempts);
    expect(true)->toBeTrue();
})->with(range(0, 9));

it('rejects the eleventh attempt', function (): void {
    expect(fn () => rateLimitPolicy()->assertAllowed(10))->toThrow(RuntimeException::class, 'Too many form submissions.');
});

it('increments the attempt counter', function (): void {
    expect(rateLimitPolicy()->nextAttempts(4))->toBe(5);
});

it('creates a deterministic rate limit key', function (): void {
    $policy = rateLimitPolicy();
    
    expect($policy->key(12, '192.0.2.10', 'Mozilla/5.0'))->toBe($policy->key(12, '192.0.2.10', 'Mozilla/5.0'));
});

it('isolates rate limits between forms', function (): void {
    $policy = rateLimitPolicy();
    expect($policy->key(12, '192.0.2.10', 'Mozilla/5.0'))->not->toBe($policy->key(13, '192.0.2.10', 'Mozilla/5.0'));
});

it('isolates rate limits between clients', function (): void {
    $policy = rateLimitPolicy();
    expect($policy->key(12, '192.0.2.10', 'Mozilla/5.0'))->not->toBe($policy->key(12, '192.0.2.11', 'Mozilla/5.0'));
});

it('does not expose client data in the transient key', function (): void {
    $key = rateLimitPolicy()->key(12, '192.0.2.10', 'Secret Browser Name');
    expect($key)->not->toContain('192.0.2.10')->not->toContain('Secret Browser Name');
});