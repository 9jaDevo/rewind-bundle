<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle;

/** What an undo did, and what it could not take back. */
final class UndoReport
{
    /**
     * @param list<string> $actions the actions undone, newest first
     * @param int          $rows    database rows put back, removed or restored
     * @param list<string> $notes   what stays as it is: an email that left, a write that was not recorded
     */
    public function __construct(public readonly array $actions, public readonly int $rows, public readonly array $notes, public readonly bool $dryRun = false)
    {
    }
}
