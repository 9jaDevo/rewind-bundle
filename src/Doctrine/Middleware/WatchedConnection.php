<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Doctrine\Middleware;

use Acencyril\RewindBundle\Recorder;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/** @internal */
final class WatchedConnection extends AbstractConnectionMiddleware
{
    public function __construct(Connection $connection, private readonly Recorder $recorder, private readonly string $name)
    {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new class(parent::prepare($sql), $this->recorder, $this->name, $sql) extends AbstractStatementMiddleware {
            public function __construct(Statement $statement, private readonly Recorder $recorder, private readonly string $name, private readonly string $sql)
            {
                parent::__construct($statement);
            }

            public function execute(): Result
            {
                $result = parent::execute();
                $this->recorder->sawWrite($this->name, $this->sql);

                return $result;
            }
        };
    }

    public function query(string $sql): Result
    {
        $result = parent::query($sql);
        $this->recorder->sawWrite($this->name, $sql);

        return $result;
    }

    public function exec(string $sql): int|string
    {
        $count = parent::exec($sql);
        $this->recorder->sawWrite($this->name, $sql);

        return $count;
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
