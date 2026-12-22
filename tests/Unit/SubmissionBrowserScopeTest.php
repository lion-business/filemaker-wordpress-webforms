<?php
declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\SubmissionBrowserScope;
use FileMakerForms\Submission\SubmissionContextToken;
use FileMakerForms\Submission\WordPressSubmissionAccess;

it('issues independent browser identities and keeps their scopes stable', function(): void {
    $browser = new SubmissionBrowserScope(str_repeat('k', 32));
    $cookie = $browser->issue(1000);
    $other = $browser->issue(1000);

    expect($cookie)->not->toBe($other);
    expect($browser->resolve($cookie, 1, 0, '', 1000))->toBe($browser->resolve($cookie, 1, 0, '', 1001));
    expect($browser->resolve($cookie, 1, 0, '', 1001))->not->toBe($browser->resolve($other, 1, 0, '', 1001));
});

it('binds browser scope to site user and login session', function(): void {
    $browser = new SubmissionBrowserScope(str_repeat('k', 32));
    $cookie = $browser->issue(1000);
    $guest = $browser->resolve($cookie, 1, 0, '', 1001);
    $loggedIn = $browser->resolve($cookie, 1, 12, 'session-a', 1001);

    expect($guest)->not->toBe($loggedIn);
    expect($guest)->not->toBe($browser->resolve($cookie, 2, 0, '', 1001));

    expect($loggedIn)->not->toBe($browser->resolve($cookie, 1, 13, 'session-a', 1001));
    expect($loggedIn)->not->toBe($browser->resolve($cookie, 1, 12, 'session-b', 1001));
});

it('enforces exact browser expiry and rejects future issue times', function(int $now): void {
    $browser = new SubmissionBrowserScope(str_repeat('k', 32));
    $cookie = $browser->issue(1000);

    expect(fn() => $browser->resolve($cookie, 1, 0, '', $now))->toThrow(ContractViolation::class, 'SUBMISSION_BROWSER_REQUIRED');
})->with([999, 87400, 87401]);

it('accepts the last second before browser expiry', function(): void {
    $browser = new SubmissionBrowserScope(str_repeat('k', 32));

    expect(strlen($browser->resolve($browser->issue(1000), 1, 0, '', 87399)))->toBe(64);
});

it('rejects missing malformed or tampered browser cookies', function(string $change): void {
    $browser = new SubmissionBrowserScope(str_repeat('k', 32));
    $cookie = $browser->issue(1000);
    $bad = match ($change) {
        'missing' => '',
        'unsigned' => str_repeat('a', 64),
        'tampered' => str_replace('.1000.', '.1001.', $cookie),
        'signature' => substr($cookie, 0, -64).str_repeat('0', 64),
        'purpose' => 'r1'.substr($cookie, 2),
        'long' => str_repeat('x', 257),
        'newline' => $cookie."\n"
    };

    expect(fn() => $browser->resolve($bad, 1, 0, '', 1001))->toThrow(ContractViolation::class, 'SUBMISSION_BROWSER_REQUIRED');
})->with(['missing', 'unsigned', 'tampered', 'signature', 'purpose', 'long', 'newline']);

it('invalidates browser scope after signing-secret rotation', function(): void {
    $old = new SubmissionBrowserScope(str_repeat('k', 32));
    $new = new SubmissionBrowserScope(str_repeat('z', 32));

    expect(fn() => $new->resolve($old->issue(1000), 1, 0, '', 1001))->toThrow(ContractViolation::class, 'SUBMISSION_BROWSER_REQUIRED');
});

it('rejects inconsistent server-resolved session context', function(int $site, int $user, string $session): void {
    $browser = new SubmissionBrowserScope(str_repeat('k', 32));
    $cookie = $browser->issue(1000);

    expect(fn() => $browser->resolve($cookie, $site, $user, $session, 1001))->toThrow(InvalidArgumentException::class);
})->with([
    [0, 0, ''],
    [1, -1, ''],
    [1, 0, 'session'],
    [1, 12, ''],
    [1, 12, str_repeat('x', 513)]
]);

it('requires private keys and valid server clocks', function(): void {
    expect(fn() => new SubmissionBrowserScope('short'))->toThrow(InvalidArgumentException::class);

    $browser = new SubmissionBrowserScope(str_repeat('k', 32));

    expect(fn() => $browser->issue(0))->toThrow(InvalidArgumentException::class);
});

it('specifies a host-only secure HttpOnly browser cookie', function(): void {
    $secret = str_repeat('k', 32);
    $access = new WordPressSubmissionAccess(new SubmissionContextToken($secret), new SubmissionBrowserScope($secret));

    expect(WordPressSubmissionAccess::COOKIE_NAME)->toBe('__Host-fm_forms_browser');
    expect($access->cookieOptions(1000))->toBe([
        'expires' => 87400,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
});