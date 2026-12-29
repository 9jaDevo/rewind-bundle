<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Doctrine;

/**
 * A write in plain SQL, understood well enough to read the same rows first: one table, one WHERE.
 * Anything else (a join, a WITH, an upsert, INSERT … SELECT) is not guessed at: parse() returns null
 * and the action says which table was written to.
 *
 * @internal
 */
final class NativeWrite
{
    public const INSERT = 'insert';
    public const UPDATE = 'update';
    public const DELETE = 'delete';

    /** would not give the same rows twice, or would do something twice */
    private const NOT_TWICE = '/\b(?:rand|random|randomblob|random_bytes|uuid\w*|gen_random_uuid|newid|nextval|setval|lastval|sleep|pg_sleep\w*|benchmark|get_lock|release_lock|pg_\w*advisory\w*|dblink\w*|load_extension)\s*\(|@|:=/i';

    /**
     * @param list<string>                                               $columns the columns an UPDATE sets or an INSERT gives, without their quotes, lower case
     * @param list<list<array{sql: string, first: int, simple: bool}>> $rows    INSERT: each row's values; first = how many ? come before
     * @param list<string>                                               $names   INSERT: the columns as they were written
     */
    private function __construct(
        public readonly string $operation,
        public readonly string $table,
        public readonly string $alias = '',
        public readonly string $where = '',
        public readonly int $whereFirst = 0,
        public readonly array $columns = [],
        public readonly array $rows = [],
        public readonly array $names = [],
    ) {
    }

    public static function parse(string $sql): ?self
    {
        $sql = rtrim($sql, "; \t\n\r");
        $t = self::tokens($sql);
        if (null === $t || [] === $t) {
            return null;
        }

        return match (strtoupper($t[0]['text'])) {
            'UPDATE' => self::update($sql, $t),
            'DELETE' => self::delete($sql, $t),
            'INSERT' => self::insert($sql, $t),
            default => null,
        };
    }

    /**
     * The tables a query may write to, among those of the database: the one it names after INSERT, UPDATE or DELETE when
     * it is the only one it can, else every table whose name is in it.
     *
     * @param list<string> $known the tables of the database, normalised
     *
     * @return list<string>
     */
    public static function mayWriteTo(string $sql, string $table, array $known, bool $severalAtOnce): array
    {
        $t = self::tokens(rtrim($sql, "; \t\n\r"));
        $first = strtoupper($t[0]['text'] ?? '');
        if (\in_array($first, ['INSERT', 'REPLACE', 'MERGE', 'TRUNCATE'], true) || (\in_array($first, ['UPDATE', 'DELETE'], true) && !$severalAtOnce)) {
            return [$table];
        }
        $all = strtolower($sql);

        return array_values(array_filter($known, static fn (string $name): bool => 1 === preg_match('/(?<![\w$])'.preg_quote($name, '/').'(?![\w$])/', $all)));
    }

    /** @param list<array{type: string, text: string, at: int, depth: int, params: int}> $t */
    private static function update(string $sql, array $t): ?self
    {
        $i = 1;
        if (null === $table = self::name($t, $i)) {
            return null;
        }
        $alias = self::alias($t, $i, ['SET']);
        if (null === $alias || !self::is($t, $i, 'SET')) {
            return null;
        }
        $columns = [];
        $start = true;
        for (++$i; isset($t[$i]) && !self::is($t, $i, 'WHERE'); ++$i) {
            if (self::ends($t[$i])) {
                return null;
            }
            if ($start) {
                // column = …, or alias.column = …
                if (null === $column = self::name($t, $i)) {
                    return null;
                }
                if ('=' !== ($t[$i]['text'] ?? null)) {
                    return null;
                }
                $columns[] = self::plain(substr($column, (int) strrpos('.'.$column, '.')));
                $start = false;
            } elseif (0 === $t[$i]['depth'] && ',' === $t[$i]['text']) {
                $start = true;
            }
        }
        if ([] === $columns || $start) {
            return null;
        }

        return self::filtered(self::UPDATE, $sql, $t, $i, $table, $alias, $columns);
    }

    /** @param list<array{type: string, text: string, at: int, depth: int, params: int}> $t */
    private static function delete(string $sql, array $t): ?self
    {
        $i = 2;
        if (!self::is($t, 1, 'FROM') || null === $table = self::name($t, $i)) {
            return null;
        }
        $alias = self::alias($t, $i, ['WHERE']);

        return null === $alias || (isset($t[$i]) && !self::is($t, $i, 'WHERE')) ? null : self::filtered(self::DELETE, $sql, $t, $i, $table, $alias, []);
    }

    /**
     * @param list<array{type: string, text: string, at: int, depth: int, params: int}> $t
     * @param list<string>                                                               $columns
     */
    private static function filtered(string $operation, string $sql, array $t, int $i, string $table, string $alias, array $columns): ?self
    {
        if (!isset($t[$i])) {
            return new self($operation, $table, $alias, '', 0, $columns);
        }
        if (!isset($t[$i + 1])) {
            return null;
        }
        for ($j = $i + 1; isset($t[$j]); ++$j) {
            if (self::ends($t[$j])) {
                return null;
            }
        }
        $where = substr($sql, $t[$i + 1]['at']);

        return 1 === preg_match(self::NOT_TWICE, $where) ? null : new self($operation, $table, $alias, $where, $t[$i + 1]['params'], $columns);
    }

    /** @param list<array{type: string, text: string, at: int, depth: int, params: int}> $t */
    private static function insert(string $sql, array $t): ?self
    {
        $i = 2;
        if (!self::is($t, 1, 'INTO') || null === ($table = self::name($t, $i)) || '(' !== ($t[$i]['text'] ?? null)) {
            return null;
        }
        $columns = $names = [];
        do {
            ++$i;
            if (null === $column = self::name($t, $i, false)) {
                return null;
            }
            $columns[] = self::plain($column);
            $names[] = $column;
        } while (',' === ($t[$i]['text'] ?? null));
        if (')' !== ($t[$i]['text'] ?? null) || !self::is($t, ++$i, 'VALUES')) {
            return null;
        }
        $rows = [];
        do {
            if ('(' !== ($t[++$i]['text'] ?? null)) {
                return null;
            }
            $row = [];
            do {
                $first = ++$i;
                while (isset($t[$i]) && !(1 === $t[$i]['depth'] && \in_array($t[$i]['text'], [',', ')'], true))) {
                    ++$i;
                }
                if (!isset($t[$i]) || $first === $i) {
                    return null;
                }
                $row[] = ['sql' => rtrim(substr($sql, $t[$first]['at'], $t[$i]['at'] - $t[$first]['at'])), 'first' => $t[$first]['params'], 'simple' => $first + 1 === $i && \in_array($t[$first]['type'], ['param', 'string', 'number'], true)];
            } while (',' === $t[$i]['text']);
            if (\count($row) !== \count($columns)) {
                return null;
            }
            $rows[] = $row;
        } while (',' === ($t[++$i]['text'] ?? null));

        // ON CONFLICT, ON DUPLICATE KEY, RETURNING…
        return isset($t[$i]) ? null : new self(self::INSERT, $table, columns: $columns, rows: $rows, names: $names);
    }

    /** What the SQL of a WHERE, or of a value, is given: only its own parameters. @param array<int|string, array{mixed, mixed}> $bound
     *
     * @return array{list<mixed>|array<string, mixed>, list<mixed>|array<string, mixed>}|null null: a stream, which can be read once only
     */
    public static function parameters(string $sql, int $first, array $bound): ?array
    {
        $values = $types = [];
        foreach (self::tokens($sql) ?? [] as $token) {
            if ('param' !== $token['type']) {
                continue;
            }
            $named = '?' !== $token['text'];
            $name = $named ? substr($token['text'], 1) : ++$first;
            $found = $bound[$name] ?? $bound[$token['text']] ?? null;
            if (null === $found || \is_resource($found[0])) {
                return null;
            }
            $named ? [$values[$name], $types[$name]] = $found : [$values[], $types[]] = $found;
        }

        return [$values, $types];
    }

    /** What an UPDATE or a DELETE may carry after its one table and its WHERE, that changes which rows it means. @param array{type: string, text: string, at: int, depth: int, params: int} $token */
    private static function ends(array $token): bool
    {
        return 0 === $token['depth'] && 'word' === $token['type'] && \in_array(strtoupper($token['text']), ['FROM', 'JOIN', 'USING', 'ORDER', 'LIMIT', 'RETURNING', 'CURRENT', 'UNION'], true);
    }

    /** @param list<array{type: string, text: string, at: int, depth: int, params: int}> $t */
    private static function is(array $t, int $i, string $word): bool
    {
        return isset($t[$i]) && 'word' === $t[$i]['type'] && 0 === $t[$i]['depth'] && strtoupper($t[$i]['text']) === $word;
    }

    /** A name, with its schema if it has one. @param list<array{type: string, text: string, at: int, depth: int, params: int}> $t */
    private static function name(array $t, int &$i, bool $qualified = true): ?string
    {
        $name = '';
        while (isset($t[$i]) && \in_array($t[$i]['type'], ['word', 'quoted'], true)) {
            $name .= $t[$i++]['text'];
            if (!$qualified || '.' !== ($t[$i]['text'] ?? null)) {
                return $name;
            }
            $name .= '.';
            ++$i;
        }

        return null;
    }

    /**
     * @param list<array{type: string, text: string, at: int, depth: int, params: int}> $t
     * @param list<string>                                                               $before what may follow
     */
    private static function alias(array $t, int &$i, array $before): ?string
    {
        if (!isset($t[$i]) || \in_array(strtoupper($t[$i]['text']), $before, true)) {
            return '';
        }
        self::is($t, $i, 'AS') && ++$i;
        if (!isset($t[$i]) || self::ends($t[$i])) {
            return null;
        }

        return self::name($t, $i, false);
    }

    public static function plain(string $name): string
    {
        return strtolower(trim($name, '"`'));
    }

    /**
     * @return list<array{type: string, text: string, at: int, depth: int, params: int}>|null null: something that is read differently from one database to the next
     */
    private static function tokens(string $sql): ?array
    {
        $tokens = [];
        $depth = $params = $at = 0;
        $length = \strlen($sql);
        while ($at < $length) {
            if (1 !== preg_match('/\G(?:
                (?<space>\s+|--[^\n]*(?:\n|$)|\/\*(?!!).*?\*\/)
                |(?<no>\/\*|\#|\$|\\\\|;|\?\?|\[|\{|[eubnx]\')
                |(?<string>\'(?:[^\'\\\\]|\'\')*\')
                |(?<quoted>"(?:[^"\\\\]|"")*"|`(?:[^`]|``)*`)
                |(?<number>\d+(?:\.\d+)?(?![\w.]))
                |(?<word>[a-z_\x80-\xff][\w\x80-\xff]*)
                |(?<cast>::)
                |(?<param>\?|:[a-z_]\w*)
                |(?<other>.)
            )/isxA', $sql, $m, \PREG_UNMATCHED_AS_NULL, $at)) {
                return null;
            }
            $text = $m[0];
            if (isset($m['no'])) {
                return null;
            }
            if (!isset($m['space'])) {
                $type = match (true) {
                    isset($m['string']) => 'string', isset($m['quoted']) => 'quoted', isset($m['number']) => 'number', isset($m['word']) => 'word', isset($m['param']) => 'param',
                    default => 'other',
                };
                if ("'" === $text || '"' === $text || '`' === $text) {
                    return null; // a backslash inside, or never closed
                }
                ')' === $text && --$depth;
                // both brackets of a pair are at the depth outside it, except for ")" of VALUES, looked for from inside
                $tokens[] = ['type' => $type, 'text' => $text, 'at' => $at, 'depth' => ')' === $text ? $depth + 1 : $depth, 'params' => $params];
                '(' === $text && ++$depth;
                '?' === $text && ++$params;
            }
            $at += \strlen($text);
        }

        return 0 === $depth ? $tokens : null;
    }
}
