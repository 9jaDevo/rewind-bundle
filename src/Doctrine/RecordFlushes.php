<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Doctrine;

use Acencyril\RewindBundle\ActionStore;
use Acencyril\RewindBundle\Recorder;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;

/** Doctrine's side: what a flush is about to write, and Rewind's two tables in the application's schema. */
final class RecordFlushes
{
    public function __construct(private readonly Recorder $recorder, private readonly ActionStore $store)
    {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        $this->recorder->beforeFlush($event->getObjectManager());
    }

    public function postPersist(PostPersistEventArgs $event): void
    {
        $this->recorder->inserted($event->getObject());
    }

    public function postRemove(PostRemoveEventArgs $event): void
    {
        $this->recorder->removed($event->getObject());
    }

    /** Inside a transaction of the application, Doctrine's own commit is not the real one: recorded here, in that same transaction. */
    public function postFlush(): void
    {
        $this->recorder->beforeCommit();
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        if ($event->getEntityManager()->getConnection() === $this->store->connection()) {
            ActionStore::addTo($event->getSchema());
        }
    }
}
