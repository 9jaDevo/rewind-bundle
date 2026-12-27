<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle;

use Acencyril\RewindBundle\Attribute\UndoWith;
use Acencyril\RewindBundle\Doctrine\Relations;
use Acencyril\RewindBundle\Doctrine\Rows;
use Doctrine\DBAL\Exception\ConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;

/**
 * The undo button. Takes back one tool call, or a whole run from the last call to the first. Either
 * everything a call changed is put back, or nothing is: if someone has worked on the same data
 * since, the undo is refused and says where.
 */
final class Rewind
{
    /**
     * @param \Closure(): EntityManagerInterface $em
     * @param ?ContainerInterface                $tools the services carrying #[UndoWith], by class
     * @param list<string>                       $timestamps columns every save touches (updated_at): put back if untouched, never a conflict
     */
    public function __construct(
        private readonly ActionStore $store,
        private readonly Recorder $recorder,
        private readonly \Closure $em,
        private readonly CurrentUser $user,
        private readonly ?ContainerInterface $tools = null,
        private readonly array $timestamps = [],
    ) {
    }

    /**
     * Records anything as if a tool had done it: an agent that is not Symfony AI's, an import, a script.
     *
     * @template T
     *
     * @param callable(): T        $work
     * @param array<string, mixed> $arguments
     *
     * @return T
     */
    public function record(string $name, callable $work, array $arguments = []): mixed
    {
        $this->recorder->start($name, $arguments);
        try {
            $result = $work();
        } catch (\Throwable $e) {
            $this->recorder->end('error');
            throw $e;
        }
        $this->recorder->end('ok', $result);

        return $result;
    }

    /**
     * Undoes one call.
     *
     * @throws UndoRefused nothing was changed, the message says why
     */
    public function undo(string $id, bool $dryRun = false, ?string $by = null): UndoReport
    {
        $action = $this->store->get($id) ?? throw new UndoRefused(\sprintf('No action "%s".', $id));
        $rows = $this->takeBack([$action], $dryRun, $by, !$dryRun);

        return new UndoReport([$id], $rows, $action->notes(), $dryRun);
    }

    /**
     * Undoes every call of a run, from the last to the first. Checked as a whole before anything is touched.
     *
     * @throws UndoRefused
     */
    public function undoRun(string $run, bool $dryRun = false, ?string $by = null): UndoReport
    {
        $actions = array_map(fn (Action $a): Action => $this->store->get($a->id) ?? $a, array_values(array_filter($this->store->latest(10_000, $run, undoneToo: false), static fn (Action $a): bool => $a->isUndoable())));
        if ([] === $actions) {
            throw new UndoRefused(\sprintf('Nothing to undo in the run "%s".', $run));
        }
        $rows = $this->takeBack($actions, true, $by, false);
        $done = [];
        if (!$dryRun) {
            foreach ($actions as $action) {
                try {
                    $this->takeBack([$action], false, $by, true);
                } catch (UndoRefused $e) {
                    throw [] === $done ? $e : new UndoRefused(\sprintf('Stopped at %s (%s). Already undone: %s.', $action->id, $action->tool, implode(', ', $done)).' '.$e->getMessage(), [], $e);
                }
                $done[] = $action->id;
            }
        }

        return new UndoReport(array_map(static fn (Action $a): string => $a->id, $actions), $rows, array_values(array_unique(array_merge(...array_map(static fn (Action $a): array => $a->notes(), $actions)))), $dryRun);
    }

    /** @param list<Action> $actions */
    private function takeBack(array $actions, bool $dryRun, ?string $by, bool $compensate): int
    {
        foreach ($actions as $action) {
            if ($action->isUndone()) {
                throw new UndoRefused(\sprintf('Already undone on %s%s.', $action->undoneAt?->format('Y-m-d H:i'), null === $action->undoneBy ? '' : ' by '.$action->undoneBy));
            }
            if (!$action->isUndoable()) {
                throw new UndoRefused(\sprintf('"%s" cannot be undone.', $action->tool), $action->notes());
            }
        }

        return $this->recorder->quietly(function () use ($actions, $dryRun, $by, $compensate): int {
            $em = ($this->em)();
            $connection = $this->store->connection();
            $relations = $this->recorder->relations($em);
            $rows = new Rows($connection, $relations);
            $count = 0;
            $connection->beginTransaction();
            try {
                foreach ($actions as $action) {
                    if (!$this->store->claimUndo($action->id, $by ?? $this->user->identifier())) {
                        throw new UndoRefused('Already undone.');
                    }
                    $flushes = [];
                    foreach ($action->changes as $change) {
                        $flushes[$change->flush][] = $change;
                    }
                    krsort($flushes);
                    foreach ($flushes as $changes) {
                        $count += $this->revert($rows, $relations, $changes);
                    }
                }
                if (!$dryRun) {
                    $this->forget($em, $relations, array_merge(...array_map(static fn (Action $a): array => $a->changes, $actions)));
                    foreach ($compensate ? $actions : [] as $action) {
                        $action->compensable && $this->compensate($action);
                    }
                }
                $dryRun ? $connection->rollBack() : $connection->commit();
            } catch (\Throwable $e) {
                $connection->isTransactionActive() && $connection->rollBack();
                throw match (true) {
                    $e instanceof UndoRefused => $e,
                    $e instanceof ConstraintViolationException => new UndoRefused('The database refused: other data now depends on this change, or takes its place.', [], $e),
                    default => $e,
                };
            }

            return $count;
        });
    }

    /**
     * One flush, backwards: what was removed comes back first (others may point at it), what was added goes last.
     *
     * @param list<Change> $changes
     */
    private function revert(Rows $rows, Relations $relations, array $changes): int
    {
        $conflicts = [];
        $by = static fn (string $op): array => array_reverse(array_values(array_filter($changes, static fn (Change $c): bool => $op === $c->operation)));
        $done = 0;
        foreach ($by(Change::DELETE) as $change) {
            if ([] !== $rows->find($change->table, $change->key, true, true)) {
                $conflicts[] = $change->describe().' exists again.';
                continue;
            }
            $rows->insert($change->table, $change->before ?? []);
            ++$done;
        }
        self::stop($conflicts);
        foreach ($by(Change::LINK) as $change) {
            if ([] !== $rows->find($change->table, $change->key, true, true)) {
                $rows->delete($change->table, $change->key);
                ++$done;
            }
        }
        foreach ($by(Change::UNLINK) as $change) {
            if ([] === $rows->find($change->table, $change->key, true, true)) {
                $rows->insert($change->table, $change->before ?? []);
                ++$done;
            }
        }
        foreach ($by(Change::UPDATE) as $change) {
            $now = $rows->find($change->table, $change->key, true, true)[0] ?? null;
            if (null === $now) {
                $conflicts[] = $change->describe().' has been deleted since.';
                continue;
            }
            $version = null === $relations->version($change->table) ? null : Row::name($now, (string) $relations->version($change->table));
            $columns = array_values(array_diff($change->columns(), [$version]));
            $touched = array_values(array_filter($columns, static fn (string $c): bool => \array_key_exists($c, $now) && !Row::same($now[$c], $change->after[$c])));
            $edited = array_values(array_filter($touched, fn (string $c): bool => !$this->isTimestamp($c)));
            if ([] !== $edited) {
                $conflicts[] = \sprintf('%s has been changed since (%s).', $change->describe(), implode(', ', $edited));
                continue;
            }
            $set = array_intersect_key($change->before ?? [], array_flip(array_diff($columns, $touched)), $now);
            if ([] !== $set) {
                // the entity's version goes up, never back: whoever has the old one open is told
                $rows->update($change->table, $set, $change->key, null !== $version && \is_int($now[$version]) ? $version : null);
                ++$done;
            }
        }
        self::stop($conflicts);
        $inserted = $by(Change::INSERT);
        foreach ($inserted as $change) {
            $now = $rows->find($change->table, $change->key, true, true)[0] ?? null;
            if (null === $now) {
                continue; // someone removed it already
            }
            $version = null === $relations->version($change->table) ? null : Row::name($now, (string) $relations->version($change->table));
            $edited = array_values(array_filter(array_diff($change->columns(), [$version]), fn (string $c): bool => !$this->isTimestamp($c) && \array_key_exists($c, $now) && !Row::same($now[$c], $change->after[$c])));
            if ([] !== $edited) {
                $conflicts[] = \sprintf('%s has been changed since (%s).', $change->describe(), implode(', ', $edited));
                continue;
            }
            foreach ($relations->pointingAt($change->table) as $foreign) {
                $where = array_map(static fn (string $referenced): mixed => Row::pick($now, $referenced), $foreign['columns']);
                foreach (\in_array(null, $where, true) ? [] : $rows->find($foreign['table'], $where) as $other) {
                    foreach ($inserted as $mine) {
                        if (Row::table($mine->table) === Row::table($foreign['table']) && [] === array_udiff_assoc($mine->key, $other, static fn ($a, $b): int => Row::same($a, $b) ? 0 : 1)) {
                            continue 2;
                        }
                    }
                    $conflicts[] = \sprintf('%s is now used by %s.', $change->describe(), $foreign['table']);
                    continue 3;
                }
            }
            $rows->delete($change->table, $change->key);
            ++$done;
        }
        self::stop($conflicts);

        return $done;
    }

    private function isTimestamp(string $column): bool
    {
        $plain = static fn (string $name): string => strtolower(str_replace('_', '', $name));

        return \in_array($plain($column), array_map($plain, $this->timestamps), true);
    }

    /** @param list<string> $conflicts */
    private static function stop(array $conflicts): void
    {
        if ([] !== $conflicts) {
            throw new UndoRefused('Not undone: it would overwrite later work.', array_values(array_unique($conflicts)));
        }
    }

    private function compensate(Action $action): void
    {
        $class = (string) $action->class;
        if (null === $this->tools || !$this->tools->has($class)) {
            throw new UndoRefused(\sprintf('The tool "%s" (%s) is no longer there to take back what it did.', $action->tool, $class));
        }
        $attribute = (new \ReflectionMethod($class, (string) $action->method))->getAttributes(UndoWith::class)[0] ?? null;
        if (null === $attribute) {
            throw new UndoRefused(\sprintf('The tool "%s" no longer says how to take back what it did.', $action->tool));
        }
        $method = new \ReflectionMethod($class, $attribute->newInstance()->method);
        $arguments = [];
        foreach ($method->getParameters() as $p) {
            $value = 'result' === $p->getName() ? $action->result : ($action->arguments[$p->getName()] ?? ($p->isDefaultValueAvailable() ? $p->getDefaultValue() : null));
            $type = $p->getType();
            if ($type instanceof \ReflectionNamedType && is_subclass_of($type->getName(), \BackedEnum::class) && (\is_int($value) || \is_string($value))) {
                $value = $type->getName()::from($value);
            }
            $arguments[$p->getName()] = $value;
        }
        try {
            $method->invokeArgs($this->tools->get($class), $arguments);
        } catch (UndoRefused $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new UndoRefused(\sprintf('Not undone: %s::%s() failed (%s). The database was left as it was.', $class, $method->getName(), $e->getMessage()), [], $e);
        }
    }

    /**
     * The entities already loaded that these rows describe are stale: read again, or let go of.
     *
     * @param list<Change> $changes
     */
    private function forget(EntityManagerInterface $em, Relations $relations, array $changes): void
    {
        $touched = [];
        foreach ($changes as $change) {
            $touched[Row::table($change->table)][] = $change;
        }
        foreach ($em->getUnitOfWork()->getIdentityMap() as $entities) {
            foreach ($entities as $entity) {
                if ($em->getUnitOfWork()->isUninitializedObject($entity)) {
                    continue;
                }
                $key = array_map(static fn (array $v): mixed => $v[0], $relations->keyOf($entity));
                foreach ($relations->tablesOf($em->getClassMetadata($entity::class)) as $table) {
                    foreach ($touched[Row::table($table)] ?? [] as $change) {
                        foreach ($change->key as $column => $value) {
                            if (!Row::same($value, Row::read([$column => Row::pick($key, (string) $column)])[$column])) {
                                continue 2;
                            }
                        }
                        Change::INSERT === $change->operation ? $em->detach($entity) : $em->refresh($entity);
                        continue 3;
                    }
                }
            }
        }
    }
}
