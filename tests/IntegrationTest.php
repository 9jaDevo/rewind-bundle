<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests;

use Acencyril\RewindBundle\ActionStore;
use Acencyril\RewindBundle\Attribute\UndoWith;
use Acencyril\RewindBundle\DependencyInjection\RewindPass;
use Acencyril\RewindBundle\Rewind;
use Acencyril\RewindBundle\Tests\App\Entity\Customer;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class IntegrationTest extends TestCase
{
    /** The whole loop: the model asks for a tool, then the user says "put it back" and the model undoes it. */
    public function testAnAgentUndoesWhenAskedTo(): void
    {
        $this->signIn('joe');
        $this->save($c = new Customer('Ada'));
        $answers = [
            new ToolCallResult([new ToolCall('1', 'rename_customer', ['id' => $c->id, 'name' => 'Bob'])]),
            'Done, the customer is now Bob.',
        ];
        $agent = $this->agent($answers);
        self::assertSame('Done, the customer is now Bob.', $agent->call(new MessageBag(Message::ofUser('Rename Ada to Bob')))->getContent());
        self::assertSame('Bob', $c->name);

        $list = $this->call('list_recent_changes', []);
        self::assertSame('rename_customer', $list[0]['tool']);
        $agent = $this->agent([new ToolCallResult([new ToolCall('2', 'undo_change', ['id' => $list[0]['id']])]), 'Ada is back.']);
        self::assertSame('Ada is back.', $agent->call(new MessageBag(Message::ofUser('No, put it back')))->getContent());
        self::assertSame('Ada', $c->name);
        self::assertCount(1, $this->store->latest(), 'an undo is not an action of its own');
    }

    public function testAnAgentUndoesOnlyWhatWasDoneForThisUser(): void
    {
        $this->signIn('joe');
        $this->save($c = new Customer('Ada'));
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']);
        $id = $this->lastId();
        $this->signIn('eve');
        self::assertSame('Nothing to undo.', $this->call('list_recent_changes', []));
        self::assertSame('There is no such change for this user.', $this->call('undo_change', ['id' => $id]));
        self::getContainer()->get('security.token_storage')->setToken(null);
        self::assertStringContainsString('Nobody is signed in', $this->call('list_recent_changes', []));
        self::assertSame('There is no such change for this user.', $this->call('undo_change', ['id' => $id]));
        self::assertSame('Bob', $c->name);
    }

    public function testAnMcpServer(): void
    {
        $this->save($c = new Customer('Ada'));
        $send = function (array $message, ?string $session = null): array {
            $this->client->request('POST', '/mcp', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', ...(null === $session ? [] : ['HTTP_MCP_SESSION_ID' => $session])], content: json_encode(['jsonrpc' => '2.0'] + $message));

            return [$this->client->getInternalResponse()->getContent(), $this->client->getResponse()->headers->get('Mcp-Session-Id')];
        };
        [, $session] = $send(['id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']]]);
        $send(['method' => 'notifications/initialized'], $session);
        [$body] = $send(['id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'mcp_rename_customer', 'arguments' => ['id' => $c->id, 'name' => 'Bob']]], $session);
        self::assertStringContainsString('Renamed.', $body);
        $action = $this->store->latest(1)[0] ?? null;
        self::assertSame('mcp_rename_customer', $action?->tool);
        self::assertSame(['id' => $c->id, 'name' => 'Bob'], $action->arguments);
        $this->rewind->undo($action->id);
        $this->em->clear();
        self::assertSame('Ada', $this->em->find(Customer::class, $c->id)->name);
    }

    public function testTheCommands(): void
    {
        $app = new Application(self::$kernel);
        $run = static function (string $name, array $input = []) use ($app): CommandTester {
            $t = new CommandTester($app->find($name));
            $t->execute($input);

            return $t;
        };
        self::assertStringContainsString('Nothing recorded yet', $run('rewind:list')->getDisplay());
        $this->save($c = new Customer('Ada'));
        $this->call('rename_customer', ['id' => $c->id, 'name' => 'Bob']);
        $id = $this->lastId();
        self::assertStringContainsString($id, $run('rewind:list')->getDisplay());
        self::assertSame($run('rewind:list')->getDisplay(), $run('rewind:list', ['--format' => 'table'])->getDisplay());
        self::assertSame(2, $run('rewind:list', ['--format' => 'xml'])->getStatusCode());
        self::assertStringContainsString('Ada', $run('rewind:list', ['id' => $id])->getDisplay());
        self::assertSame(2, $run('rewind:undo')->getStatusCode());
        self::assertStringContainsString('Nothing was changed', $run('rewind:undo', ['id' => $id, '--dry-run' => true])->getDisplay());
        self::assertSame('Bob', $c->name);
        self::assertSame(0, $run('rewind:undo', ['id' => $id])->getStatusCode());
        self::assertSame('Ada', $c->name);
        self::assertSame(1, $run('rewind:undo', ['id' => $id])->getStatusCode());
        self::assertSame(2, $run('rewind:purge', ['--days' => 'x'])->getStatusCode());
        self::assertStringContainsString('0 action(s)', $run('rewind:purge')->getDisplay());
    }

    public function testListCommandJsonKeepsHiddenValuesOut(): void
    {
        $app = new Application(self::$kernel);
        $run = static function (array $input = []) use ($app): CommandTester {
            $t = new CommandTester($app->find('rewind:list'));
            $t->execute(['--format' => 'json'] + $input);

            return $t;
        };
        $empty = $run();
        self::assertSame(0, $empty->getStatusCode());
        self::assertSame([], json_decode($empty->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));

        $this->signIn('joe');
        $this->save($c = new Customer('Ada'));
        $c->password = 'new-password-hash';
        $c->name = '<info>Bob</info>';
        $this->rewind->record('update_customer', fn () => $this->em->flush(), ['password' => 'clear-password', 'nested' => ['token' => 'clear-token'], 'name' => $c->name]);
        $id = $this->lastId();
        $action = $this->store->get($id);
        $list = $run(['--actor' => 'joe', '--run' => $action->run, '--limit' => '1']);
        self::assertSame(0, $list->getStatusCode());
        self::assertSame([[
            'id' => $id, 'at' => $action->at->format('Y-m-d H:i:s'), 'tool' => 'update_customer',
            'actor' => 'joe', 'run' => $action->run, 'rows' => 1, 'undo' => 'can be undone',
        ]], json_decode($list->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
        self::assertSame([], json_decode($run(['--actor' => 'eve'])->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));

        $detail = $run(['id' => $id]);
        self::assertSame(0, $detail->getStatusCode());
        $json = $detail->getDisplay();
        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame($id, $data['id']);
        self::assertSame('update_customer', $data['tool']);
        self::assertSame(['password' => '(hidden)', 'nested' => ['token' => '(hidden)'], 'name' => '<info>Bob</info>'], $data['arguments']);
        self::assertCount(1, $data['changes']);
        self::assertSame('update', $data['changes'][0]['operation']);
        self::assertContains(['column' => 'password', 'before' => '(hidden)', 'after' => '(hidden)'], $data['changes'][0]['rows']);
        self::assertStringNotContainsString('new-password-hash', $json);
        self::assertStringNotContainsString('clear-password', $json);
        self::assertStringNotContainsString('clear-token', $json);
        self::assertStringContainsString('<info>Bob</info>', $json);
        self::assertSame([], $data['notes']);
        self::assertSame(1, $run(['id' => 'invalid-id'])->getStatusCode());
    }

    public function testAWrongUndoWithFailsTheBuild(): void
    {
        $missing = new class {
            #[UndoWith('nope')]
            public function pay(int $amount): void
            {
            }
        };
        $asks = new class {
            #[UndoWith('unpay')]
            public function pay(int $amount): void
            {
            }

            public function unpay(int $amout): void
            {
            }
        };
        $object = new class {
            #[UndoWith('unpay')]
            public function pay(int $amount): \DateTime
            {
                return new \DateTime();
            }

            public function unpay(\DateTime $result): void
            {
            }
        };
        foreach ([[$missing, 'there is no such public method'], [$asks, 'asks for "$amout", which the tool does not take (amount, or $result)'], [$object, 'kept as plain data']] as [$tool, $message]) {
            $c = new ContainerBuilder();
            $c->register(Rewind::class, Rewind::class);
            $c->register('tool', $tool::class);
            try {
                (new RewindPass())->process($c);
                self::fail();
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testTheTablesAreInTheMigrations(): void
    {
        $schema = (new \Doctrine\ORM\Tools\SchemaTool($this->em))->getSchemaFromMetadata($this->em->getMetadataFactory()->getAllMetadata());
        self::assertTrue($schema->hasTable(ActionStore::ACTIONS));
        self::assertTrue($schema->hasTable(ActionStore::CHANGES));
    }

    /** @param list<mixed> $answers what the model says, in order */
    private function agent(array $answers): Agent
    {
        $platform = MockPlatformFactory::createPlatform(static function () use (&$answers) { return array_shift($answers); });

        return new Agent($platform, 'test', toolbox: self::getContainer()->get('ai.toolbox.shop'));
    }
}
