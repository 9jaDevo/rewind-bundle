<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests\App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Customer
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;
    #[ORM\Column(name: 'fullName')]
    public string $name = '';
    #[ORM\Column(nullable: true)]
    public ?string $email = null;
    #[ORM\Column]
    public bool $active = true;
    #[ORM\Column(name: '`order`')]
    public int $rank = 0;
    #[ORM\Column(type: 'decimal', precision: 10, scale: 2)]
    public string $credit = '0.00';
    #[ORM\Column(type: 'json')]
    public array $settings = [];
    #[ORM\Column(type: 'blob', nullable: true)]
    public mixed $photo = null;
    #[ORM\Column]
    public string $password = 'hash';
    #[ORM\Column(nullable: true)]
    public ?string $updatedAt = null;
    /** @var Collection<int, Tag> */
    #[ORM\ManyToMany(targetEntity: Tag::class, inversedBy: 'customers')]
    #[ORM\JoinTable(name: 'customer_tag'), ORM\InverseJoinColumn(name: 'tag_code', referencedColumnName: 'code')]
    public Collection $tags;

    public function __construct(string $name)
    {
        $this->name = $name;
        $this->tags = new ArrayCollection();
    }
}
