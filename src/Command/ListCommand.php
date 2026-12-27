<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Command;

use Acencyril\RewindBundle\ActionStore;
use Acencyril\RewindBundle\View\Diff;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('rewind:list', 'Lists what the agents did, or shows one action row by row')]
final class ListCommand extends Command
{
    /** @param list<string> $hidden */
    public function __construct(private readonly ActionStore $store, private readonly array $hidden = [])
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::OPTIONAL, 'One action, row by row')
            ->addOption('run', null, InputOption::VALUE_REQUIRED, 'Only this run')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Only what was done for this user')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'How many', '20');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (null !== $id = $input->getArgument('id')) {
            if (null === $action = $this->store->get($id)) {
                $io->error(\sprintf('No action "%s".', $id));

                return Command::FAILURE;
            }
            $io->title($action->tool.'  '.json_encode(Diff::arguments($action->arguments, $this->hidden), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
            foreach ($action->changes as $change) {
                $io->section($change->operation.' '.$change->describe());
                $io->table(['Column', 'Before', 'After'], Diff::rows($change, $this->hidden));
            }
            foreach ($action->notes() as $note) {
                $io->note($note);
            }

            return Command::SUCCESS;
        }
        $rows = [];
        foreach ($this->store->latest(max(1, (int) $input->getOption('limit')), $input->getOption('run'), $input->getOption('actor')) as $a) {
            $rows[] = [$a->id, $a->at->format('Y-m-d H:i:s'), $a->tool, $a->actor ?? '-', $a->run, $a->rows, match (true) {
                $a->isUndone() => 'undone',
                !$a->isUndoable() => 'cannot be undone',
                'error' === $a->outcome => 'failed, can be undone',
                default => 'can be undone',
            }];
        }
        [] === $rows ? $io->text('Nothing recorded yet.') : $io->table(['Id', 'When', 'Tool', 'For', 'Run', 'Rows', 'Undo'], $rows);

        return Command::SUCCESS;
    }
}
