<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Doctrine;

use Acencyril\RewindBundle\Row;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/** Reads and writes rows by their columns, whatever the entities say today. */
final class Rows
{
    public function __construct(private readonly Connection $connection, private readonly Relations $relations)
    {
    }

    /**
     * @param array<string, mixed> $where column => value as read by Row, or [value, binding type]
     *
     * @return list<array<string, mixed>>
     */
    public function find(string $table, array $where, bool $lock = false, bool $exact = false): array
    {
        [$sql, $values, $types] = $this->where($table, $where, $exact);

        return array_map(Row::read(...), $this->connection->fetchAllAssociative(
            'SELECT * FROM '.$table.' WHERE '.$sql.($lock && !$this->connection->getDatabasePlatform() instanceof SQLitePlatform ? ' FOR UPDATE' : ''), $values, $types,
        ));
    }

    /** @param array<string, mixed> $row */
    public function insert(string $table, array $row): void
    {
        $values = $types = [];
        foreach ($row as $column => $value) {
            [$values[], $types[]] = $this->bind($table, (string) $column, $value);
        }
        $this->connection->executeStatement(\sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', array_map($this->quote(...), array_map('strval', array_keys($row)))), implode(', ', array_fill(0, \count($row), '?'))), $values, $types);
    }

    /**
     * @param array<string, mixed> $set
     * @param array<string, mixed> $key
     */
    public function update(string $table, array $set, array $key, ?string $increment = null): void
    {
        $sql = $values = $types = [];
        foreach ($set as $column => $value) {
            $sql[] = $this->quote((string) $column).' = ?';
            [$values[], $types[]] = $this->bind($table, (string) $column, $value);
        }
        null !== $increment && $sql[] = $this->quote($increment).' = '.$this->quote($increment).' + 1';
        [$where, $v, $t] = $this->where($table, $key, true);
        $this->connection->executeStatement('UPDATE '.$table.' SET '.implode(', ', $sql).' WHERE '.$where, [...$values, ...$v], [...$types, ...$t]);
    }

    /** @param array<string, mixed> $key */
    public function delete(string $table, array $key): void
    {
        [$where, $values, $types] = $this->where($table, $key, true);
        $this->connection->executeStatement('DELETE FROM '.$table.' WHERE '.$where, $values, $types);
    }

    /**
     * @param array<string, mixed> $where
     * @param bool                 $exact the names come from the database: quoted as they are. Otherwise from the mapping: written as Doctrine writes them
     *
     * @return array{string, list<mixed>, list<mixed>}
     */
    private function where(string $table, array $where, bool $exact): array
    {
        $sql = $values = $types = [];
        foreach ($where as $name => $value) {
            $column = $exact ? $this->quote((string) $name) : (string) $name;
            if (null === $value) {
                $sql[] = $column.' IS NULL';
                continue;
            }
            $sql[] = $column.' = ?';
            [$values[], $types[]] = \is_array($value) && array_is_list($value) ? $value : $this->bind($table, (string) $name, $value);
        }

        return [implode(' AND ', $sql), $values, $types];
    }

    /** @return array{mixed, ParameterType} */
    private function bind(string $table, string $column, mixed $value): array
    {
        return \is_array($value) ? [Row::bind($value)[0], $this->relations->binding($table, $column)] : Row::bind($value);
    }

    private function quote(string $name): string
    {
        return $this->connection->quoteSingleIdentifier($name);
    }
}
