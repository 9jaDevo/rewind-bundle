<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests;

use Acencyril\RewindBundle\Rewind;
use Acencyril\RewindBundle\RewindBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

/** Doctrine and nothing else: no agent, no page, no security. */
final class MinimalAppTest extends TestCase
{
    public function testItBoots(): void
    {
        $kernel = new class('test', false) extends Kernel {
            use MicroKernelTrait;

            public function registerBundles(): iterable
            {
                return [new FrameworkBundle(), new DoctrineBundle(), new RewindBundle()];
            }

            protected function configureContainer(ContainerConfigurator $c): void
            {
                $c->extension('framework', ['secret' => 'x', 'router' => ['enabled' => false], 'http_method_override' => false]);
                $c->extension('doctrine', ['dbal' => ['url' => 'sqlite:///:memory:'], 'orm' => []]);
            }

            public function getCacheDir(): string
            {
                return sys_get_temp_dir().'/rewind-bundle/minimal';
            }
        };
        $kernel->boot();
        self::assertSame(3, $kernel->getContainer()->get(Rewind::class)->record('x', static fn (): int => 3));
        $kernel->shutdown();
    }
}
