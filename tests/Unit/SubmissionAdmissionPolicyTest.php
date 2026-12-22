<?php
declare(strict_types=1);

use FileMakerForms\Submission\SubmissionRatePolicy;
use FileMakerForms\Submission\SubmissionTables;

it('derives three private sorted buckets and a fixed time window', function(): void {
    $policy = new SubmissionRatePolicy(str_repeat('k', 32));
    $buckets = $policy->buckets(contextTestPlacement(), '192.0.2.1', 1000);

    expect(array_column($buckets, 'limit'))->toEqualCanonicalizing([10, 100, 500]);

    foreach ($buckets as $bucket) {
        expect($bucket['key'])->toMatch('/^[a-f0-9]{64}$/');
        expect($bucket['start'])->toBe(900);
        expect($bucket['expires'])->toBe(1200);
    }

    $keys = array_column($buckets, 'key');
    $sorted = $keys;
    sort($sorted, SORT_STRING);

    expect($keys)->toBe($sorted);

    expect($policy->buckets(contextTestPlacement(), '192.0.2.1', 1199))->toBe($buckets);
    expect(array_column($policy->buckets(contextTestPlacement(), '192.0.2.1', 1200), 'start'))->toBe([1200, 1200, 1200]);
});

it('canonicalizes equivalent addresses and changes only the peer bucket for another address', function(): void {
    $policy = new SubmissionRatePolicy(str_repeat('k', 32));
    $context = contextTestPlacement();

    expect($policy->buckets($context, '192.0.2.1', 1000))->toBe($policy->buckets($context, '::ffff:192.0.2.1', 1000));
    expect($policy->buckets($context, '2001:db8::1', 1000))->toBe($policy->buckets($context, '2001:0db8:0:0:0:0:0:1', 1000));

    $a = array_column($policy->buckets($context, '192.0.2.1', 1000), 'key');
    $b = array_column($policy->buckets($context, '192.0.2.2', 1000), 'key');

    expect(count(array_intersect($a, $b)))->toBe(2);
});

it('shares the site bucket across forms while separating sites', function(): void {
    $policy = new SubmissionRatePolicy(str_repeat('k', 32));

    $a = array_column($policy->buckets(contextTestPlacement(), '192.0.2.1', 1000), 'key');

    $otherForm = contextTestPlacement(contextTestForm(['id' => 'ffffffff-ffff-4fff-8fff-ffffffffffff']));

    $b = array_column($policy->buckets($otherForm, '192.0.2.1', 1000), 'key');
    $c = array_column($policy->buckets(contextTestPlacement(null, ['siteId' => 2]), '192.0.2.1', 1000), 'key');

    expect(count(array_intersect($a, $b)))->toBe(1);
    expect(array_intersect($a, $c))->toBe([]);
});

it('rejects malformed peer addresses and forwarded address lists', function(string $peer): void {
    expect(fn() => (new SubmissionRatePolicy(str_repeat('k', 32)))->buckets(contextTestPlacement(), $peer, 1000))->toThrow(InvalidArgumentException::class);
})->with(['', 'unknown', '192.0.2.1, 192.0.2.2', 'https://example.com']);

it('binds request identity to normalized answers scope and context but preserves a prior target', function(): void {
    $a = admissionTestAttempt();

    expect($a->digest)->toMatch('/^[a-f0-9]{64}$/');
    expect($a->digest)->toBe(admissionTestAttempt()->digest);
    expect($a->digest)->not->toBe(admissionTestAttempt(['values' => (object) ['email' => 'other@example.com']])->digest);
    expect($a->digest)->not->toBe(admissionTestAttempt(['visitorScope' => str_repeat('t', 64)])->digest);
    expect($a->digest)->not->toBe(admissionTestAttempt(['context' => contextTestPlacement(null, ['placementRevision' => 2])])->digest);
    expect($a->digest)->toBe(admissionTestAttempt(['destinationRevision' => 2])->digest);
});

it('rejects invalid trusted attempt metadata', function(array $changes): void {
    expect(fn() => admissionTestAttempt($changes))->toThrow(InvalidArgumentException::class);
})->with([
    [['requestId' => 'invalid']],
    [['destinationId' => 'invalid']],
    [['destinationRevision' => 0]],
    [['visitorScope' => '']],
    [['secret' => 'short']]
]);

it('rejects invalid policy configuration and unsafe table prefixes', function(): void {
    expect(fn() => new SubmissionRatePolicy('short'))->toThrow(InvalidArgumentException::class);
    expect(fn() => new SubmissionRatePolicy(str_repeat('k', 32), 0))->toThrow(InvalidArgumentException::class);
    expect(fn() => new SubmissionRatePolicy(str_repeat('k', 32), window: 0))->toThrow(InvalidArgumentException::class);
    expect(fn() => new SubmissionTables('wp;DROP'))->toThrow(InvalidArgumentException::class);
    expect(fn() => new SubmissionTables(str_repeat('x', 37)))->toThrow(InvalidArgumentException::class);
});