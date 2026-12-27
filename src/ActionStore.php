<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

/** The two tables: the tool calls, and the rows each one changed. In the same database as the data, so both are written in one transaction. */
final class ActionStore
{
    public const ACTIONS = 'rewind_action';
    public const CHANGES = 'rewind_change';

    /** @param \Closure(): Connection $connection */
    public function __construct(private readonly \Closure $connection)
    {
    }

    public function connection(): Connection
    {
        return ($this->connection)();
    }

    public static function addTo(Schema $schema): void
    {
        if ($schema->hasTable(self::ACTIONS)) {
            return;
        }
        $t = $schema->createTable(self::ACTIONS);
        $t->addColumn('id', Types::STRING, ['length' => 12]);
        $t->addColumn('tool', Types::STRING, ['length' => 190]);
        $t->addColumn('run', Types::STRING, ['length' => 190]);
        $t->addColumn('actor', Types::STRING, ['length' => 190, 'notnull' => false]);
        $t->addColumn('arguments', Types::TEXT);
        $t->addColumn('result', Types::TEXT, ['notnull' => false]);
        $t->addColumn('class', Types::STRING, ['length' => 255, 'notnull' => false]);
        $t->addColumn('method', Types::STRING, ['length' => 190, 'notnull' => false]);
        $t->addColumn('outcome', Types::STRING, ['length' => 16, 'notnull' => false]);
        $t->addColumn('cannot_undo', Types::TEXT, ['notnull' => false]);
        $t->addColumn('compensable', Types::SMALLINT, ['default' => 0]);
        $t->addColumn('untracked', Types::TEXT);
        $t->addColumn('changed_rows', Types::INTEGER, ['default' => 0]);
        $t->addColumn('recorded_at', Types::BIGINT);
        $t->addColumn('undone_at', Types::BIGINT, ['notnull' => false]);
        $t->addColumn('undone_by', Types::STRING, ['length' => 190, 'notnull' => false]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['recorded_at'], 'rewind_action_recorded_at');
        $t->addIndex(['run'], 'rewind_action_run');
        $t = $schema->createTable(self::CHANGES);
        $t->addColumn('action_id', Types::STRING, ['length' => 12]);
        $t->addColumn('seq', Types::INTEGER);
        $t->addColumn('flush_no', Types::INTEGER);
        $t->addColumn('operation', Types::STRING, ['length' => 8]);
        $t->addColumn('table_name', Types::STRING, ['length' => 190]);
        $t->addColumn('row_key', Types::TEXT);
        $t->addColumn('row_before', Types::TEXT, ['notnull' => false]);
        $t->addColumn('row_after', Types::TEXT, ['notnull' => false]);
        $t->setPrimaryKey(['action_id', 'seq']);
    }

    public function get(string $id): ?Action
    {
        $row = $this->connection()->fetchAssociative('SELECT * FROM '.self::ACTIONS.' WHERE id = ?', [$id]);
        if (false === $row) {
            return null;
        }
        $changes = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT * FROM '.self::CHANGES.' WHERE action_id = ? ORDER BY seq', [$id]) as $c) {
            $c = array_change_key_case($c);
            $changes[] = new Change((int) $c['flush_no'], (string) $c['operation'], (string) $c['table_name'], Row::decode($c['row_key']) ?? [], Row::decode($c['row_before']), Row::decode($c['row_after']));
        }

        return self::hydrate($row, $changes);
    }

    /** @return list<Action> newest first, without their changes */
    public function latest(int $limit = 50, ?string $run = null, ?string $actor = null, bool $undoneToo = true): array
    {
        $q = $this->connection()->createQueryBuilder()->select('*')->from(self::ACTIONS)->orderBy('recorded_at', 'DESC')->setMaxResults($limit);
        null !== $run && $q->andWhere('run = :run')->setParameter('run', $run);
        null !== $actor && $q->andWhere('actor = :actor')->setParameter('actor', $actor);
        $undoneToo || $q->andWhere('undone_at IS NULL');

        return array_map(static fn (array $row) => self::hydrate($row), $q->fetchAllAssociative());
    }

    /** Whether the claim was won: two people clicking at once undo once. */
    public function claimUndo(string $id, ?string $by): bool
    {
        return 1 === (int) $this->connection()->executeStatement('UPDATE '.self::ACTIONS.' SET undone_at = ?, undone_by = ? WHERE id = ? AND undone_at IS NULL', [self::now(), $by, $id]);
    }

    /** Forgets what is older. @return int the actions forgotten */
    public function purge(\DateTimeImmutable $before): int
    {
        $limit = ((int) $before->format('U')) * 1_000_000;

        return $this->connection()->transactional(static function (Connection $c) use ($limit): int {
            $c->executeStatement('DELETE FROM '.self::CHANGES.' WHERE action_id IN (SELECT id FROM '.self::ACTIONS.' WHERE recorded_at < ?)', [$limit]);

            return (int) $c->executeStatement('DELETE FROM '.self::ACTIONS.' WHERE recorded_at < ?', [$limit]);
        });
    }

    /** Microseconds since 1970: sorts the calls of one run, on every database. */
    public static function now(): int
    {
        return (int) (microtime(true) * 1_000_000);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<Change>         $changes
     */
    private static function hydrate(array $row, array $changes = []): Action
    {
        $row = array_change_key_case($row);
        $at = static fn (mixed $us): ?\DateTimeImmutable => null === $us ? null
            : \DateTimeImmutable::createFromFormat('U.u', \sprintf('%d.%06d', intdiv((int) $us, 1_000_000), (int) $us % 1_000_000))->setTimezone(new \DateTimeZone(date_default_timezone_get()));

        return new Action(
            (string) $row['id'], (string) $row['tool'], (string) $row['run'], $row['actor'],
            Row::decode($row['arguments']) ?? [], (Row::decode($row['result']) ?? [])['value'] ?? null,
            $row['class'], $row['method'], $row['outcome'], $row['cannot_undo'], (bool) $row['compensable'],
            Row::decode($row['untracked']) ?? [], (int) $row['changed_rows'], $at($row['recorded_at']), $at($row['undone_at']), $row['undone_by'], $changes,
        );
    }
}
