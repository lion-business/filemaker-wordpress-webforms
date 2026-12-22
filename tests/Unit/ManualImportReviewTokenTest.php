<?php
declare(strict_types=1);

use FileMakerForms\Catalogue\ManualImportReviewToken;
use FileMakerForms\Contracts\ContractViolation;

it('authenticates a reviewed plan without embedding pasted JSON', function(): void {
    $tokens = new ManualImportReviewToken(str_repeat('k', 32));
    $source = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $scope = str_repeat('s', 64);
    $json = sourceImportJson([sourceImportDefinition()]);
    $plan = str_repeat('a', 64);
    $token = $tokens->issue(1, $scope, $source, 0, $json, $plan, 1000);

    expect($tokens->verify($token, 1, $scope, $source, $json, 1899))->toBe(['generation' => 0, 'plan' => $plan]);

    $payload = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/'), true), true, 32, JSON_THROW_ON_ERROR);

    expect(array_keys($payload))->toBe(['site', 'actor', 'source', 'generation', 'json', 'plan', 'issued', 'expires']);
    expect(json_encode($payload, JSON_THROW_ON_ERROR))->not->toContain('Contact', $scope, 'fields');
});

it('rejects edited JSON another source site session expiry and token tampering', function(string $change): void {
    $tokens = new ManualImportReviewToken(str_repeat('k', 32));
    $source = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $scope = str_repeat('s', 64);
    $json = sourceImportJson([sourceImportDefinition()]);
    $token = $tokens->issue(1, $scope, $source, 0, $json, str_repeat('a', 64), 1000);

    if ($change === 'signature') {
        $token = substr($token, 0, -64).str_repeat('0', 64);
    }

    if ($change === 'purpose') {
        $token = 'p1'.substr($token, 2);
    }

    if ($change === 'secret') {
        $tokens = new ManualImportReviewToken(str_repeat('z', 32));
    }

    expect(fn() => $tokens->verify($token, $change === 'site' ? 2 : 1, $change === 'actor' ? str_repeat('t', 64) : $scope, $change === 'source' ? 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb' : $source,
        $change === 'json' ? $json.' ' : $json, match ($change) {
        'expiry' => 1900,
        'future' => 999,
        default => 1001,
    }))->toThrow(ContractViolation::class, 'IMPORT_PREVIEW_INVALID');
})->with(['json', 'source', 'site', 'actor', 'expiry', 'future', 'signature', 'purpose', 'secret']);