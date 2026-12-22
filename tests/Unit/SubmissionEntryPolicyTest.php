<?php
declare(strict_types=1);

use FileMakerForms\Submission\SubmissionHttpResponse;
use FileMakerForms\Submission\SubmissionRatePolicy;

it('separates early buckets from admission buckets and shares the early site limit across peers', function(): void {
    $p = new SubmissionRatePolicy(str_repeat('k', 32));
    $a = $p->entryBuckets(1, '192.0.2.1', 1000);
    $b = $p->entryBuckets(1, '192.0.2.2', 1000);

    expect(array_column($a, 'limit'))->toEqualCanonicalizing([60, 600]);
    expect(count(array_intersect(array_column($a, 'key'), array_column($b, 'key'))))->toBe(1);
    expect(array_intersect(array_column($a, 'key'), array_column($p->buckets(contextTestPlacement(), '192.0.2.1', 1000), 'key')))->toBe([]);
    expect($a)->toBe($p->entryBuckets(1, '::ffff:192.0.2.1', 1000));
});

it('keeps cookies private when response objects are accidentally JSON encoded', function(): void {
    $r = new SubmissionHttpResponse(200, ['code' => 'READY'], 'private-cookie', ['expires' => 87400, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);

    expect($r->browserCookie())->toBe('private-cookie');
    expect(json_encode($r, JSON_THROW_ON_ERROR))->not->toContain('private-cookie');
    expect($r->headers['Cache-Control'])->toContain('no-store');
    expect((new SubmissionHttpResponse(405, []))->headers['Allow'])->toBe('POST');
    expect((new SubmissionHttpResponse(429, []))->headers['Retry-After'])->toBe('300');
});