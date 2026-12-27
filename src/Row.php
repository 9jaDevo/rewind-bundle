<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle;

use Doctrine\DBAL\ParameterType;

/** The values of a row: read from the driver, kept as JSON, bound back to a statement. */
final class Row
{
    private const BINARY = '$binary';

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function read(array $row): array
    {
        foreach ($row as $column => $value) {
            if (\is_resource($value)) {
                $row[$column] = [self::BINARY => base64_encode((string) stream_get_contents($value))];
            } elseif (\is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                $row[$column] = [self::BINARY => base64_encode($value)];
            }
        }

        return $row;
    }

    /** @return array{mixed, ParameterType} */
    public static function bind(mixed $value): array
    {
        return match (true) {
            null === $value => [null, ParameterType::NULL],
            \is_bool($value) => [$value, ParameterType::BOOLEAN],
            \is_int($value) => [$value, ParameterType::INTEGER],
            \is_array($value) => [base64_decode((string) $value[self::BINARY], true), ParameterType::LARGE_OBJECT],
            \is_float($value) => [json_encode($value, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION), ParameterType::STRING],
            default => [(string) $value, ParameterType::STRING],
        };
    }

    public static function same(mixed $a, mixed $b): bool
    {
        if (null === $a || null === $b || \is_array($a) || \is_array($b)) {
            return $a === $b;
        }

        return $a === $b || (\is_bool($a) ? (int) $a : $a) == (\is_bool($b) ? (int) $b : $b) && (string) (\is_bool($a) ? (int) $a : $a) === (string) (\is_bool($b) ? (int) $b : $b);
    }

    public static function display(mixed $value): string
    {
        return match (true) {
            null === $value => 'null',
            \is_bool($value) => $value ? 'true' : 'false',
            \is_array($value) => '(binary)',
            default => (string) $value,
        };
    }

    /** @param array<string, mixed> $row */
    public static function encode(?array $row): ?string
    {
        return null === $row ? null : json_encode($row, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return array<string, mixed>|null */
    public static function decode(mixed $json): ?array
    {
        if (null === $json) {
            return null;
        }

        return json_decode(\is_resource($json) ? (string) stream_get_contents($json) : (string) $json, true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * The value of a column named as Doctrine writes it: the database may return it unquoted, in another case.
     *
     * @param array<string, mixed> $row
     */
    public static function pick(array $row, string $column): mixed
    {
        return $row[self::name($row, $column)] ?? null;
    }

    /** @param array<string, mixed> $row */
    public static function name(array $row, string $column): string
    {
        if (\array_key_exists($column, $row)) {
            return $column;
        }
        foreach ($row as $name => $_) {
            if (self::table((string) $name) === self::table($column)) {
                return (string) $name;
            }
        }

        throw new \LogicException(\sprintf('Rewind: no column "%s" in the row (%s).', $column, implode(', ', array_keys($row))));
    }

    /** A table name without its quotes, in lower case: to compare one Doctrine wrote with one read in a query. */
    public static function table(string $sql): string
    {
        return strtolower(str_replace(['"', '`', '[', ']'], '', $sql));
    }
}
