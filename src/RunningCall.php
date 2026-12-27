<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle;

/** A tool call while it runs. @internal */
final class RunningCall
{
    public ?PendingFlush $flush = null;
    public int $flushes = 0;
    public int $seq = 0;
    public int $rows = 0;
    /** @var array<string, true> */
    public array $untracked = [];
    public readonly int $at;

    /** @param array<string, mixed> $arguments */
    public function __construct(
        public readonly string $id,
        public readonly string $tool,
        public readonly string $run,
        public readonly ?string $actor,
        public readonly array $arguments,
        public readonly ?string $class,
        public readonly ?string $method,
        public readonly ?string $cannotUndo,
        public readonly bool $compensable,
    ) {
        $this->at = ActionStore::now();
    }
}
