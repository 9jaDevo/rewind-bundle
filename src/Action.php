<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle;

/** One tool call and what it changed. */
final class Action
{
    /**
     * @param array<string, mixed> $arguments
     * @param list<string>         $untracked tables written to without going through Doctrine's entities: not recorded, not undone
     * @param list<Change>         $changes   loaded only by ActionStore::get()
     */
    public function __construct(
        public readonly string $id,
        public readonly string $tool,
        public readonly string $run,
        public readonly ?string $actor,
        public readonly array $arguments,
        public readonly mixed $result,
        public readonly ?string $class,
        public readonly ?string $method,
        public readonly ?string $outcome,
        public readonly ?string $cannotUndo,
        public readonly bool $compensable,
        public readonly array $untracked,
        public readonly int $rows,
        public readonly \DateTimeImmutable $at,
        public readonly ?\DateTimeImmutable $undoneAt = null,
        public readonly ?string $undoneBy = null,
        public readonly array $changes = [],
    ) {
    }

    public function isUndone(): bool
    {
        return null !== $this->undoneAt;
    }

    /** Whether there is something to take back: recorded rows, or a method that compensates. */
    public function isUndoable(): bool
    {
        return !$this->isUndone() && ($this->rows > 0 || $this->compensable);
    }

    /** @return list<string> what an undo leaves as it is */
    public function notes(): array
    {
        $notes = null === $this->cannotUndo ? [] : [$this->cannotUndo];
        if ([] !== $this->untracked) {
            $notes[] = \sprintf('It also wrote to %s without going through Doctrine entities: that part was not recorded and stays as it is.', implode(', ', $this->untracked));
        }

        return $notes;
    }
}
