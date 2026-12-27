<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests;

use Acencyril\RewindBundle\Tests\App\Entity\Contract;
use Acencyril\RewindBundle\Tests\App\Entity\Customer;
use Acencyril\RewindBundle\Tests\App\Entity\Line;
use Acencyril\RewindBundle\Tests\App\Entity\Purchase;
use Acencyril\RewindBundle\Tests\App\Entity\Tag;
use Acencyril\RewindBundle\UndoRefused;

/** What an agent did is put back exactly, whatever the shape of the data. */
final class UndoTest extends TestCase
{
    public function testARenameIsPutBack(): void
    {
        $this->save($c = new Customer('Ada'));
        $before = $this->snapshot();

        self::assertSame('Renamed.', $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']));
        self::assertNotSame($before, $this->snapshot());
        $report = $this->rewind->undo($this->lastId());

        self::assertSame($before, $this->snapshot());
        self::assertSame(1, $report->rows);
        self::assertSame('Ada', $c->name, 'the entity already loaded is up to date');
        self::assertTrue($this->store->latest(1)[0]->isUndone());
    }

    public function testADeletedCustomerComesBackWithEverythingTheDatabaseRemovedWithIt(): void
    {
        $c = new Customer('Ada');
        [$c->photo, $c->credit, $c->settings, $c->rank, $c->active] = ["\xff\x00\x01", '12.50', ['a' => [1, 2.0]], 3, false];
        $c->tags->add($vip = new Tag('vip'));
        $this->save($vip, $c, $p1 = new Purchase($c, 10), $p2 = new Purchase($c, 20), $line = new Line($p1, 1, 'Book'), $other = new Customer('Bob'), new Purchase($other, 5));
        $line->tag = $vip;
        $this->em->flush();
        $this->em->clear();
        $before = $this->snapshot();

        $this->call('delete_customer', ['id' => $c->id]);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM Purchase'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM Line'));

        $report = $this->rewind->undo($this->lastId());
        self::assertSame($before, $this->snapshot());
        self::assertSame(5, $report->rows, 'the customer, its two orders, one line, one tag');
    }

    public function testWhatWasOnlyDetachedIsAttachedAgain(): void
    {
        $this->save($tag = new Tag('vip'), $c = new Customer('Ada'), $p = new Purchase($c, 1), $line = new Line($p, 1, 'Book'));
        $line->tag = $tag;
        $c->tags->add($tag);
        $this->em->flush();
        $before = $this->snapshot();
        $this->rewind->record('remove tag', function () use ($tag): void {
            $this->em->remove($tag);
            $this->em->flush();
        });
        self::assertNull($this->db->fetchOne('SELECT tag_code FROM Line'));

        $this->rewind->undo($this->lastId());
        self::assertSame($before, $this->snapshot());
    }

    public function testWhatWasCreatedIsRemovedChildrenFirst(): void
    {
        $this->save($tag = new Tag('old'));
        $before = $this->snapshot();
        $this->rewind->record('import', function () use ($tag): void {
            $c = new Customer('Ada');
            $c->tags->add($tag);
            $c->tags->add($new = new Tag('new'));
            $p = new Purchase($c, 5);
            $this->save($new, $c, $p, new Line($p, 1, 'x'), new Line($p, 2, 'y'));
        });
        self::assertSame(8 - 1, $this->store->latest(1)[0]->rows);

        $this->rewind->undo($this->lastId());
        self::assertSame($before, $this->snapshot());
    }

    public function testSeveralFlushesOfOneCallAreUndoneBackwards(): void
    {
        $this->save($c = new Customer('Ada'), $a = new Tag('a'), $b = new Tag('b'));
        $c->tags->add($a);
        $this->em->flush();
        $before = $this->snapshot();
        $this->rewind->record('many', function () use ($c, $a, $b): void {
            $c->name = 'one';
            $c->tags->removeElement($a);
            $c->tags->add($b);
            $this->em->flush();
            $c->name = 'two';
            $this->em->persist($p = new Purchase($c, 1));
            $this->em->flush();
            $p->amount = 2;
            $this->em->flush();
            $this->em->remove($p);
            $this->em->flush();
        });

        $this->rewind->undo($this->lastId());
        self::assertSame($before, $this->snapshot());
    }

    public function testInheritanceAndBinaryKeys(): void
    {
        $contract = new Contract('Lease');
        $contract->party = 'Bob';
        $this->save($contract);
        $before = $this->snapshot();

        $this->rewind->record('edit', function () use ($contract): void {
            [$contract->title, $contract->party] = ['Sale', 'Eve'];
            $this->em->flush();
        });
        $edit = $this->lastId();
        $this->rewind->undo($edit);
        self::assertSame($before, $this->snapshot());

        $this->rewind->record('delete', function () use ($contract): void {
            $this->em->remove($contract);
            $this->em->flush();
        });
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM Document'));
        $this->rewind->undo($this->lastId());
        self::assertSame($before, $this->snapshot());

        $this->rewind->record('create', fn () => $this->save(new Contract('New')));
        $this->rewind->undo($this->lastId());
        self::assertSame($before, $this->snapshot());
    }

    public function testAWholeRunIsUndoneFromTheLastCallToTheFirst(): void
    {
        $this->save($c = new Customer('Ada'), $p = new Purchase($c, 30));
        $before = $this->snapshot();
        self::getContainer()->get(\Acencyril\RewindBundle\Recorder::class)->useRun('conversation-1');
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']);
        $first = $this->lastId();
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Eve']);
        $this->call('refund', ['purchase' => $p->id, 'amount' => 30]);

        $report = $this->rewind->undoRun('conversation-1', dryRun: true);
        self::assertCount(3, $report->actions);
        self::assertSame(['refund 30'], $this->tools->bank, 'a dry run touches nothing outside either');
        self::assertFalse($this->store->get($first)?->isUndone());

        $this->rewind->undoRun('conversation-1');
        $after = $this->snapshot();
        self::assertSame(['refund 30', 'cancel R-'.$p->id.' 30'], $this->tools->bank);
        // the order's version went up, never back
        self::assertSame(3, (int) $this->db->fetchOne('SELECT version FROM Purchase'));
        $this->db->executeStatement('UPDATE Purchase SET version = 1');
        self::assertNotSame($before, $after);
        self::assertSame($before, $this->snapshot());

        $this->expectException(UndoRefused::class);
        $this->expectExceptionMessage('Nothing to undo');
        $this->rewind->undoRun('conversation-1');
    }

    public function testADryRunChangesNothing(): void
    {
        $this->save($c = new Customer('Ada'));
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']);
        $before = $this->snapshot();
        self::assertSame(1, $this->rewind->undo($this->lastId(), dryRun: true)->rows);
        self::assertSame($before, $this->snapshot());
        self::assertFalse($this->store->latest(1)[0]->isUndone());
    }
}
