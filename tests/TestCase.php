<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests;

use Acencyril\RewindBundle\ActionStore;
use Acencyril\RewindBundle\Rewind;
use Acencyril\RewindBundle\Tests\App\ShopTools;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

abstract class TestCase extends WebTestCase
{
    protected KernelBrowser $client;
    protected EntityManagerInterface $em;
    protected Connection $db;
    protected Rewind $rewind;
    protected ActionStore $store;
    protected ShopTools $tools;

    protected function setUp(): void
    {
        $this->startClient();
    }

    /** @param array<string, mixed> $options */
    protected function startClient(array $options = []): void
    {
        $this->client = self::createClient($options);
        $this->client->disableReboot();
        $c = self::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->rewind = $c->get(Rewind::class);
        $this->store = $c->get(ActionStore::class);
        $this->tools = $c->get(ShopTools::class);
        str_starts_with(App\Kernel::url(), 'sqlite') && $this->db->executeStatement('PRAGMA foreign_keys = ON');
        $schema = new SchemaTool($this->em);
        $schema->dropDatabase();
        $schema->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    /** @param array<string, mixed> $arguments */
    protected function call(string $tool, array $arguments): mixed
    {
        $toolbox = self::getContainer()->get('ai.toolbox.shop');
        \assert($toolbox instanceof ToolboxInterface);

        return $toolbox->execute(new ToolCall('call-'.bin2hex(random_bytes(3)), $tool, $arguments))->getResult();
    }

    protected function signIn(string $name, string $role = 'ROLE_USER'): void
    {
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(new InMemoryUser($name, null, [$role]), 'main', [$role]));
    }

    protected function save(object ...$entities): void
    {
        array_map($this->em->persist(...), $entities);
        $this->em->flush();
    }

    /** @return array<string, list<array<string, mixed>>> every table of the application, as it is */
    protected function snapshot(): array
    {
        $all = [];
        foreach ($this->db->createSchemaManager()->listTableNames() as $table) {
            if (str_starts_with(trim($table, '"'), 'rewind_')) {
                continue;
            }
            $rows = array_map(static fn (array $r): string => json_encode(\Acencyril\RewindBundle\Row::read($r)), $this->db->fetchAllAssociative('SELECT * FROM '.$table));
            sort($rows);
            $all[$table] = $rows;
        }
        ksort($all);

        return $all;
    }

    protected function lastId(): string
    {
        return $this->store->latest(1)[0]->id;
    }
}
