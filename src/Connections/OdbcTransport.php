<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use Closure;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

final class OdbcTransport
{
    /** @var Closure(string, string, string): PDO */
    private readonly Closure $factory;

    /** @param (Closure(string, string, string): PDO)|null $factory */
    public function __construct(?Closure $factory = null)
    {
        $this->factory = $factory ?? static function(string $dsn, string $username, string $password): PDO {
            if (!in_array('odbc', PDO::getAvailableDrivers(), true) || !defined('PDO::ODBC_ATTR_USE_CURSOR_LIBRARY') || !defined('PDO::ODBC_SQL_USE_DRIVER')) {
                throw new RuntimeException('ODBC_PDO_UNAVAILABLE');
            }

            try {
                return new PDO('odbc:'.$dsn, $username, $password, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_PERSISTENT => false,
                    (int) constant('PDO::ODBC_ATTR_USE_CURSOR_LIBRARY') => (int) constant('PDO::ODBC_SQL_USE_DRIVER')
                ]);

            } catch (Throwable) {
                throw new RuntimeException('ODBC_CONNECTION_FAILED');

            }
        };
    }

    /**
     * @param array<array-key, mixed> $parameters
     * @return list<array<string, mixed>>
     */
    public function read(string $dsn, string $username, string $password, string $sql, array $parameters = []): array 
    {
        $this->validate($dsn, $sql, $parameters);

        if (!str_starts_with($sql, 'SELECT ')) {
            throw new InvalidArgumentException('ODBC_QUERY_INVALID');
        }

        $statement = null;

        try {
            $pdo = $this->open($dsn, $username, $password);
            $statement = $this->prepare($pdo, $sql, $parameters);

            if (!@$statement->execute()) {
                throw new RuntimeException('ODBC_READ_FAILED');
            }

            $rows = [];
            $bytes = 0;

            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (count($rows) >= 2000) {
                    throw new RuntimeException('ODBC_RESPONSE_INVALID');
                }

                $normalized = [];

                foreach ($row as $key => $value) {
                    if (!is_scalar($value) && $value !== null) {
                        throw new RuntimeException('ODBC_RESPONSE_INVALID');
                    }

                    $bytes += strlen($key) + ($value === null ? 0 : strlen((string) $value));

                    if ($bytes > 1048576) {
                        throw new RuntimeException('ODBC_RESPONSE_TOO_LARGE');
                    }

                    $normalized[$key] = $value;
                }

                $rows[] = $normalized;
            }

            return $rows;

        } catch (Throwable) {
            throw new RuntimeException('ODBC_READ_FAILED');

        } finally {
            $this->close($statement);

        }
    }

    /** @param array<array-key, mixed> $parameters */
    public function insert(string $dsn, string $username, string $password, string $sql, array $parameters, Closure $onTransmit): int 
    {
        $this->validate($dsn, $sql, $parameters);

        if (!str_starts_with($sql, 'INSERT INTO ')) {
            throw new InvalidArgumentException('ODBC_QUERY_INVALID');
        }

        $statement = null;

        try {
            $pdo = $this->open($dsn, $username, $password);
            $statement = $this->prepare($pdo, $sql, $parameters);

            $onTransmit();

            if (!@$statement->execute()) {
                throw new RuntimeException('ODBC_WRITE_UNCONFIRMED');
            }

            return $statement->rowCount();

        } finally {
            $this->close($statement);

        }
    }

    private function open(string $dsn, string $username, string $password): PDO 
    {
        $pdo = ($this->factory)($dsn, $username, $password);

        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'odbc' || !$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION) || !$pdo->setAttribute(PDO::ATTR_AUTOCOMMIT, true)) {
            throw new RuntimeException('ODBC_CONNECTION_INVALID');
        }

        return $pdo;
    }

    /** @param array<array-key, mixed> $parameters */
    private function prepare(PDO $pdo, string $sql, array $parameters): PDOStatement 
    {
        $statement = $pdo->prepare($sql);

        if ($statement === false) {
            throw new RuntimeException('ODBC_PREPARE_FAILED');
        }

        foreach ($parameters as $index => $value) {
            if (!$statement->bindValue($index + 1, $value, PDO::PARAM_STR)) {
                throw new RuntimeException('ODBC_BIND_FAILED');
            }
        }

        return $statement;
    }

    /** @param array<array-key, mixed> $parameters */
    private function validate(string $dsn, string $sql, array $parameters): void 
    {
        if (!OdbcSettings::validDsn($dsn) || strlen($sql) > 65536 || !array_is_list($parameters)) {
            throw new InvalidArgumentException('ODBC_QUERY_INVALID');
        }

        $bytes = 0;

        foreach ($parameters as $value) {
            if (!is_string($value) || preg_match('//u', $value) !== 1 || str_contains($value, "\0")) {
                throw new InvalidArgumentException('ODBC_PARAMETER_INVALID');
            }

            $bytes += strlen($value);
        }

        if ($bytes > 1048576) {
            throw new InvalidArgumentException('ODBC_PARAMETER_TOO_LARGE');
        }
    }

    private function close(?PDOStatement $statement): void
    {
        if ($statement !== null) {
            try {
                @$statement->closeCursor();
                
            } catch (Throwable) {
                // Cleanup cannot reverse confirmed execution evidence.
            }
        }
    }
}