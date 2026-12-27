<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests;

use Acencyril\RewindBundle\Tests\App\Entity\Customer;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class PageTest extends TestCase
{
    public function testOnlyTheRoleSeesIt(): void
    {
        $this->client->request('GET', '/admin/ai/undo');
        self::assertResponseStatusCodeSame(403);
        $this->client->loginUser(new InMemoryUser('joe', 'x', ['ROLE_USER']), 'main');
        $this->client->request('GET', '/admin/ai/undo');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/ai/undo/aaaaaaaaaaaa');
        self::assertResponseStatusCodeSame(403);
    }

    public function testUndoFromThePage(): void
    {
        $this->save($c = new Customer('<b>Ada</b>'));
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']);
        $c->password = 'new-hash';
        $this->rewind->record('password', fn () => $this->em->flush(), ['password' => 'clear']);
        $this->client->loginUser(new InMemoryUser('boss', 'x', ['ROLE_ADMIN']), 'main');
        $crawler = $this->client->request('GET', '/admin/ai/undo');
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('&lt;b&gt;Ada&lt;/b&gt;', $html);
        self::assertStringNotContainsString('new-hash', $html);
        self::assertStringNotContainsString('clear', $html);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->client->submit($crawler->filter('article')->eq(1)->selectButton('Undo')->form());
        self::assertResponseStatusCodeSame(303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.msg.done', 'Undone: 1 row(s)');
        self::assertStringContainsString('by boss', $crawler->filter('article.undone')->text());

        // refused, and said
        $this->db->executeStatement("UPDATE Customer SET password = 'by hand'");
        $this->client->submit($crawler->selectButton('Undo')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.msg.refused', 'has been changed since (password)');
    }

    public function testAWholeRun(): void
    {
        $this->save($c = new Customer('Ada'));
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']);
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Eve']);
        $run = $this->store->latest(1)[0]->run;
        $this->client->loginUser(new InMemoryUser('boss', 'x', ['ROLE_ADMIN']), 'main');
        $crawler = $this->client->request('GET', '/admin/ai/undo?run='.$run);
        $this->client->submit($crawler->selectButton('Undo the whole run')->form());
        self::assertSame(2, $this->client->followRedirect()->filter('article.undone')->count());
        $this->em->clear();
        self::assertSame('Ada', $this->em->find(Customer::class, $c->id)->name);
    }

    public function testNoTokenNoUndo(): void
    {
        $this->save($c = new Customer('Ada'));
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']);
        $this->client->loginUser(new InMemoryUser('boss', 'x', ['ROLE_ADMIN']), 'main');
        $this->client->request('POST', '/admin/ai/undo/'.$this->lastId());
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->store->latest(1)[0]->isUndone());
    }
}
