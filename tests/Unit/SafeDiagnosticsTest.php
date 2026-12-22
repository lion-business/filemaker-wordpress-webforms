<?php

declare(strict_types=1);

use FileMakerForms\Support\SafeDiagnostics;

it('logs a safe event with a matching diagnostic reference', function(): void {
    $lines = [];
    $logger = new SafeDiagnostics(function(string $line) use(&$lines): void {
        $lines[] = $line;
    });

    $reference = $logger->record('SYNC_FAILED');

    expect($reference)->toMatch('/^[a-f0-9]{16}$/D');
    expect($lines)->toBe(["[FileMaker Forms] SYNC_FAILED reference={$reference}"]);
});

it('does not log arbitrary message text as an event', function(): void {
    $line = '';
    $logger = new SafeDiagnostics(function(string $message) use(&$line): void {
        $line = $message;
    });
    $logger->record("password=private\nforged log entry");

    expect($line)->toContain('INTERNAL_ERROR');
    expect($line)->not->toContain('private');
    expect($line)->not->toContain("\n");
});

it('does not mask the application outcome if logging fails', function(): void {
    $logger = new SafeDiagnostics(function(string $line): void {
        throw new RuntimeException('logging unavailable');
    });

    expect($logger->record('SYNC_FAILED'))->toBeNull();
});