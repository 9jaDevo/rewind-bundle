<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle;

use Doctrine\ORM\EntityManagerInterface;

/** What one flush is about to change, read before it does. @internal */
final class PendingFlush
{
    /** @var array<string, true> the tables Doctrine will write to, normalised */
    public array $tables = [];
    /** @var array<string, array{table: string, key: array<string, mixed>, row: array<string, mixed>, deleting: ?int}> */
    public array $watched = [];
    /** @var list<array{table: string, where: array<string, mixed>, rows: array<string, array<string, mixed>>}> */
    public array $links = [];
    /** @var list<array{string, object, iterable<object>}> */
    public array $newOwners = [];
    /** @var list<object> in the order Doctrine inserted them */
    public array $inserted = [];
    /** @var array<int, int> object id => rank, in the order Doctrine removed them */
    public array $removed = [];
    /** the entity whose removal is being looked at: its row, and those that go with it */
    public ?int $deleting = null;
    /** @var (\Closure(): void)|null reads the rows as they are before the flush; null once done */
    public ?\Closure $read = null;
    /** @var array<string, true> */
    public array $visited = [];

    public function __construct(public readonly int $number, public readonly EntityManagerInterface $em)
    {
    }
}
