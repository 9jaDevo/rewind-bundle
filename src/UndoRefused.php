<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle;

/** Nothing was undone. The message says why, in words for a human (or for the model, when an agent asked). */
final class UndoRefused extends \RuntimeException
{
    /** @param list<string> $conflicts */
    public function __construct(string $message, public readonly array $conflicts = [], ?\Throwable $previous = null)
    {
        parent::__construct([] === $conflicts ? $message : $message.' '.implode(' ', $conflicts), 0, $previous);
    }
}
