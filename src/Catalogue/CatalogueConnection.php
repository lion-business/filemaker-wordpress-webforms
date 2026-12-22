<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use Closure;
use mysqli;
use RuntimeException;
use Throwable;
use wpdb;

defined('ABSPATH') || exit;

final class CatalogueConnection extends wpdb
{
    private bool $catalogueTransaction = false;

    public function __construct()
    {
        global $wpdb;

        if (isset($wpdb) && get_class($wpdb) !== 'wpdb') {
            throw new RuntimeException('CATALOGUE_CUSTOM_DATABASE_UNSUPPORTED');
        }

        $this->suppress_errors(true);

        parent::__construct(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);

        $this->hide_errors();
        $this->suppress_errors(true);

        if (!$this->ready || !$this->dbh instanceof mysqli) {
            throw new RuntimeException('CATALOGUE_DATABASE_UNAVAILABLE');
        }

        $this->charset = 'utf8mb4';
        $this->collate = 'utf8mb4_bin';

        $this->set_charset($this->dbh, $this->charset, $this->collate);
    }

    public function db_connect($allow_bail = true)
    {
        return @parent::db_connect(false);
    }

    public function select($db, $dbh = null): void
    {
        $handle = $dbh ?? $this->dbh;

        if (!$handle instanceof mysqli || !@mysqli_select_db($handle, $db)) {
            $this->ready = false;

            throw new RuntimeException('CATALOGUE_DATABASE_UNAVAILABLE');
        }
    }

    public function check_connection($allow_bail = true): bool
    {
        return $this->catalogueTransaction ? false : parent::check_connection(false) === true;
    }

    /** @param int|string ...$values */
    public function sql(string $query, int|string ...$values): string 
    {
        $sql = $this->prepare($query, ...$values);

        if (!is_string($sql)) {
            throw new RuntimeException('CATALOGUE_QUERY_INVALID');
        }

        return $sql;
    }

    public function run(string $sql): int|bool
    {
        $result = $this->query($sql);

        if ($result === false) {
            throw new RuntimeException('CATALOGUE_DATABASE_FAILED');
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    public function rows(string $sql): array
    {
        $rows = $this->get_results($sql, ARRAY_A);

        if ($this->last_error !== '') {
            throw new RuntimeException('CATALOGUE_DATABASE_FAILED');
        }

        return $this->checkedRows($rows);
    }

    public function scalar(string $sql): ?string
    {
        $value = $this->get_var($sql);

        if ($this->last_error !== '') {
            throw new RuntimeException('CATALOGUE_DATABASE_FAILED');
        }

        return $value === null ? null : (string) $value;
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public function atomic(Closure $operation): mixed
    {
        if ($this->catalogueTransaction) {
            throw new RuntimeException('CATALOGUE_NESTED_TRANSACTION');
        }

        $this->catalogueTransaction = true;

        try {
            $this->run('START TRANSACTION');
            $result = $operation();

            if ($this->query('COMMIT') === false) {
                throw new RuntimeException('CATALOGUE_COMMIT_UNCONFIRMED');
            }

            return $result;
        } catch (Throwable $e) {
            try {
                $this->query('ROLLBACK');
            } catch (Throwable) {
                // Preserve the original failure.
            }

            throw $e;
        } finally {
            $this->catalogueTransaction = false;
        }
    }

    /** @return list<array<string, mixed>> */
    private function checkedRows(mixed $rows): array
    {
        if (!is_array($rows)) {
            throw new RuntimeException('CATALOGUE_DATABASE_FAILED');
        }

        $result = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new RuntimeException('CATALOGUE_DATABASE_FAILED');
            }

            $result[] = $row;
        }

        return $result;
    }

}