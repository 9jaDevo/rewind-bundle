<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests;

use Acencyril\RewindBundle\Tests\App\Entity\Customer;
use Acencyril\RewindBundle\Tests\App\Entity\Purchase;
use Acencyril\RewindBundle\Tests\App\Entity\Tag;
use Acencyril\RewindBundle\UndoRefused;

/** Nobody's later work is overwritten, and a refusal leaves everything as it was. */
final class RefusalTest extends TestCase
{
    private function refused(string $id, string $message): void
    {
        $before = $this->snapshot();
        try {
            $this->rewind->undo($id);
            self::fail('It should have been refused.');
        } catch (UndoRefused $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testTheSameColumnChangedSince(): void
    {
        $this->save($c = new Customer('Ada'));
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']);
        $c->name = 'Fixed by hand';
        $this->em->flush();
        $this->refused($this->lastId(), 'has been changed since (full');
        self::assertFalse($this->store->latest(1)[0]->isUndone(), 'it can be tried again');
    }

    public function testAnotherColumnChangedSinceIsKept(): void
    {
        $this->save($c = new Customer('Ada'));
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']);
        $c->email = 'ada@example.com';
        $this->em->flush();
        $this->rewind->undo($this->lastId());
        self::assertSame(['Ada', 'ada@example.com'], [$c->name, $c->email]);
    }

    public function testTheDateOfTheLastSaveIsNotAConflict(): void
    {
        $this->save($c = new Customer('Ada'));
        $this->rewind->record('rename', function () use ($c): void {
            [$c->name, $c->updatedAt] = ['Bob', 'monday'];
            $this->em->flush();
        });
        [$c->email, $c->updatedAt] = ['ada@example.com', 'tuesday'];
        $this->em->flush();
        $this->rewind->undo($this->lastId());
        self::assertSame(['Ada', 'ada@example.com', 'tuesday'], [$c->name, $c->email, $c->updatedAt]);
    }

    public function testARowDeletedOrTakenSince(): void
    {
        $this->save($c = new Customer('Ada'), $t = new Tag('x'));
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']);
        $rename = $this->lastId();
        $this->rewind->record('remove', function () use ($t): void {
            $this->em->remove($t);
            $this->em->flush();
        });
        $remove = $this->lastId();
        $this->em->remove($c);
        $this->save(new Tag('x'));
        $this->refused($rename, 'has been deleted since');
        $this->refused($remove, 'exists again');
    }

    public function testACreatedRowThatSomeoneUsesNow(): void
    {
        $this->rewind->record('create', fn () => $this->save(new Customer('Ada')));
        $id = $this->lastId();
        $c = $this->em->getRepository(Customer::class)->findOneBy([]);
        // the database would silently delete this order with the customer
        $this->save($p = new Purchase($c, 10));
        $this->refused($id, 'is now used by Purchase');
        $this->em->remove($p);
        $this->em->flush();
        $c->email = 'new@example.com';
        $this->em->flush();
        $this->refused($id, 'has been changed since (email)');
        $c->email = null;
        $this->em->flush();
        $this->rewind->undo($id);
        self::assertSame(0, $this->em->getRepository(Customer::class)->count());
    }

    public function testTwiceIsRefused(): void
    {
        $this->save($c = new Customer('Ada'));
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']);
        $this->signIn('boss', 'ROLE_ADMIN');
        $this->rewind->undo($id = $this->lastId());
        $this->refused($id, 'by boss');
        $this->refused('ffffffffffff', 'No action');
    }

    public function testTheOutsideWorldRefuses(): void
    {
        $this->save($c = new Customer('Ada'), $p = new Purchase($c, 30));
        $this->call('refund', ['purchase' => $p->id, 'amount' => 30]);
        $this->tools->bankIsDown = true;
        $this->refused($id = $this->lastId(), 'bank unreachable');
        $this->tools->bankIsDown = false;
        $this->rewind->undo($id);
        self::assertSame(['refund 30', 'cancel R-'.$p->id.' 30'], $this->tools->bank);
        self::assertSame('paid', $this->db->fetchOne('SELECT status FROM Purchase'));
    }
}
