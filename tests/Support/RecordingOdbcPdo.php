<?php

declare(strict_types=1);

final class RecordingOdbcPdo extends PDO
{
    /** @var list<RecordingOdbcStatement> */
    public array $statements = [];
    /** @var list<list<array<string, mixed>>> */
    public array $replies = [];
    public int $affected = 1;
    public bool $failPrepare = false;
    public bool $failExecute = false;
    public int $executions = 0;

    public function __construct() 
    {}

    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_DRIVER_NAME ? 'odbc' : true;
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        return true;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false 
    {
        if ($this->failPrepare) {
            throw new PDOException('Simulated prepare failure');
        }

        $statement = new RecordingOdbcStatement($this, $query, array_shift($this->replies) ?? []);
        $this->statements[] = $statement;

        return $statement;
    }
}

final class RecordingOdbcStatement extends PDOStatement
{
    /** @var array<int|string, mixed> */
    public array $bindings = [];
    public bool $closed = false;

    /** @param list<array<string, mixed>> $rows */
    public function __construct(private readonly RecordingOdbcPdo $owner, public readonly string $sql, private array $rows) 
    {}

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool 
    {
        $this->bindings[$param] = $value;

        return true;
    }

    public function execute(?array $params = null): bool
    {
        $this->owner->executions++;

        if ($this->owner->failExecute) {
            throw new PDOException('Simulated lost execution response');
        }

        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed 
    {
        return array_shift($this->rows) ?? false;
    }

    public function rowCount(): int
    {
        return $this->owner->affected;
    }

    public function closeCursor(): bool
    {
        $this->closed = true;

        return true;
    }
}