<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle;

/**
 * One row, before and after. Rows are kept as the database returned them (column name => value),
 * so putting them back does not depend on what the entities have become since.
 */
final class Change
{
    public const INSERT = 'insert';
    public const UPDATE = 'update';
    public const DELETE = 'delete';
    /** a row of a many-to-many join table, added */
    public const LINK = 'link';
    /** a row of a many-to-many join table, removed */
    public const UNLINK = 'unlink';

    /**
     * @param string                    $table  the table as Doctrine writes it in SQL (quoted if it has to be)
     * @param array<string, mixed>      $key
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function __construct(
        public readonly int $flush,
        public readonly string $operation,
        public readonly string $table,
        public readonly array $key,
        public readonly ?array $before,
        public readonly ?array $after,
    ) {
    }

    /** @return list<string> */
    public function columns(): array
    {
        if (null === $this->before || null === $this->after) {
            return array_map('strval', array_keys($this->after ?? $this->before ?? []));
        }

        return array_values(array_filter(array_map('strval', array_keys($this->after)), fn (string $c): bool => !Row::same($this->before[$c] ?? null, $this->after[$c])));
    }

    public function describe(): string
    {
        return $this->table.' '.implode(', ', array_map(static fn ($k, $v) => $k.'='.Row::display($v), array_keys($this->key), $this->key));
    }
}
