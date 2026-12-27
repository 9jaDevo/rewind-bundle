<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Contract extends Document
{
    #[ORM\Column]
    public string $party = '';
}
