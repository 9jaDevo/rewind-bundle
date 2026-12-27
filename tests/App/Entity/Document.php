<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity, ORM\InheritanceType('JOINED'), ORM\DiscriminatorColumn(name: 'kind', type: 'string'), ORM\DiscriminatorMap(['document' => Document::class, 'contract' => Contract::class])]
class Document
{
    #[ORM\Id, ORM\Column(type: 'uuid')]
    public Uuid $id;

    public function __construct(#[ORM\Column] public string $title)
    {
        $this->id = Uuid::v7();
    }
}
