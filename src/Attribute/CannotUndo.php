<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Attribute;

/** On a tool's method: part of what it does cannot be taken back (an email that left). The reason is shown to whoever undoes. */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class CannotUndo
{
    public function __construct(public readonly string $reason)
    {
    }
}
