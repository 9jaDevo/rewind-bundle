<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Doctrine\Middleware;

use Acencyril\RewindBundle\Recorder;
use Doctrine\Bundle\DoctrineBundle\Middleware\ConnectionNameAwareInterface;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * On every connection: writes made during a tool call that Doctrine's entities do not explain are
 * noted, so an undo says what it leaves behind. And the moment just before COMMIT, to record there.
 */
final class SeeWrites implements Middleware, ConnectionNameAwareInterface
{
    private string $connection = 'default';

    public function __construct(private readonly Recorder $recorder)
    {
    }

    public function setConnectionName(string $name): void
    {
        $this->connection = $name;
    }

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this->recorder, $this->connection) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly Recorder $recorder, private readonly string $connection)
            {
                parent::__construct($driver);
            }

            public function connect(#[\SensitiveParameter] array $params): DriverConnection
            {
                return new WatchedConnection(parent::connect($params), $this->recorder, $this->connection);
            }
        };
    }
}
