<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Tests\App;

use Acencyril\RewindBundle\Attribute\CannotUndo;
use Acencyril\RewindBundle\Attribute\UndoWith;
use Acencyril\RewindBundle\Tests\App\Entity\Customer;
use Acencyril\RewindBundle\Tests\App\Entity\Purchase;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('rename_customer', 'Renames a customer', method: 'rename')]
#[AsTool('delete_customer', 'Deletes a customer', method: 'delete')]
#[AsTool('refund', 'Refunds an order', method: 'refund')]
#[AsTool('send_email', 'Sends an email', method: 'email')]
#[AsTool('broken', 'Fails half way', method: 'broken')]
#[AsTool('read_customer', 'Reads a customer', method: 'read')]
class ShopTools
{
    /** @var list<string> what happened outside the database */
    public array $bank = [];
    public bool $bankIsDown = false;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    #[McpTool('mcp_rename_customer')]
    public function rename(int $id, string $name): string
    {
        $this->em->find(Customer::class, $id)->name = $name;
        $this->em->flush();

        return 'Renamed.';
    }

    public function delete(int $id): string
    {
        $this->em->remove($this->em->find(Customer::class, $id));
        $this->em->flush();

        return 'Deleted.';
    }

    /** @return array{reference: string} */
    #[UndoWith('cancelRefund')]
    public function refund(int $purchase, int $amount): array
    {
        $this->em->find(Purchase::class, $purchase)->status = 'refunded';
        $this->em->flush();
        $this->bank[] = "refund $amount";

        return ['reference' => 'R-'.$purchase];
    }

    /** @param array{reference: string} $result */
    public function cancelRefund(int $amount, array $result): void
    {
        if ($this->bankIsDown) {
            throw new \RuntimeException('bank unreachable');
        }
        $this->bank[] = "cancel {$result['reference']} $amount";
    }

    #[CannotUndo('The email has left.')]
    public function email(int $id): string
    {
        $this->em->find(Customer::class, $id)->settings = ['mailed' => true];
        $this->em->flush();

        return 'Sent.';
    }

    public function broken(int $id): string
    {
        $this->em->find(Customer::class, $id)->rank = 9;
        $this->em->flush();
        throw new \RuntimeException('network down');
    }

    public function read(int $id): string
    {
        return $this->em->find(Customer::class, $id)->name;
    }
}
