<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Its key is made of a relation and a number. */
#[ORM\Entity]
class Line
{
    #[ORM\ManyToOne, ORM\JoinColumn(name: 'tag_code', referencedColumnName: 'code', onDelete: 'SET NULL')]
    public ?Tag $tag = null;

    public function __construct(
        #[ORM\Id, ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] public Purchase $purchase,
        #[ORM\Id, ORM\Column] public int $number,
        #[ORM\Column] public string $label,
    ) {
    }
}
