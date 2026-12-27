<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Integration;

use Acencyril\RewindBundle\Recorder;
use Mcp\Capability\Registry\ElementReference;
use Mcp\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Capability\Registry\ToolReference;

/** MCP servers (symfony/mcp-bundle): the same, around the SDK's handler of each server. */
final class RecordedReferenceHandler implements ReferenceHandlerInterface
{
    public function __construct(private readonly ReferenceHandlerInterface $inner, private readonly Recorder $recorder)
    {
    }

    public function handle(ElementReference $reference, array $arguments): mixed
    {
        if (!$reference instanceof ToolReference) {
            return $this->inner->handle($reference, $arguments);
        }
        [$class, $method] = match (true) {
            \is_array($reference->handler) && (\is_string($reference->handler[0] ?? null) || \is_object($reference->handler[0] ?? null)) => [\is_object($reference->handler[0]) ? $reference->handler[0]::class : $reference->handler[0], (string) ($reference->handler[1] ?? '__invoke')],
            \is_string($reference->handler) && class_exists($reference->handler) => [$reference->handler, '__invoke'],
            default => [null, null],
        };
        ToolMethod::start($this->recorder, $reference->tool->name, array_filter($arguments, static fn ($k): bool => !\in_array($k, ['_session', '_request'], true), \ARRAY_FILTER_USE_KEY), $class, $method);
        try {
            $result = $this->inner->handle($reference, $arguments);
        } catch (\Throwable $e) {
            $this->recorder->end('error');
            throw $e;
        }
        $this->recorder->end('ok', $result);

        return $result;
    }
}
