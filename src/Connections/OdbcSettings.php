<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use InvalidArgumentException;
use stdClass;
use Throwable;

defined('ABSPATH') || exit;

final class OdbcSettings
{
    public function __construct(public readonly string $dsn, public readonly string $database) 
    {
        if (!self::validDsn($dsn) || trim($database) === '' || strlen($database) > 255 || preg_match('//u', $database) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $database) !== 0) {
            throw new InvalidArgumentException('ODBC_SETTINGS_INVALID');
        }
    }

    public static function validDsn(string $dsn): bool
    {
        return $dsn === trim($dsn) && preg_match('/^[A-Za-z0-9_][A-Za-z0-9_. -]{0,127}$/D', $dsn) === 1;
    }

    public function toJson(): string
    {
        return json_encode(['dsn' => $this->dsn, 'database' => $this->database], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public static function fromJson(string $json): self
    {
        try {
            $document = (new StrictJsonDecoder())->decode($json, 2048);

            if (!$document instanceof stdClass) {
                throw new InvalidArgumentException();
            }

            $keys = array_keys(get_object_vars($document));
            sort($keys, SORT_STRING);

            if ($keys !== ['database', 'dsn'] || !is_string($document->dsn) || !is_string($document->database)) {
                throw new InvalidArgumentException();
            }

            return new self($document->dsn, $document->database);

        } catch (Throwable) {
            throw new ContractViolation('ODBC_SETTINGS_REQUIRED');

        }
    }

    public function assertDatabase(string $database): void
    {
        if ($database !== $this->database) {
            throw new ContractViolation('ODBC_DATABASE_MISMATCH');
        }
    }

    public static function label(string $endpoint): string
    {
        if (str_starts_with($endpoint, 'odbc://')) {
            return __('ODBC configuration required', 'filemaker-forms');
        }

        $settings = self::fromJson($endpoint);

        return "{$settings->dsn} / {$settings->database}";
    }
}