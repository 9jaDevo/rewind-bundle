<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Doctrine;

use Acencyril\RewindBundle\Row;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * What the mapping says of the tables: their key, and who points at whom. Used to see the rows the
 * database itself removes (ON DELETE CASCADE), and the rows others have attached to one since.
 */
final class Relations
{
    /** @var array<string, array{sql: string, key: list<string>, version: ?string}> by normalised table name */
    private array $tables = [];
    /** @var list<array{table: string, columns: array<string, string>, target: string, onDelete: ?string, join: bool}> columns: foreign key => referenced column */
    private array $keys = [];
    /** @var array<string, array<string, ParameterType>> how the mapping binds the columns that hold bytes: a binary UUID is not a file */
    private array $binding = [];

    private bool $learned = false;

    public function __construct(private readonly EntityManagerInterface $em)
    {
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        foreach ($metadata as $class) {
            if ($class->isMappedSuperclass || $class->isEmbeddedClass) {
                continue;
            }
            $this->tables[Row::table($this->table($class))] = [
                'sql' => $this->table($class),
                'key' => $this->keyColumns($class),
                'version' => null !== $class->versionField && !$class->isInheritedField($class->versionField) ? $this->em->getConfiguration()->getQuoteStrategy()->getColumnName($class->versionField, $class, $this->em->getConnection()->getDatabasePlatform()) : ($this->tables[Row::table($this->table($class))]['version'] ?? null),
            ];
        }
        foreach ($metadata as $class) {
            if ($class->isMappedSuperclass || $class->isEmbeddedClass) {
                continue;
            }
            foreach ($class->fieldNames as $column => $field) {
                foreach ($this->tablesOf($class) as $table) {
                    $this->binding[Row::table($table)][Row::table((string) $column)] = Type::getType($class->fieldMappings[$field]->type)->getBindingType();
                }
            }
            foreach ($class->associationMappings as $field => $mapping) {
                if (!$mapping->isOwningSide()) {
                    continue;
                }
                $target = $em->getClassMetadata($mapping->targetEntity);
                if ($mapping->isManyToMany()) {
                    if ($class->isInheritedAssociation($field)) {
                        continue;
                    }
                    $join = $this->joinTable($class, $field);
                    foreach ([[$mapping->joinTable->joinColumns, $class], [$mapping->joinTable->inverseJoinColumns, $target]] as [$columns, $side]) {
                        $this->add($join, $columns, $side, true);
                    }
                    $this->tables[Row::table($join)] ??= ['sql' => $join, 'key' => [], 'version' => null];
                } elseif (!$class->isInheritedAssociation($field) || $class->isInheritanceTypeSingleTable()) {
                    $this->add($this->table($class), $mapping->joinColumns, $target, false);
                }
            }
        }
        $this->keys = array_values(array_unique($this->keys, \SORT_REGULAR));
    }

    /** @param iterable<object> $columns */
    private function add(string $table, iterable $columns, ClassMetadata $target, bool $join): void
    {
        $map = [];
        $onDelete = null;
        foreach ($columns as $column) {
            $map[$this->joinColumn($column, $target)] = $column->referencedColumnName;
            $onDelete = $column->onDelete ?? $onDelete;
            $this->binding[Row::table($table)][Row::table($column->name)] = $this->bindingOf($target, $column->referencedColumnName);
        }
        $defining = $target;
        $field = $target->fieldNames[array_values($map)[0]] ?? null;
        if (null !== $field && $target->isInheritedField($field)) {
            $defining = $this->em->getClassMetadata($target->fieldMappings[$field]->inherited ?? $target->name);
        }
        $this->keys[] = ['table' => $table, 'columns' => $map, 'target' => Row::table($this->table($defining)), 'onDelete' => null === $onDelete ? null : strtoupper($onDelete), 'join' => $join];
    }

    private function bindingOf(ClassMetadata $class, string $column): ParameterType
    {
        if (isset($class->fieldNames[$column])) {
            return Type::getType($class->fieldMappings[$class->fieldNames[$column]]->type)->getBindingType();
        }
        foreach ($class->identifier as $field) {
            foreach (isset($class->associationMappings[$field]) ? $class->associationMappings[$field]->joinColumns : [] as $join) {
                if ($join->name === $column) {
                    return $this->bindingOf($this->em->getClassMetadata($class->associationMappings[$field]->targetEntity), $join->referencedColumnName);
                }
            }
        }

        return ParameterType::STRING;
    }

    /** How to bind bytes to this column. A column the mapping does not know gets them as a file. */
    public function binding(string $table, string $column): ParameterType
    {
        return $this->binding[Row::table($table)][Row::table($column)] ?? ParameterType::LARGE_OBJECT;
    }

    private function column(ClassMetadata $class, string $field): string
    {
        return $this->em->getConfiguration()->getQuoteStrategy()->getColumnName($field, $class, $this->em->getConnection()->getDatabasePlatform());
    }

    private function joinColumn(object $column, ClassMetadata $class): string
    {
        return $this->em->getConfiguration()->getQuoteStrategy()->getJoinColumnName($column, $class, $this->em->getConnection()->getDatabasePlatform());
    }

    public function table(ClassMetadata $class): string
    {
        return $this->em->getConfiguration()->getQuoteStrategy()->getTableName($class, $this->em->getConnection()->getDatabasePlatform());
    }

    public function joinTable(ClassMetadata $class, string $field): string
    {
        return $this->em->getConfiguration()->getQuoteStrategy()->getJoinTableName($class->associationMappings[$field], $class, $this->em->getConnection()->getDatabasePlatform());
    }

    /** @return list<string> the tables of an entity, the root's first (joined inheritance) */
    public function tablesOf(ClassMetadata $class): array
    {
        $tables = [];
        foreach ([...array_reverse($class->isInheritanceTypeJoined() ? $class->parentClasses : []), $class->name] as $name) {
            $tables[] = $this->table($this->em->getClassMetadata($name));
        }

        return array_values(array_unique($tables));
    }

    /** The tables of the database that no entity describes: their key, their foreign keys. Read once, when a query writes to one of them. */
    public function learn(): void
    {
        if ($this->learned) {
            return;
        }
        $this->learned = true;
        $c = $this->em->getConnection();
        $platform = $c->getDatabasePlatform();
        $schema = $c->createSchemaManager();
        if (!method_exists($schema, 'introspectTables')) {
            return; // an older DBAL: such a table is mentioned, not recorded
        }
        foreach ($schema->introspectTables() as $table) {
            $sql = $table->getObjectName()->getUnqualifiedName()->toSQL($platform);
            if (null !== $table->getObjectName()->getQualifier() && 'public' !== $table->getObjectName()->getQualifier()->getValue()) {
                $sql = $table->getObjectName()->toSQL($platform);
            }
            if ($this->knows($sql)) {
                continue;
            }
            $names = static fn (iterable $columns): array => array_map(static fn ($n): string => $n->toSQL($platform), [...$columns]);
            $this->tables[Row::table($sql)] = ['sql' => $sql, 'key' => $names($table->getPrimaryKeyConstraint()?->getColumnNames() ?? []), 'version' => null];
            foreach ($table->getForeignKeys() as $key) {
                $this->keys[] = [
                    'table' => $sql, 'columns' => array_combine($names($key->getReferencingColumnNames()), $names($key->getReferencedColumnNames())),
                    'target' => Row::table($key->getReferencedTableName()->getUnqualifiedName()->toSQL($platform)),
                    'onDelete' => str_replace('_', ' ', $key->getOnDeleteAction()->value), 'join' => false,
                ];
            }
        }
    }

    /** @return list<string> every table known, normalised */
    public function names(): array
    {
        return array_map('strval', array_keys($this->tables));
    }

    /** Whether the mapping has this table: an entity's, or the join table of a many-to-many relation. */
    public function knows(string $table): bool
    {
        return isset($this->tables[Row::table($table)]);
    }

    /** The table as Doctrine writes it, however a query wrote it. */
    public function sql(string $table): string
    {
        return $this->tables[Row::table($table)]['sql'];
    }

    /** @return list<string> */
    public function key(string $table): array
    {
        return $this->tables[Row::table($table)]['key'] ?? [];
    }

    public function version(string $table): ?string
    {
        return $this->tables[Row::table($table)]['version'] ?? null;
    }

    /** @return list<array{table: string, columns: array<string, string>, target: string, onDelete: ?string, join: bool}> the foreign keys that point at this table */
    public function pointingAt(string $table): array
    {
        return array_values(array_filter($this->keys, static fn (array $k): bool => $k['target'] === Row::table($table)));
    }

    /** @return list<string> */
    private function keyColumns(ClassMetadata $class): array
    {
        $columns = [];
        foreach ($class->identifier as $field) {
            if (isset($class->associationMappings[$field])) {
                foreach ($class->associationMappings[$field]->joinColumns as $column) {
                    $columns[] = $this->joinColumn($column, $class);
                }
            } else {
                $columns[] = $this->column($class, $field);
            }
        }

        return $columns;
    }

    /**
     * The key of an entity, as the database holds it.
     *
     * @return array<string, array{mixed, mixed}> column => [value, binding type]
     */
    public function keyOf(object $entity): array
    {
        $class = $this->em->getClassMetadata($entity::class);
        $platform = $this->em->getConnection()->getDatabasePlatform();
        $key = [];
        foreach ($class->identifier as $field) {
            $value = $class->getFieldValue($entity, $field);
            if (isset($class->associationMappings[$field])) {
                $target = $this->keyOf($value);
                foreach ($class->associationMappings[$field]->joinColumns as $column) {
                    $key[$this->joinColumn($column, $class)] = Row::pick($target, $column->referencedColumnName);
                }
                continue;
            }
            $type = Type::getType($class->fieldMappings[$field]->type);
            $key[$this->column($class, $field)] = [$type->convertToDatabaseValue($value, $platform), $type->getBindingType()];
        }

        return $key;
    }
}
