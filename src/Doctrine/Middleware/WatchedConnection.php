<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Doctrine\Middleware;

use Acencyril\RewindBundle\Recorder;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

/**
 * A write in plain SQL goes through the recorder, which reads the rows it is about to change.
 *
 * @internal
 */
final class WatchedConnection extends AbstractConnectionMiddleware
{
    /** the id the last INSERT of the application gave: what Rewind writes after it would hide it */
    private int|string|\Throwable|null $lastId = null;
    /** a transaction opened in plain SQL, which DBAL knows nothing about */
    private bool $plainTransaction = false;

    public function __construct(Connection $connection, private readonly Recorder $recorder, private readonly string $name)
    {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new class(parent::prepare($sql), $this, $sql) extends AbstractStatementMiddleware {
            /** @var array<int|string, array{mixed, ParameterType}> */
            private array $bound = [];

            public function __construct(Statement $statement, private readonly WatchedConnection $connection, private readonly string $sql)
            {
                parent::__construct($statement);
            }

            public function bindValue(int|string $param, mixed $value, ParameterType $type): void
            {
                $this->bound[$param] = [$value, $type];
                parent::bindValue($param, $value, $type);
            }

            public function execute(): Result
            {
                return $this->connection->watch($this->sql, $this->bound, fn (): Result => parent::execute());
            }
        };
    }

    public function query(string $sql): Result
    {
        return $this->watch($sql, [], fn (): Result => parent::query($sql));
    }

    public function exec(string $sql): int|string
    {
        return $this->watch($sql, [], fn (): int|string => parent::exec($sql));
    }

    public function getNativeConnection()
    {
        $this->recorder->bypassed($this->name);

        return parent::getNativeConnection();
    }

    public function lastInsertId(): int|string
    {
        if ($this->lastId instanceof \Throwable) {
            throw $this->lastId;
        }

        return $this->lastId ?? parent::lastInsertId();
    }

    /**
     * @template T of Result|int|string
     *
     * @param array<int|string, array{mixed, ParameterType}> $bound
     * @param \Closure(): T                                  $run
     *
     * @return T
     */
    public function watch(string $sql, array $bound, \Closure $run): Result|int|string
    {
        if ($this->recorder->isWritingItsOwn()) {
            return $run();
        }
        $this->lastId = null;
        if (1 === preg_match('/^\s*(BEGIN|START\s+TRANSACTION|COMMIT|END|ROLLBACK(?!\s+(?:\w+\s+)?TO\b))\b/i', $sql, $m)) {
            $this->plainTransaction = \in_array(strtoupper($m[1][0]), ['B', 'S'], true);
        }

        return $this->recorder->native($this->name, $sql, $bound, $run, $this->plainTransaction, function (): int|string|null {
            try {
                return $this->lastId = parent::lastInsertId();
            } catch (\Throwable $e) {
                $this->lastId = $e;

                return null;
            }
        });
    }

    public function beginTransaction(): void
    {
        parent::beginTransaction();
        $this->recorder->began($this->name);
    }

    public function commit(): void
    {
        try {
            $this->recorder->beforeCommit($this->name);
        } catch (\Throwable $e) {
            // DBAL considers the transaction over once commit() was called: ended here, on the right side
            parent::rollBack();
            $this->recorder->rolledBack($this->name);
            throw $e;
        }
        parent::commit();
    }

    public function rollBack(): void
    {
        parent::rollBack();
        $this->recorder->rolledBack($this->name);
    }
}
