<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle;

use Acencyril\RewindBundle\Command\ListCommand;
use Acencyril\RewindBundle\Command\PurgeCommand;
use Acencyril\RewindBundle\Command\UndoCommand;
use Acencyril\RewindBundle\Controller\RewindController;
use Acencyril\RewindBundle\DependencyInjection\RewindPass;
use Acencyril\RewindBundle\Doctrine\Middleware\SeeWrites;
use Acencyril\RewindBundle\Doctrine\RecordFlushes;
use Acencyril\RewindBundle\Integration\AgentToolCalls;
use Acencyril\RewindBundle\Integration\UndoTools;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\ToolEvents;
use Symfony\AI\Agent\Toolbox\Event\ToolCallArgumentsResolved;
use Symfony\AI\Agent\Toolbox\Event\ToolCallFailed;
use Symfony\AI\Agent\Toolbox\Event\ToolCallSucceeded;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_locator;

final class RewindBundle extends AbstractBundle
{
    protected string $extensionAlias = 'rewind';

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('entity_manager')->defaultValue('default')->info('The entity manager whose changes are recorded')->end()
                ->scalarNode('connection')->defaultValue('default')->info('Its connection')->end()
                ->scalarNode('role')->defaultValue('ROLE_ADMIN')->info('Who may see the page and undo')->end()
                ->booleanNode('agent_tools')->defaultFalse()->info('Gives the agents two tools: list what was done for the signed-in user, and undo it when they ask')->end()
                ->integerNode('keep_days')->defaultValue(30)->min(1)->info('What rewind:purge keeps')->end()
                ->integerNode('sql_rows')->defaultValue(5000)->min(0)->info('How many rows may be read to follow a plain SQL query. Past that it is mentioned, not recorded (0: none is)')->end()
                ->arrayNode('ignore_tables')->scalarPrototype()->end()->defaultValue(['messenger_messages', 'sessions'])->info('Neither recorded nor mentioned')->end()
                ->arrayNode('timestamp_columns')->scalarPrototype()->end()->defaultValue(['updated_at', 'modified_at'])->info('Columns every save touches: they never make an undo refused (updatedAt and updated_at are the same)')->end()
                ->arrayNode('hide_columns')->scalarPrototype()->end()->defaultValue(['password', 'secret', 'token', 'api_key', 'apikey'])->info('Columns and arguments whose name contains one of these are never displayed (they are kept, to be put back)')->end()
            ->end();
    }

    /** @param array{entity_manager: string, connection: string, role: string, agent_tools: bool, keep_days: int, sql_rows: int, ignore_tables: list<string>, timestamp_columns: list<string>, hide_columns: list<string>} $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $s = $container->services();
        $s->set(CurrentUser::class)->args([service('security.token_storage')->nullOnInvalid()]);
        $s->set(ActionStore::class)->args([service_closure('doctrine.dbal.'.$config['connection'].'_connection')]);
        $s->set(Recorder::class)->args([service(ActionStore::class), service(CurrentUser::class), $config['connection'], $config['ignore_tables'], service_closure('doctrine.orm.'.$config['entity_manager'].'_entity_manager'), $config['sql_rows']])->tag('kernel.reset', ['method' => 'reset']);
        $s->set(Rewind::class)->args([
            service(ActionStore::class), service(Recorder::class), service_closure('doctrine.orm.'.$config['entity_manager'].'_entity_manager'), service(CurrentUser::class), service_locator([]), $config['timestamp_columns'],
        ])->public();
        $s->set(SeeWrites::class)->args([service(Recorder::class)])->tag('doctrine.middleware');
        $listener = $s->set(RecordFlushes::class)->args([service(Recorder::class), service(ActionStore::class)]);
        // last on onFlush: other listeners may still add to what will be written
        $listener->tag('doctrine.event_listener', ['event' => Events::onFlush, 'priority' => -1000, 'connection' => $config['connection']]);
        foreach ([Events::postPersist, Events::postRemove, Events::postFlush, ToolEvents::postGenerateSchema] as $event) {
            $listener->tag('doctrine.event_listener', ['event' => $event, 'connection' => $config['connection']]);
        }
        if (class_exists(ToolCallArgumentsResolved::class)) {
            // the last listener before the tool runs, the first to know it ended
            $s->set(AgentToolCalls::class)->args([service(Recorder::class)])
                ->tag('kernel.event_listener', ['event' => ToolCallArgumentsResolved::class, 'method' => 'start', 'priority' => -1000])
                ->tag('kernel.event_listener', ['event' => ToolCallSucceeded::class, 'method' => 'succeeded', 'priority' => 1000])
                ->tag('kernel.event_listener', ['event' => ToolCallFailed::class, 'method' => 'failed', 'priority' => 1000]);
        }
        if ($config['agent_tools']) {
            if (!class_exists(ToolCallArgumentsResolved::class)) {
                throw new \LogicException('rewind.agent_tools needs Symfony AI: composer require symfony/ai-bundle');
            }
            $s->set(UndoTools::class)->args([service(ActionStore::class), service(Rewind::class), service(CurrentUser::class)])->autoconfigure();
        }
        $s->set(ListCommand::class)->args([service(ActionStore::class), $config['hide_columns']])->tag('console.command');
        $s->set(UndoCommand::class)->args([service(Rewind::class)])->tag('console.command');
        $s->set(PurgeCommand::class)->args([service(ActionStore::class), $config['keep_days']])->tag('console.command');
        $s->set(RewindController::class)->args([
            service(ActionStore::class), service(Rewind::class), service('twig')->nullOnInvalid(), service('security.authorization_checker')->nullOnInvalid(),
            service('security.csrf.token_manager')->nullOnInvalid(), service('router')->nullOnInvalid(), $config['role'], $config['hide_columns'], service('translator')->nullOnInvalid(),
        ])->public()->tag('controller.service_arguments');
    }

    public function build(ContainerBuilder $container): void
    {
        // after symfony/mcp-bundle's pass, which declares each MCP server's builder
        $container->addCompilerPass(new RewindPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -20);
    }
}
