<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle;

use Acencyril\RewindBundle\Doctrine\NativeWrite;
use Acencyril\RewindBundle\Doctrine\Relations;
use Acencyril\RewindBundle\Doctrine\Rows;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Knows which tool call is running, and records what it changes. The rows are read before Doctrine
 * writes them, read again just before the transaction is committed, and the difference is written
 * in that same transaction: a change is never saved without its undo, nor the other way round.
 */
final class Recorder implements ResetInterface
{
    /** @var \WeakMap<object, list<RunningCall>> the calls running, innermost last, per fiber (parallel tool calls do not mix) */
    private \WeakMap $running;
    private readonly object $main;
    private ?string $run = null;
    private bool $own = false;
    /** @var \WeakMap<EntityManagerInterface, Relations> */
    private \WeakMap $relations;
    /** @var list<string> */
    private readonly array $ignored;

    /**
     * @param string       $connectionName the one connection whose changes are recorded
     * @param list<string> $ignoredTables  neither recorded nor mentioned (sessions, message queue…)
     * @param (\Closure(): EntityManagerInterface)|null $em whose mapping says how the rows a plain SQL query changes are told apart
     * @param int          $nativeRows     a plain SQL query that changes more rows than this is mentioned, not recorded. 0: none is
     */
    public function __construct(private readonly ActionStore $store, private readonly CurrentUser $user, private readonly string $connectionName = 'default', array $ignoredTables = [], private readonly ?\Closure $em = null, private readonly int $nativeRows = 1000)
    {
        $this->running = new \WeakMap();
        $this->relations = new \WeakMap();
        $this->main = new \stdClass();
        $this->ignored = array_map(Row::table(...), $ignoredTables);
    }

    /** @param array<string, mixed> $arguments */
    public function start(string $tool, array $arguments, ?string $class = null, ?string $method = null, ?string $cannotUndo = null, bool $compensable = false): RunningCall
    {
        $call = new RunningCall(bin2hex(random_bytes(6)), $tool, $this->run(), $this->user->identifier(), $arguments, $class, $method, $cannotUndo, $compensable);
        $this->running[$this->fiber()] = [...($this->running[$this->fiber()] ?? []), $call];

        return $call;
    }

    /** The innermost call of this fiber ended. @return ?string the action's id, null if it changed nothing that can be told */
    public function end(string $outcome, mixed $result = null): ?string
    {
        $calls = $this->running[$this->fiber()] ?? [];
        $call = array_pop($calls);
        $this->running[$this->fiber()] = $calls;
        if (null === $call) {
            return null;
        }

        return $this->quietly(fn (): ?string => $this->close($call, $outcome, $result));
    }

    /** Every call made until the next one belongs to this run: a conversation, a job. By default, one run per HTTP request, command or message. */
    public function useRun(?string $run): void
    {
        $this->run = $run;
    }

    public function run(): string
    {
        return $this->run ??= bin2hex(random_bytes(6));
    }

    public function current(): ?RunningCall
    {
        $calls = $this->running[$this->fiber()] ?? [];

        return $calls[array_key_last($calls) ?? -1] ?? null;
    }

    /**
     * What the undo itself writes is not a change to record.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function quietly(\Closure $work): mixed
    {
        [$before, $this->own] = [$this->own, true];
        try {
            return $work();
        } finally {
            $this->own = $before;
        }
    }

    public function isWritingItsOwn(): bool
    {
        return $this->own;
    }

    public function relations(EntityManagerInterface $em): Relations
    {
        return $this->relations[$em] ??= new Relations($em);
    }

    public function reset(): void
    {
        $this->running = new \WeakMap();
        $this->run = null;
        $this->own = false;
    }

    /** onFlush: Doctrine is about to write. The rows as they are now. */
    public function beforeFlush(EntityManagerInterface $em): void
    {
        $call = $this->current();
        if (null === $call || $this->own || $em->getConnection() !== $this->store->connection()) {
            return;
        }
        $plan = $call->flush = new PendingFlush(++$call->flushes, $em);
        $plan->read = fn () => $this->quietly(function () use ($em, $plan): void {
            $relations = $this->relations($em);
            $rows = new Rows($em->getConnection(), $relations);
            $uow = $em->getUnitOfWork();
            foreach ($uow->getScheduledEntityInsertions() as $entity) {
                foreach ($relations->tablesOf($em->getClassMetadata($entity::class)) as $table) {
                    $plan->tables[Row::table($table)] = true;
                }
            }
            foreach ($uow->getScheduledEntityUpdates() as $entity) {
                foreach ($relations->tablesOf($em->getClassMetadata($entity::class)) as $table) {
                    $this->watch($plan, $rows, $relations, $table, $relations->keyOf($entity));
                }
            }
            foreach ($uow->getScheduledEntityDeletions() as $entity) {
                foreach ($relations->tablesOf($em->getClassMetadata($entity::class)) as $table) {
                    $plan->tables[Row::table($table)] = true;
                }
                $plan->deleting = spl_object_id($entity);
                foreach (array_reverse($relations->tablesOf($em->getClassMetadata($entity::class))) as $table) {
                    $this->watchDeleted($plan, $rows, $relations, $table, $relations->keyOf($entity));
                }
            }
            foreach ([...$uow->getScheduledCollectionUpdates(), ...$uow->getScheduledCollectionDeletions()] as $collection) {
                \assert($collection instanceof PersistentCollection);
                $mapping = $collection->getMapping();
                $owner = $collection->getOwner();
                if (null === $owner || !$mapping->isManyToMany() || !$mapping->isOwningSide()) {
                    continue;
                }
                $table = $relations->joinTable($em->getClassMetadata($owner::class), $mapping->fieldName);
                $plan->tables[Row::table($table)] = true;
                if (!$uow->isScheduledForInsert($owner)) {
                    $this->watchLinks($plan, $rows, $relations, $table, $relations->keyOf($owner), $mapping->joinTable->joinColumns, $em, $owner);
                } else {
                    $plan->newOwners[] = [$table, $owner, $mapping->joinTable->joinColumns];
                }
            }
        });
        if ($em->getConnection()->isTransactionActive()) {
            $this->readBefore($plan);
        }
    }

    /** The transaction has begun: the rows are read, and locked, inside it, so nobody changes them between this reading and Doctrine's write. */
    public function began(string $connection): void
    {
        if ($connection === $this->connectionName && !$this->own && null !== $plan = $this->current()?->flush) {
            $this->readBefore($plan);
        }
    }

    private function readBefore(PendingFlush $plan): void
    {
        [$read, $plan->read] = [$plan->read, null];
        null !== $read && $read();
    }

    /** Doctrine inserted this entity: the order matters to take them back. */
    public function inserted(object $entity): void
    {
        if (null !== $plan = $this->current()?->flush) {
            $plan->inserted[] = $entity;
        }
    }

    public function removed(object $entity): void
    {
        if (null !== $plan = $this->current()?->flush) {
            $plan->removed[spl_object_id($entity)] = \count($plan->removed);
        }
    }

    /** Everything is written, nothing is committed yet: the rows as they became. */
    public function beforeCommit(?string $connection = null): void
    {
        $call = $this->current();
        if (null === $call || $this->own || (null !== $connection && $connection !== $this->connectionName) || null === $plan = $call->flush) {
            return;
        }
        $call->flush = null;
        $this->settle($call, $plan);
    }

    /** The difference between the rows read before and what they are now, written down. */
    private function settle(RunningCall $call, PendingFlush $plan): void
    {
        $this->quietly(function () use ($call, $plan): void {
            $relations = $this->relations($plan->em);
            $rows = new Rows($plan->em->getConnection(), $relations);
            $changes = [];
            foreach ($plan->inserted as $entity) {
                foreach ($relations->tablesOf($plan->em->getClassMetadata($entity::class)) as $table) {
                    foreach ($rows->find($table, $relations->keyOf($entity)) as $row) {
                        $changes[] = new Change($plan->number, Change::INSERT, $table, self::key($row, $relations->key($table)), null, $row);
                    }
                }
            }
            $order = static fn (array $w): int => $plan->removed[$w['deleting']] ?? -1;
            uasort($plan->watched, static fn (array $a, array $b): int => $order($a) <=> $order($b));
            foreach ($plan->added as [$table, $row]) {
                $changes[] = [] === $relations->key($table)
                    ? new Change($plan->number, Change::LINK, $table, $row, null, $row)
                    : new Change($plan->number, Change::INSERT, $table, self::key($row, $relations->key($table)), null, $row);
            }
            foreach ($plan->watched as ['table' => $table, 'key' => $key, 'row' => $before]) {
                $after = $rows->find($table, $key, exact: true)[0] ?? null;
                if (null === $after) {
                    $changes[] = new Change($plan->number, Change::DELETE, $table, $key, $before, null);
                } elseif ([] !== ($change = new Change($plan->number, Change::UPDATE, $table, $key, $before, $after))->columns()) {
                    $changes[] = $change;
                }
            }
            foreach ($plan->newOwners as [$table, $owner, $columns]) {
                $this->watchLinks($plan, $rows, $relations, $table, $relations->keyOf($owner), $columns, $plan->em, $owner, false);
            }
            foreach ($plan->links as $link) {
                ['table' => $table, 'where' => $where, 'rows' => $before] = $link;
                $exact = $link['exact'] ?? false;
                $after = self::keyed($rows->find($table, $where, exact: $exact));
                foreach (array_diff_key($after, $before) as $row) {
                    $changes[] = new Change($plan->number, Change::LINK, $table, $row, null, $row);
                }
                foreach (array_diff_key($before, $after) as $row) {
                    $changes[] = new Change($plan->number, Change::UNLINK, $table, $row, $row, null);
                }
            }
            $this->write($call, self::unique($changes));
        });
    }

    /** The transaction did not go through: nothing of this flush exists. */
    public function rolledBack(string $connection): void
    {
        if ($connection === $this->connectionName && !$this->own && null !== $call = $this->current()) {
            $call->flush = null;
        }
    }

    /**
     * A query is about to run. If it writes in plain SQL during a tool call, the rows it is about to change
     * are read first, with its own WHERE, and the difference is saved in the same transaction. A query that
     * is not understood, or that touches too many rows, runs as it would have and is mentioned.
     *
     * @template T of Result|int|string
     *
     * @param array<int|string, array{mixed, mixed}> $bound
     * @param \Closure(): T                          $run
     * @param bool                                   $plainTransaction a transaction was opened in plain SQL: ours cannot be
     * @param \Closure(): (int|string|null)          $lastId
     *
     * @return T
     */
    public function native(string $connection, string $sql, array $bound, \Closure $run, bool $plainTransaction, \Closure $lastId): Result|int|string
    {
        $call = $this->current();
        if (null === $call || $this->own || null === $table = $this->writtenTo($call, $connection, $sql)) {
            return $run();
        }
        $write = $connection === $this->connectionName && !$plainTransaction && $this->nativeRows > 0 && null !== $this->em ? NativeWrite::parse($sql) : null;
        if (null === $write) {
            $result = $run();
            $call->untracked[$connection === $this->connectionName ? $table : $table.' ('.$connection.')'] = true;

            return $result;
        }
        $em = ($this->em)();
        $relations = $this->relations($em);
        $c = $this->store->connection();
        $mine = !$c->isTransactionActive();
        $mine && $this->quietly($c->beginTransaction(...));
        try {
            $plan = new PendingFlush(++$call->flushes, $em);
            $followed = NativeWrite::INSERT === $write->operation
                ? $relations->knows($write->table)
                : $this->attempt(fn (): bool => $this->readTargets($plan, $relations, $write, $bound));
            $result = $run();
            // asked at once: the next query, a savepoint included, makes MySQL forget it. PostgreSQL keeps it, and refuses the question when there is none
            $id = NativeWrite::INSERT !== $write->operation || $c->getDatabasePlatform() instanceof PostgreSQLPlatform ? null : $lastId();
            if ($followed) {
                $followed = NativeWrite::INSERT === $write->operation
                    ? $this->attempt(fn (): bool => $this->findAdded($plan, $relations, $write, $bound, $id))
                    : $this->sameRows($plan, $relations, $write, $result instanceof Result ? $result->rowCount() : $result);
            }
            if ($followed) {
                $this->settle($call, $plan);
            } else {
                $call->untracked[$table] = true;
            }
        } catch (\Throwable $e) {
            $mine && $this->quietly(static fn () => $c->isTransactionActive() && $c->rollBack());
            throw $e;
        }
        $mine && $this->quietly($c->commit(...));

        return $result;
    }

    /** The table this query writes to, null if it does not write or if there is nothing to say about it. */
    private function writtenTo(RunningCall $call, string $connection, string $sql): ?string
    {
        if (1 !== preg_match('/^\s*(?:WITH\b.*?\b)?(?:INSERT\s+(?:IGNORE\s+|OR\s+\w+\s+)?INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO|MERGE\s+INTO|TRUNCATE(?:\s+TABLE)?)\s+(?:ONLY\s+)?([\w."`\[\]]+)/is', (string) preg_replace('~/\*.*?\*/|--[^\n]*~s', ' ', $sql), $m)) {
            return null;
        }
        $table = Row::table($m[1]);

        return \in_array($table, $this->ignored, true) || ($connection === $this->connectionName && isset($call->flush?->tables[$table])) ? null : $table;
    }

    /** Behind a savepoint: a reading the database refuses must not break the transaction of the application. @param \Closure(): bool $read */
    private function attempt(\Closure $read): bool
    {
        return $this->quietly(function () use ($read): bool {
            $c = $this->store->connection();
            $c->beginTransaction();
            try {
                $ok = $read();
                $c->commit();

                return $ok;
            } catch (\Doctrine\DBAL\Exception|\LogicException) {
                $c->rollBack();

                return false;
            }
        });
    }

    /** The rows an UPDATE or a DELETE means, read and locked with its own WHERE. @param array<int|string, array{mixed, mixed}> $bound */
    private function readTargets(PendingFlush $plan, Relations $relations, NativeWrite $write, array $bound): bool
    {
        if (!$relations->knows($write->table) || null === $parameters = NativeWrite::parameters($write->where, $write->whereFirst, $bound)) {
            return false;
        }
        $table = $relations->sql($write->table);
        $columns = array_map(NativeWrite::plain(...), $relations->key($write->table));
        if (NativeWrite::UPDATE === $write->operation && ([] === $columns || [] !== array_intersect($columns, $write->columns))) {
            return false; // the key itself changes: which row became which cannot be told
        }
        $c = $this->store->connection();
        $read = $c->fetchAllAssociative(
            'SELECT '.('' === $write->alias ? '*' : $write->alias.'.*').' FROM '.$write->table.' '.$write->alias.('' === $write->where ? '' : ' WHERE '.$write->where)
            .' LIMIT '.($this->nativeRows + 1).($c->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE'),
            ...$parameters,
        );
        if (\count($read) > $this->nativeRows) {
            return false;
        }
        $rows = new Rows($c, $relations);
        foreach (array_map(Row::read(...), $read) as $row) {
            ++$plan->targets;
            if ([] === $relations->key($write->table)) {
                $plan->links[] = ['table' => $table, 'where' => $row, 'rows' => self::keyed([$row]), 'exact' => true];
            } elseif (NativeWrite::UPDATE === $write->operation) {
                $key = self::key($row, $relations->key($write->table));
                $plan->watched[$table.Row::encode($key)] = ['table' => $table, 'key' => $key, 'row' => $row, 'deleting' => null];
            } else {
                $key = [];
                foreach ($relations->key($write->table) as $column) {
                    $key[$column] = Row::pick($row, $column);
                }
                $this->watchDeleted($plan, $rows, $relations, $table, $key);
            }
        }

        return true;
    }

    /** Did the query touch the rows that were read, no more? MySQL only counts the rows that really changed. */
    private function sameRows(PendingFlush $plan, Relations $relations, NativeWrite $write, int|string $count): bool
    {
        if ((int) $count > $plan->targets || ((int) $count < $plan->targets && !(NativeWrite::UPDATE === $write->operation && $this->store->connection()->getDatabasePlatform() instanceof AbstractMySQLPlatform))) {
            return false;
        }

        return NativeWrite::UPDATE !== $write->operation || $this->quietly(function () use ($plan, $relations): bool {
            $rows = new Rows($this->store->connection(), $relations);
            foreach ($plan->watched as ['table' => $table, 'key' => $key]) {
                if ([] === $rows->find($table, $key, exact: true)) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * The rows an INSERT added: by the key it gave, or by the one the database made.
     *
     * @param array<int|string, array{mixed, mixed}> $bound
     */
    private function findAdded(PendingFlush $plan, Relations $relations, NativeWrite $write, array $bound, int|string|null $id): bool
    {
        $c = $this->store->connection();
        $platform = $c->getDatabasePlatform();
        $table = $relations->sql($write->table);
        $columns = [] === $relations->key($write->table) ? $write->names : $relations->key($write->table);
        if (\count($write->rows) > $this->nativeRows) {
            return false;
        }
        foreach ($write->rows as $row) {
            $sql = $values = $types = [];
            foreach ($columns as $column) {
                $given = array_search(NativeWrite::plain($column), $write->columns, true);
                $value = false === $given ? null : $row[$given];
                $parameters = null === $value || !$value['simple'] ? null : NativeWrite::parameters($value['sql'], $value['first'], $bound);
                if (null !== $parameters && [null] !== array_values($parameters[0])) {
                    $sql[] = $column.' = '.$value['sql'];
                    $values = [...$values, ...$parameters[0]];
                    $types = [...$types, ...$parameters[1]];
                    continue;
                }
                if (1 !== \count($columns) || 1 !== \count($write->rows) || (null !== $value && null === $parameters && !\in_array(strtoupper($value['sql']), ['NULL', 'DEFAULT'], true))) {
                    return false;
                }
                if ($platform instanceof PostgreSQLPlatform) {
                    // this table's own sequence: the last id of the session may come from a trigger
                    $sequence = $c->fetchOne('SELECT pg_get_serial_sequence(?, ?)', [$table, NativeWrite::plain($column)]);
                    $id = \is_string($sequence) ? $c->fetchOne('SELECT currval(CAST(? AS regclass))', [$sequence]) : null;
                }
                if (null === $id || !is_numeric($id) || (int) $id < 1) {
                    return false;
                }
                $sql[] = $column.' = ?';
                $values[] = (int) $id;
                $types[] = ParameterType::INTEGER;
            }
            $found = array_map(Row::read(...), $c->fetchAllAssociative('SELECT * FROM '.$table.' WHERE '.implode(' AND ', $sql), $values, $types));
            if (1 !== \count($found)) {
                return false;
            }
            $plan->added[] = [$table, $found[0]];
        }

        return true;
    }

    private function fiber(): object
    {
        return \Fiber::getCurrent() ?? $this->main;
    }

    /** @param array<string, mixed> $key */
    private function watch(PendingFlush $plan, Rows $rows, Relations $relations, string $table, array $key): void
    {
        $plan->tables[Row::table($table)] = true;
        if (\in_array(Row::table($table), $this->ignored, true)) {
            return;
        }
        foreach ($rows->find($table, $key, lock: true) as $row) {
            $key = self::key($row, $relations->key($table));
            $plan->watched[$table.Row::encode($key)] ??= ['table' => $table, 'key' => $key, 'row' => $row, 'deleting' => $plan->deleting];
        }
    }

    /** The row, and before it those the database will remove or detach by itself (ON DELETE CASCADE, SET NULL). @param array<string, mixed> $key */
    private function watchDeleted(PendingFlush $plan, Rows $rows, Relations $relations, string $table, array $key): void
    {
        foreach ($rows->find($table, $key, lock: true) as $row) {
            $id = $table.Row::encode(self::key($row, $relations->key($table)));
            if (isset($plan->visited[$id])) {
                continue;
            }
            $plan->visited[$id] = true;
            foreach ($relations->pointingAt($table) as $foreign) {
                $where = array_map(static fn (string $referenced): mixed => Row::pick($row, $referenced), $foreign['columns']);
                if (\in_array(null, $where, true)) {
                    continue;
                }
                if ($foreign['join']) {
                    $plan->tables[Row::table($foreign['table'])] = true;
                    $plan->links[] = ['table' => $foreign['table'], 'where' => $where, 'rows' => self::keyed($rows->find($foreign['table'], $where))];
                } elseif (\in_array($foreign['onDelete'], ['CASCADE', 'SET NULL'], true)) {
                    foreach ($rows->find($foreign['table'], $where) as $child) {
                        $childKey = array_combine($relations->key($foreign['table']), array_map(static fn (string $c): mixed => Row::pick($child, $c), $relations->key($foreign['table'])));
                        'CASCADE' === $foreign['onDelete']
                            ? $this->watchDeleted($plan, $rows, $relations, $foreign['table'], $childKey)
                            : $this->watch($plan, $rows, $relations, $foreign['table'], $childKey);
                    }
                }
            }
            $this->watch($plan, $rows, $relations, $table, $key);
        }
    }

    /**
     * @param array<string, mixed> $ownerKey
     * @param iterable<object>     $columns
     */
    private function watchLinks(PendingFlush $plan, Rows $rows, Relations $relations, string $table, array $ownerKey, iterable $columns, EntityManagerInterface $em, object $owner, bool $exists = true): void
    {
        if (\in_array(Row::table($table), $this->ignored, true)) {
            return;
        }
        $where = [];
        $class = $em->getClassMetadata($owner::class);
        foreach ($columns as $column) {
            $where[$em->getConfiguration()->getQuoteStrategy()->getJoinColumnName($column, $class, $em->getConnection()->getDatabasePlatform())] = Row::pick($ownerKey, $column->referencedColumnName);
        }
        $plan->links[] = ['table' => $table, 'where' => $where, 'rows' => $exists ? self::keyed($rows->find($table, $where)) : []];
    }

    /** @param list<Change> $changes */
    private function write(RunningCall $call, array $changes): void
    {
        $changes = array_values(array_filter($changes, fn (Change $c): bool => !\in_array(Row::table($c->table), $this->ignored, true)));
        if ([] === $changes) {
            return;
        }
        $c = $this->store->connection();
        try {
            if (false === $c->fetchOne('SELECT 1 FROM '.ActionStore::ACTIONS.' WHERE id = ?', [$call->id])) {
                $this->insert($c, $call);
                $call->rows = 0; // first write, or the earlier ones were rolled back with their transaction
            }
        } catch (\Doctrine\DBAL\Exception\TableNotFoundException $e) {
            throw new \LogicException('Rewind: its tables do not exist. Create them with your migrations (php bin/console doctrine:migrations:diff, then migrate). Until then a tool call that changes the database is refused, because it could not be undone.', 0, $e);
        }
        foreach ($changes as $change) {
            $c->insert(ActionStore::CHANGES, [
                'action_id' => $call->id, 'seq' => ++$call->seq, 'flush_no' => $change->flush, 'operation' => $change->operation, 'table_name' => $change->table,
                'row_key' => Row::encode($change->key), 'row_before' => Row::encode($change->before), 'row_after' => Row::encode($change->after),
            ]);
        }
        $call->rows += \count($changes);
        $c->update(ActionStore::ACTIONS, ['changed_rows' => $call->rows], ['id' => $call->id]);
    }

    private function insert(Connection $c, RunningCall $call): void
    {
        $c->insert(ActionStore::ACTIONS, [
            'id' => $call->id, 'tool' => mb_substr($call->tool, 0, 190), 'run' => mb_substr($call->run, 0, 190), 'actor' => null === $call->actor ? null : mb_substr($call->actor, 0, 190),
            'arguments' => Row::encode(Values::store($call->arguments)), 'class' => $call->class, 'method' => $call->method, 'cannot_undo' => $call->cannotUndo,
            'compensable' => $call->compensable ? 1 : 0, 'untracked' => '[]', 'changed_rows' => 0, 'recorded_at' => $call->at,
        ]);
    }

    private function close(RunningCall $call, string $outcome, mixed $result): ?string
    {
        $c = $this->store->connection();
        $worthTelling = $call->seq > 0 || [] !== $call->untracked || ('ok' === $outcome && ($call->compensable || null !== $call->cannotUndo));
        if (!$worthTelling) {
            return null;
        }
        $exists = false !== $c->fetchOne('SELECT 1 FROM '.ActionStore::ACTIONS.' WHERE id = ?', [$call->id]);
        // a tool that failed did not do what its method takes back
        $end = ['outcome' => $outcome, 'untracked' => Row::encode(array_map('strval', array_keys($call->untracked))), 'compensable' => $call->compensable && 'ok' === $outcome ? 1 : 0];
        if (null !== $result) {
            $end['result'] = Row::encode(['value' => Values::store($result)]);
        }
        if (!$exists) {
            if ([] === $call->untracked && 'ok' !== $outcome) {
                return null; // everything was rolled back
            }
            $this->insert($c, $call);
        }
        $c->update(ActionStore::ACTIONS, $end, ['id' => $call->id]);

        return $call->id;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $columns
     *
     * @return array<string, mixed>
     */
    private static function key(array $row, array $columns): array
    {
        $key = [];
        foreach ($columns as $column) {
            $key[Row::name($row, $column)] = Row::pick($row, $column);
        }

        return $key;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, array<string, mixed>>
     */
    private static function keyed(array $rows): array
    {
        return array_combine(array_map(static fn (array $r): string => (string) Row::encode($r), $rows), $rows);
    }

    /**
     * @param list<Change> $changes
     *
     * @return list<Change>
     */
    private static function unique(array $changes): array
    {
        $seen = [];
        foreach ($changes as $change) {
            $seen[$change->table.Row::encode($change->key)] ??= $change;
        }

        return array_values($seen);
    }
}
