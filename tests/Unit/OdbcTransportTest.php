<?php

declare(strict_types=1);

use FileMakerForms\Connections\OdbcSettings;
use FileMakerForms\Connections\OdbcSql;
use FileMakerForms\Connections\OdbcTransport;
use FileMakerForms\Contracts\ContractViolation;

it('round trips administrator entered DSN and database settings', function(): void {
    $settings = new OdbcSettings('FM Test', 'Test File');
    $restored = OdbcSettings::fromJson($settings->toJson());

    expect($restored->dsn)->toBe('FM Test');
    expect($restored->database)->toBe('Test File');

    $restored->assertDatabase('Test File');

    expect(fn() => $restored->assertDatabase('Other File'))->toThrow(ContractViolation::class, 'ODBC_DATABASE_MISMATCH');
    expect(fn() => new OdbcSettings('FM_Test;UID=another', 'Test File'))->toThrow(InvalidArgumentException::class, 'ODBC_SETTINGS_INVALID');
    expect(fn() => OdbcSettings::fromJson('odbc://accounts'))->toThrow(ContractViolation::class, 'ODBC_SETTINGS_REQUIRED');
});

it('quotes identifiers and keeps user values out of SQL', function(): void {
    $value = "'/etc/passwd'";
    $plan = (new OdbcSql())->insert('Incoming"Data', ['email' => 'Reply"Address'], (object) ['email' => $value]);

    expect($plan['sql'])->toBe('INSERT INTO "Incoming""Data" ("Reply""Address") VALUES (?)');
    expect($plan['parameters'])->toBe([$value]);
    expect($plan['sql'])->not->toContain($value);
});

it('binds parameters and marks transmission only immediately before execution', function(): void {
    $pdo = new RecordingOdbcPdo();
    $transport = new OdbcTransport(static fn(string $dsn, string $user, string $password): PDO => $pdo);
    $marked = 0;

    $affected = $transport->insert('FM_Test', 'user', 'password', 'INSERT INTO "Incoming" ("Email") VALUES (?)', ["'/etc/passwd'"], static function() use(&$marked, $pdo): void {
        expect($pdo->executions)->toBe(0);
        $marked++;
    });

    expect($affected)->toBe(1);
    expect($marked)->toBe(1);
    expect($pdo->executions)->toBe(1);
    expect($pdo->statements[0]->bindings)->toBe([1 => "'/etc/passwd'"]);
    expect($pdo->statements[0]->closed)->toBeTrue();
});

it('does not mark a failed preparation as transmitted', function(): void {
    $pdo = new RecordingOdbcPdo();
    $pdo->failPrepare = true;
    $transport = new OdbcTransport(static fn(string $dsn, string $user, string $password): PDO => $pdo);
    $marked = false;

    expect(function() use($transport, &$marked): void {
        $transport->insert('FM_Test', 'user', 'password', 'INSERT INTO "Incoming" ("Email") VALUES (?)', ['test@example.com'], static function() use(&$marked): void {
            $marked = true;
        });
    })->toThrow(PDOException::class);

    expect($marked)->toBeFalse();
    expect($pdo->executions)->toBe(0);
});

it('never replays an execution with a lost response', function(): void {
    $pdo = new RecordingOdbcPdo();
    $pdo->failExecute = true;
    $transport = new OdbcTransport(static fn(string $dsn, string $user, string $password): PDO => $pdo);
    $marked = false;

    expect(function() use($transport, &$marked): void {
        $transport->insert('FM_Test', 'user', 'password', 'INSERT INTO "Incoming" ("Email") VALUES (?)', ['test@example.com'], static function() use(&$marked): void {
            $marked = true;
        });
    })->toThrow(PDOException::class);

    expect($marked)->toBeTrue();
    expect($pdo->executions)->toBe(1);
    expect($pdo->statements[0]->closed)->toBeTrue();
});