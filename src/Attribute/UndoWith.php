<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Attribute;

/**
 * On a tool's method: the method of the same class that takes back what the database does not hold
 * (a refund, a booking, a message in another system). It receives the tool's own arguments by name,
 * and "$result" (what the tool returned) if it asks for it.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class UndoWith
{
    public function __construct(public readonly string $method)
    {
    }
}
