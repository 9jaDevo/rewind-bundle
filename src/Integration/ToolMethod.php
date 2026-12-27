<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Integration;

use Acencyril\RewindBundle\Attribute\CannotUndo;
use Acencyril\RewindBundle\Attribute\UndoWith;
use Acencyril\RewindBundle\Recorder;

/** What a tool's method says about its own undo. @internal */
final class ToolMethod
{
    /** @param array<string, mixed> $arguments */
    public static function start(Recorder $recorder, string $tool, array $arguments, ?string $class, ?string $method): void
    {
        $cannotUndo = null;
        $undoWith = false;
        if (null !== $class && null !== $method && method_exists($class, $method)) {
            $r = new \ReflectionMethod($class, $method);
            $cannotUndo = ($r->getAttributes(CannotUndo::class)[0] ?? null)?->newInstance()->reason;
            $undoWith = [] !== $r->getAttributes(UndoWith::class);
        }
        $recorder->start($tool, $arguments, $class, $method, $cannotUndo, $undoWith);
    }
}
