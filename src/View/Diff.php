<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\View;

use Acencyril\RewindBundle\Change;
use Acencyril\RewindBundle\Row;

/** A change, for a human to read. Columns whose name looks like a secret show only that they changed. @internal */
final class Diff
{
    /**
     * @param list<string> $hidden
     *
     * @return list<array{string, string, string}>
     */
    public static function rows(Change $change, array $hidden): array
    {
        $rows = [];
        foreach ($change->columns() as $column) {
            $show = static fn (?array $row): string => null === $row ? '' : (self::isHidden($column, $hidden) ? '(hidden)' : mb_strimwidth(Row::display($row[$column] ?? null), 0, 120, '…'));
            $rows[] = [$column, $show($change->before), $show($change->after)];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string>         $hidden
     *
     * @return array<string, mixed>
     */
    public static function arguments(array $arguments, array $hidden): array
    {
        foreach ($arguments as $name => $value) {
            $arguments[$name] = self::isHidden((string) $name, $hidden) ? '(hidden)' : (\is_array($value) ? self::arguments($value, $hidden) : $value);
        }

        return $arguments;
    }

    /** @param list<string> $hidden */
    private static function isHidden(string $name, array $hidden): bool
    {
        foreach ($hidden as $word) {
            if (false !== stripos($name, $word)) {
                return true;
            }
        }

        return false;
    }
}
