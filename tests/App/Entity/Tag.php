<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests\App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Tag
{
    /** @var Collection<int, Customer> */
    #[ORM\ManyToMany(targetEntity: Customer::class, mappedBy: 'tags')]
    public Collection $customers;

    public function __construct(#[ORM\Id, ORM\Column(length: 20)] public string $code)
    {
        $this->customers = new ArrayCollection();
    }
}
