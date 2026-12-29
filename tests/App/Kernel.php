<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests\App;

use Acencyril\RewindBundle\RewindBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Symfony\AI\AiBundle\AiBundle;
use Symfony\AI\McpBundle\McpBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new SecurityBundle(), new TwigBundle(), new DoctrineBundle(), new AiBundle(), new McpBundle(), new RewindBundle()];
    }

    public static function url(): string
    {
        return $_SERVER['DATABASE_URL'] ?? 'sqlite:///:memory:';
    }

    protected function configureContainer(ContainerConfigurator $c): void
    {
        $c->extension('framework', ['secret' => 'test', 'test' => true, 'http_method_override' => false, 'router' => ['utf8' => true], 'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'], 'csrf_protection' => true, 'serializer' => true, 'property_info' => true, 'translator' => ['enabled' => 'test_no_translator' !== $this->getEnvironment()], 'set_locale_from_accept_language' => true, 'enabled_locales' => ['en', 'fr', 'de']]);
        $c->extension('security', [
            'providers' => ['users' => ['memory' => ['users' => ['boss' => ['password' => 'x', 'roles' => ['ROLE_ADMIN']], 'joe' => ['password' => 'x', 'roles' => ['ROLE_USER']]]]]],
            'firewalls' => ['main' => ['lazy' => true, 'provider' => 'users']],
        ]);
        $c->extension('doctrine', [
            'dbal' => ['connections' => ['default' => ['url' => self::url()], 'other' => ['url' => 'sqlite:///:memory:']]],
            'orm' => ['mappings' => ['App' => ['type' => 'attribute', 'dir' => __DIR__.'/Entity', 'prefix' => __NAMESPACE__.'\\Entity', 'is_bundle' => false]]],
        ]);
        $c->extension('ai', ['agent' => ['shop' => ['platform' => 'test.platform', 'model' => 'test', 'tools' => true]]]);
        $c->extension('mcp', ['servers' => ['shop' => ['http' => ['path' => '/mcp', 'allowed_hosts' => ['localhost']], 'registry' => '*']]]);
        $c->extension('rewind', ['agent_tools' => true, 'sql_rows' => 1000]);
        $s = $c->services()->defaults()->autowire()->autoconfigure()->public();
        $s->set(\Symfony\Component\Clock\ClockInterface::class, \Symfony\Component\Clock\NativeClock::class)->autowire(false);
        $s->set(ShopTools::class);
        $s->set('test.platform', \Symfony\AI\Platform\Platform::class)->factory([\Symfony\AI\Platform\Test\MockPlatformFactory::class, 'createPlatform'])->args(['done']);
        // the expected 403 of a test would otherwise be printed
        $s->set('logger', \Psr\Log\NullLogger::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', 'mcp');
        $routes->import('@RewindBundle/config/routes.php')->prefix('/admin/ai');
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/rewind-bundle/cache/'.$this->getEnvironment().'/'.md5(self::url());
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/rewind-bundle/log';
    }
}
