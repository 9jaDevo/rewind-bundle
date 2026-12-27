<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle;

/** The arguments and the result of a tool, as plain data. @internal */
final class Values
{
    public static function store(mixed $value): mixed
    {
        return match (true) {
            null === $value, \is_scalar($value) && !\is_string($value) => $value,
            \is_string($value) => mb_check_encoding($value, 'UTF-8') ? $value : '(binary)',
            \is_array($value) => array_map(self::store(...), $value),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => $value->format(\DATE_RFC3339_EXTENDED),
            $value instanceof \JsonSerializable => self::store($value->jsonSerialize()),
            $value instanceof \Stringable => (string) $value,
            \is_object($value) => '('.$value::class.')',
            default => null,
        };
    }
}
