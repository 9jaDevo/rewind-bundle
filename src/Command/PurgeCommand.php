<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Command;

use Acencyril\RewindBundle\ActionStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('rewind:purge', 'Forgets old actions: they can no longer be undone')]
final class PurgeCommand extends Command
{
    public function __construct(private readonly ActionStore $store, private readonly int $days = 30)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Keep this many days (by default, rewind.keep_days)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = $input->getOption('days') ?? $this->days;
        if (1 !== preg_match('/^\d+$/', (string) $days)) {
            (new SymfonyStyle($input, $output))->error('--days is a whole number.');

            return Command::INVALID;
        }
        $n = $this->store->purge(new \DateTimeImmutable('-'.(int) $days.' days'));
        (new SymfonyStyle($input, $output))->success(\sprintf('%d action(s) older than %d day(s) forgotten.', $n, $days));

        return Command::SUCCESS;
    }
}
