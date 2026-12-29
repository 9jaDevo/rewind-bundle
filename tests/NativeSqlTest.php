<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests;

use Acencyril\RewindBundle\Tests\App\Entity\Customer;
use Acencyril\RewindBundle\Tests\App\Entity\Line;
use Acencyril\RewindBundle\Tests\App\Entity\Purchase;
use Acencyril\RewindBundle\Tests\App\Entity\Tag;
use Acencyril\RewindBundle\UndoRefused;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PHPUnit\Framework\Attributes\DataProvider;

/** Plain SQL and DQL, without an entity: recorded when the query is understood, mentioned otherwise. */
final class NativeSqlTest extends TestCase
{
    private Customer $ada;
    private Customer $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ada = new Customer('Ada');
        $this->bob = new Customer('Bob');
        $this->bob->tags->add($vip = new Tag('vip'));
        $this->save($vip, new Tag('new'), $this->ada, $this->bob, $one = new Purchase($this->ada, 10), new Purchase($this->ada, 20), new Purchase($this->bob, 30), $line = new Line($one, 1, 'pen'));
        $line->tag = $vip;
        $this->em->flush();
    }

    /** @return iterable<string, array{string, array<mixed>, int}> */
    public static function followed(): iterable
    {
        yield 'update' => ['UPDATE Purchase SET status = ? WHERE amount > ?', ['sent', 15], 2];
        yield 'update, named parameters' => ['UPDATE Purchase SET status = :s WHERE amount > :min AND status = :old', ['s' => 'sent', 'min' => 15, 'old' => 'paid'], 2];
        yield 'update, everything' => ['UPDATE Purchase SET amount = amount + 1', [], 3];
        yield 'update, a subquery and a string with traps' => ["UPDATE Purchase SET status = 'it''s, WHERE ? :x' WHERE customer_id IN (SELECT c.id FROM Customer c WHERE c.email IS NULL AND c.id = ?);", [1], 2];
        yield 'update, only one row really changes' => ["UPDATE Purchase SET amount = 20 WHERE amount IN (10, 20)", [], 1];
        yield 'delete, with what the database removes by itself' => ['DELETE FROM Customer WHERE id = ?', [1], 4];
        yield 'delete, everything' => ['DELETE FROM Line', [], 1];
        yield 'delete, a row others were detached from' => ["DELETE FROM Line WHERE purchase_id = 1 AND number = 1", [], 1];
        yield 'insert, the database makes the key' => ["INSERT INTO Purchase (customer_id, version, status, amount) VALUES (?, 1, 'paid', ?)", [2, 40], 1];
        yield 'insert, the key is given' => ['INSERT INTO Tag (code) VALUES (?), (\'b\')', ['a'], 2];
        yield 'insert, a key of two columns' => ["INSERT INTO Line (number, label, purchase_id) VALUES (?, 'ink', ?)", [2, 1], 1];
        yield 'links: added' => ['INSERT INTO customer_tag (customer_id, tag_code) VALUES (?, ?)', [1, 'new'], 1];
        yield 'links: removed' => ['DELETE FROM customer_tag WHERE customer_id = ?', [2], 1];
    }

    /** @param array<mixed> $parameters */
    #[DataProvider('followed')]
    public function testItIsRecordedAndUndone(string $sql, array $parameters, int $rows): void
    {
        $before = $this->snapshot();
        $this->rewind->record('sql', fn () => $this->db->executeStatement($sql, $parameters));
        $done = $this->snapshot();
        self::assertNotSame($before, $done);
        $action = $this->store->latest(1)[0];
        self::assertSame([[], $rows], [$action->untracked, $action->rows]);
        self::assertFalse($this->db->isTransactionActive());

        $this->rewind->undo($action->id, dryRun: true);
        self::assertSame($done, $this->snapshot());
        $this->rewind->undo($action->id);
        self::assertSame($this->withoutVersions($before), $this->withoutVersions($this->snapshot()));
    }

    /** @return iterable<string, array{string}> */
    public static function notFollowed(): iterable
    {
        yield 'random' => ['UPDATE Purchase SET amount = 1 WHERE amount > 0 AND 2 > RANDOM() * 0'];
        yield 'the key changes' => ['UPDATE Purchase SET id = id + 100 WHERE amount > 10'];
        yield 'insert from a select' => ["INSERT INTO Purchase (customer_id, version, status, amount) SELECT customer_id, 1, 'copy', amount FROM Purchase"];
        yield 'several rows, keys made by the database' => ["INSERT INTO Purchase (customer_id, version, status, amount) VALUES (1, 1, 'a', 1), (1, 1, 'b', 2)"];
        yield 'a comment' => ['UPDATE Purchase /* all */ SET amount = 1'];
    }

    #[DataProvider('notFollowed')]
    public function testWhatIsNotUnderstoodRunsAndIsSaid(string $sql): void
    {
        if ($this->db->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $sql = str_replace('RANDOM', 'RAND', $sql);
        }
        self::assertGreaterThan(0, $this->rewind->record('sql', fn () => $this->db->executeStatement($sql)));
        self::assertSame(['purchase'], $this->store->latest(1)[0]->untracked);
        self::assertFalse($this->store->latest(1)[0]->isUndoable());
    }

    public function testDqlAndTheQueryBuilder(): void
    {
        $before = $this->snapshot();
        $this->rewind->record('dql', function (): void {
            $this->em->createQuery('UPDATE '.Customer::class.' c SET c.name = :n, c.rank = c.rank + 1 WHERE c.name = :o')->execute(['n' => 'Eve', 'o' => 'Ada']);
            $this->em->createQuery('DELETE FROM '.Line::class.' l WHERE l.number = 1')->execute();
            $this->db->createQueryBuilder()->update('Purchase')->set('amount', '?')->where('amount = ?')->setParameters([5, 10])->executeStatement();
            $this->db->update('Purchase', ['status' => 'late'], ['amount' => 30]);
            $this->db->delete('customer_tag', ['tag_code' => 'vip']);
        });
        self::assertSame([[], 5], [$this->store->latest(1)[0]->untracked, $this->store->latest(1)[0]->rows]);
        $this->rewind->undo($this->lastId());
        self::assertSame($this->withoutVersions($before), $this->withoutVersions($this->snapshot()));
        self::assertSame('Ada', $this->ada->name);
    }

    public function testLaterWorkIsNotOverwritten(): void
    {
        $this->rewind->record('sql', fn () => $this->db->executeStatement("UPDATE Purchase SET status = 'sent'"));
        $this->db->executeStatement("UPDATE Purchase SET status = 'lost' WHERE amount = 20");
        $done = $this->snapshot();
        try {
            $this->rewind->undo($this->lastId());
            self::fail();
        } catch (UndoRefused $e) {
            self::assertCount(1, $e->conflicts);
        }
        self::assertSame($done, $this->snapshot());
    }

    public function testTheSameRowTwiceAndTheEntityInBetween(): void
    {
        $before = $this->snapshot();
        $this->rewind->record('mix', function (): void {
            $this->db->executeStatement('UPDATE Customer SET email = ? WHERE id = 1', ['one']);
            $this->em->refresh($this->ada);
            $this->ada->email = 'two';
            $this->em->flush();
            $this->db->executeStatement('UPDATE Customer SET email = ? WHERE id = 1', ['three']);
            $this->db->executeStatement('DELETE FROM Customer WHERE id = 1');
        });
        $this->rewind->undo($this->lastId());
        self::assertSame($this->withoutVersions($before), $this->withoutVersions($this->snapshot()));
    }

    /** The id read after an INSERT is the application's, not one of the rows Rewind wrote after it. */
    public function testTheLastInsertIdIsKept(): void
    {
        $this->rewind->record('sql', function (): void {
            $this->db->insert('Purchase', ['customer_id' => 1, 'version' => 1, 'status' => 'paid', 'amount' => 77]);
            self::assertSame(4, (int) $this->db->lastInsertId());
            $this->db->insert('Purchase', ['customer_id' => 1, 'version' => 1, 'status' => 'paid', 'amount' => 78]);
            self::assertSame(5, (int) $this->db->lastInsertId());
        });
        self::assertSame(2, $this->store->latest(1)[0]->rows);
    }

    public function testInsideATransactionOfTheApplication(): void
    {
        $before = $this->snapshot();
        try {
            $this->rewind->record('rolled back', fn () => $this->db->transactional(function (): void {
                $this->db->executeStatement('UPDATE Purchase SET amount = 0');
                throw new \RuntimeException('no');
            }));
        } catch (\RuntimeException) {
        }
        self::assertSame([$before, []], [$this->snapshot(), $this->store->latest()]);

        $this->rewind->record('kept', fn () => $this->db->transactional(fn () => $this->db->executeStatement('UPDATE Purchase SET amount = 0')));
        $this->rewind->undo($this->lastId());
        self::assertSame($this->withoutVersions($before), $this->withoutVersions($this->snapshot()));
    }

    public function testATransactionOpenedInPlainSqlIsLeftAlone(): void
    {
        $this->rewind->record('sql', function (): void {
            $this->db->executeStatement('BEGIN');
            $this->db->executeStatement('UPDATE Purchase SET amount = 0');
            $this->db->executeStatement('ROLLBACK');
            $this->db->executeStatement('UPDATE Purchase SET amount = 1 WHERE amount = 10');
        });
        self::assertSame([['purchase'], 1], [$this->store->latest(1)[0]->untracked, $this->store->latest(1)[0]->rows]);
        self::assertSame(51, (int) $this->db->fetchOne('SELECT SUM(amount) FROM Purchase'));
    }

    public function testAQueryThatFailsChangesNothing(): void
    {
        $before = $this->snapshot();
        try {
            $this->rewind->record('sql', fn () => $this->db->executeStatement('UPDATE Purchase SET status = NULL'));
            self::fail();
        } catch (\Doctrine\DBAL\Exception\NotNullConstraintViolationException) {
        }
        self::assertSame([$before, false, []], [$this->snapshot(), $this->db->isTransactionActive(), $this->store->latest()]);
    }

    public function testTooManyRowsAreMentioned(): void
    {
        for ($i = 0; $i < 1001; ++$i) {
            $this->em->persist(new Tag('t'.$i));
        }
        $this->em->flush();
        self::assertSame(1001, $this->rewind->record('sql', fn () => $this->db->executeStatement("DELETE FROM Tag WHERE code LIKE 't%'")));
        self::assertSame([['tag'], 0], [$this->store->latest(1)[0]->untracked, $this->store->latest(1)[0]->rows]);
    }

    /** A row another table's trigger adds must not be taken for the one the query added. */
    public function testATriggerDoesNotMisleadIt(): void
    {
        $p = $this->db->getDatabasePlatform();
        if ($p instanceof PostgreSQLPlatform) {
            $this->db->executeStatement("CREATE OR REPLACE FUNCTION rw_t() RETURNS trigger AS 'BEGIN INSERT INTO Customer (fullname, active, \"order\", credit, settings, password) VALUES (''T'', true, 0, 0, ''[]'', ''x''); RETURN NEW; END' LANGUAGE plpgsql");
            $this->db->executeStatement('CREATE TRIGGER rw_tr AFTER INSERT ON Purchase FOR EACH ROW EXECUTE FUNCTION rw_t()');
        } else {
            $q = $p instanceof AbstractMySQLPlatform ? '`order`' : '"order"';
            $this->db->executeStatement("CREATE TRIGGER rw_tr AFTER INSERT ON Purchase FOR EACH ROW BEGIN INSERT INTO Customer (fullName, active, $q, credit, settings, password) VALUES ('T', 1, 0, 0, '[]', 'x'); END");
        }
        $this->rewind->record('sql', fn () => $this->db->insert('Purchase', ['customer_id' => 2, 'version' => 1, 'status' => 'paid', 'amount' => 99]));
        $change = $this->store->get($this->lastId())->changes[0];
        self::assertSame(['purchase', 99], [strtolower($change->table), (int) $change->after['amount']]);
        $this->db->executeStatement('DROP TRIGGER rw_tr'.($p instanceof PostgreSQLPlatform ? ' ON Purchase' : ''));
    }

    /**
     * An undo raises an entity's version, it never puts it back.
     *
     * @param array<string, list<array<string, mixed>>> $all
     *
     * @return array<string, mixed>
     */
    private function withoutVersions(array $all): array
    {
        return array_map(static fn (array $rows): array => array_map(static fn (string $r): string => (string) preg_replace('/"version":\d+/', '"version":0', $r), $rows), $all);
    }
}
