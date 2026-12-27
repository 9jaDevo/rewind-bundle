<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\DependencyInjection;

use Acencyril\RewindBundle\Attribute\UndoWith;
use Acencyril\RewindBundle\Integration\RecordedReferenceHandler;
use Acencyril\RewindBundle\Recorder;
use Acencyril\RewindBundle\Rewind;
use Mcp\Capability\Registry\ReferenceHandler;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * 1. The tools carrying #[UndoWith] are found and checked: a method that does not exist, or asks for
 *    something the tool does not take, fails the build instead of the undo.
 * 2. Each MCP server of symfony/mcp-bundle gets its reference handler recorded.
 */
final class RewindPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(Rewind::class)) {
            return;
        }
        $tools = [];
        foreach ($container->getDefinitions() as $id => $definition) {
            $class = $container->getParameterBag()->resolveValue($definition->getClass() ?? $id);
            if (\is_string($class) && !$definition->isAbstract() && !$definition->isSynthetic() && self::compensates($class)) {
                $tools[$class] = new Reference($id);
            }
        }
        $container->getDefinition(Rewind::class)->setArgument('$tools', ServiceLocatorTagPass::register($container, $tools));

        if (!class_exists(ReferenceHandler::class)) {
            return;
        }
        foreach ($container->getDefinitions() as $id => $definition) {
            if (1 !== preg_match('/^mcp\.server\.([^.]+)\.builder$/', $id, $m)) {
                continue;
            }
            $inner = $locator = null;
            $calls = [];
            foreach ($definition->getMethodCalls() as [$method, $arguments]) {
                if ('setReferenceHandler' === $method) {
                    $inner = $arguments[0];
                    continue;
                }
                'setContainer' === $method && $locator = $arguments[0];
                $calls[] = [$method, $arguments];
            }
            $inner ??= new Definition(ReferenceHandler::class, null === $locator ? [] : [$locator]);
            $container->register($recorded = 'rewind.mcp.'.$m[1].'.reference_handler', RecordedReferenceHandler::class)->setArguments([$inner, new Reference(Recorder::class)]);
            $calls[] = ['setReferenceHandler', [new Reference($recorded)]];
            $definition->setMethodCalls($calls);
        }
    }

    private static function compensates(string $class): bool
    {
        foreach (['Symfony\\', 'Doctrine\\', 'Twig\\', 'Psr\\', 'Mcp\\', 'Monolog\\'] as $prefix) {
            if (str_starts_with($class, $prefix)) {
                return false;
            }
        }
        try {
            if (!class_exists($class)) {
                return false;
            }
            $r = new \ReflectionClass($class);
        } catch (\Throwable) {
            return false;
        }
        $found = false;
        foreach ($r->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(UndoWith::class) as $attribute) {
                self::check($r, $method, $attribute->newInstance()->method);
                $found = true;
            }
        }

        return $found;
    }

    /** @param \ReflectionClass<object> $class */
    private static function check(\ReflectionClass $class, \ReflectionMethod $tool, string $name): void
    {
        $where = \sprintf('Rewind: #[UndoWith(\'%s\')] on %s::%s()', $name, $class->name, $tool->getName());
        if (!$class->hasMethod($name) || !($undo = $class->getMethod($name))->isPublic() || $undo->isStatic()) {
            throw new \InvalidArgumentException($where.': there is no such public method.');
        }
        $taken = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $tool->getParameters());
        foreach ($undo->getParameters() as $p) {
            if ('result' !== $p->getName() && !\in_array($p->getName(), $taken, true) && !$p->isDefaultValueAvailable()) {
                throw new \InvalidArgumentException(\sprintf('%s: it asks for "$%s", which the tool does not take (%s, or $result).', $where, $p->getName(), implode(', ', $taken) ?: 'no arguments'));
            }
            $type = $p->getType();
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin() && !is_subclass_of($type->getName(), \BackedEnum::class)) {
                throw new \InvalidArgumentException(\sprintf('%s: "$%s" is a %s. What a tool took and returned is kept as plain data: ask for a string, a number, an array or an enum.', $where, $p->getName(), $type->getName()));
            }
        }
    }
}
