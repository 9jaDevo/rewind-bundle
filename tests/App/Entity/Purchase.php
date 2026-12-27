<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Purchase
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;
    #[ORM\Version, ORM\Column(type: 'integer')]
    public int $version = 1;
    #[ORM\Column]
    public string $status = 'paid';

    /** removed by the database itself with its customer: Doctrine is not told */
    public function __construct(#[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] public Customer $customer, #[ORM\Column] public int $amount)
    {
    }
}
