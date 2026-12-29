<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests;

use Acencyril\RewindBundle\ActionStore;
use Acencyril\RewindBundle\Tests\App\Entity\Customer;
use Acencyril\RewindBundle\Tests\App\Entity\Purchase;

/** What is recorded, what is not, and what is said about it. */
final class RecordTest extends TestCase
{
    public function testOnlyWhatAToolDoes(): void
    {
        $this->save($c = new Customer('Ada'));
        $c->name = 'by hand';
        $this->em->flush();
        $this->call('read_customer', ['id' => $c->id]);
        self::assertSame([], $this->store->latest());
    }

    public function testWhoWhatAndWhen(): void
    {
        $this->signIn('joe');
        $this->save($c = new Customer('Ada'));
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']);
        $a = $this->store->get($this->lastId());
        self::assertSame(['rename_customer', 'joe', ['id' => $c->id, 'name' => 'Bob'], 'Renamed.', 'ok', 1], [$a->tool, $a->actor, $a->arguments, $a->result, $a->outcome, $a->rows]);
        self::assertSame(['fullName'], array_map(static fn ($n) => 'fullname' === $n ? 'fullName' : $n, $a->changes[0]->columns()));
        self::assertLessThan(5, abs(time() - $a->at->getTimestamp()));
    }

    public function testAToolThatFailsHalfWayCanStillBeUndone(): void
    {
        $this->save($c = new Customer('Ada'));
        self::assertStringContainsString('error', $this->call('broken', ['id' => $c->id]), 'what the model reads');
        self::assertSame('error', $this->store->latest(1)[0]->outcome);
        $this->rewind->undo($this->lastId());
        $this->em->refresh($c);
        self::assertSame(0, $c->rank);
    }

    public function testATransactionRolledBackLeavesNoTrace(): void
    {
        $this->save($c = new Customer('Ada'));
        try {
            $this->rewind->record('import', fn () => $this->em->wrapInTransaction(function () use ($c): void {
                $c->name = 'Bob';
                $this->em->flush();
                throw new \RuntimeException('no');
            }));
        } catch (\RuntimeException) {
        }
        self::assertSame([], $this->store->latest());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.ActionStore::CHANGES));
    }

    public function testInsideATransactionOfTheApplication(): void
    {
        $this->save($c = new Customer('Ada'));
        $before = $this->snapshot();
        $this->rewind->record('import', fn () => $this->em->wrapInTransaction(function () use ($c): void {
            $c->name = 'Bob';
            $this->em->flush();
            $this->em->persist(new Customer('Eve'));
        }));
        self::assertSame(2, $this->store->latest(1)[0]->rows);
        $this->rewind->undo($this->lastId());
        self::assertSame($before, $this->snapshot());
    }

    public function testAQueryItDoesNotFollowIsSaidNotToBeRecorded(): void
    {
        $this->save($c = new Customer('Ada'));
        $this->rewind->record('sql', function () use ($c): void {
            $this->db->getNativeConnection();
            self::getContainer()->get('doctrine.dbal.other_connection')->executeStatement('CREATE TABLE log (a int)');
            self::getContainer()->get('doctrine.dbal.other_connection')->executeStatement('INSERT INTO log VALUES (1)');
            $c->name = 'Bob';
            $this->em->flush();
        });
        $a = $this->store->latest(1)[0];
        self::assertSame(['the database, through its driver directly', 'log (other)'], $a->untracked);
        self::assertStringContainsString('It also wrote to the database, through its driver directly, log (other)', $this->rewind->undo($a->id)->notes[0]);

        $this->rewind->record('sql only', fn () => self::getContainer()->get('doctrine.dbal.other_connection')->executeStatement('INSERT INTO log VALUES (2)'));
        self::assertFalse($this->store->latest(1)[0]->isUndoable());
    }

    public function testWhatCannotBeUndoneIsSaid(): void
    {
        $this->save($c = new Customer('Ada'));
        $this->call('send_email', ['id' => $c->id]);
        self::assertSame(['The email has left.'], $this->rewind->undo($this->lastId())->notes);
        self::assertSame([], $c->settings);
    }

    public function testParallelCallsDoNotMix(): void
    {
        $this->save($a = new Customer('Ada'), $b = new Customer('Bob'));
        $work = fn (Customer $c, string $name) => new \Fiber(fn () => $this->rewind->record($name, function () use ($c, $name): void {
            \Fiber::suspend();
            $c->name = $name;
            $this->em->flush();
        }));
        $one = $work($a, 'one');
        $two = $work($b, 'two');
        $one->start();
        $two->start();
        $one->resume();
        $two->resume();
        $actions = $this->store->latest();
        self::assertCount(2, $actions);
        foreach ($actions as $action) {
            self::assertSame($action->tool, array_values(array_intersect_key($this->store->get($action->id)->changes[0]->after, array_flip($this->store->get($action->id)->changes[0]->columns())))[0]);
        }
    }

    /** An agent whose tool calls another agent: each call has its own undo. */
    public function testACallInsideACall(): void
    {
        $this->save($c = new Customer('Ada'));
        $this->rewind->record('ask the other agent', function () use ($c): void {
            $c->email = 'outer@example.com';
            $this->em->flush();
            $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']);
            $c->rank = 5;
            $this->em->flush();
        });
        $rows = array_column(array_map(static fn ($a) => [$a->tool, $a->rows], $this->store->latest()), 1, 0);
        self::assertSame(['rename_customer' => 1, 'ask the other agent' => 2], $rows);
        $this->rewind->undoRun($this->store->latest(1)[0]->run);
        self::assertSame(['Ada', null, 0], [$c->name, $c->email, $c->rank]);
    }

    public function testNeverAChangeWithoutItsUndo(): void
    {
        $this->save($c = new Customer('Ada'));
        $this->db->executeStatement('DROP TABLE '.ActionStore::CHANGES);
        $this->db->executeStatement('DROP TABLE '.ActionStore::ACTIONS);
        try {
            $this->rewind->record('rename', function () use ($c): void {
                $c->name = 'Bob';
                $this->em->flush();
            });
            self::fail();
        } catch (\Throwable $e) {
            self::assertStringContainsString('its tables do not exist', $e->getMessage());
        }
        self::assertSame('Ada', $this->db->fetchOne(str_starts_with(App\Kernel::url(), 'sqlite') ? 'SELECT fullName FROM Customer' : 'SELECT fullname FROM Customer'));
    }

    public function testOldActionsAreForgotten(): void
    {
        $this->save($c = new Customer('Ada'), new Purchase($c, 1));
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']);
        self::assertSame(0, $this->store->purge(new \DateTimeImmutable('-1 day')));
        self::assertSame(1, $this->store->purge(new \DateTimeImmutable('+1 minute')));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.ActionStore::CHANGES));
    }
}
