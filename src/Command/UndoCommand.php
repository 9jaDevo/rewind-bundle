<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Command;

use Acencyril\RewindBundle\Rewind;
use Acencyril\RewindBundle\UndoRefused;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('rewind:undo', 'Undoes what one tool call changed, or a whole run')]
final class UndoCommand extends Command
{
    public function __construct(private readonly Rewind $rewind)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::OPTIONAL, 'The action, from rewind:list')
            ->addOption('run', null, InputOption::VALUE_REQUIRED, 'Every action of this run, from the last to the first')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check that it would work, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        [$id, $run, $dry] = [$input->getArgument('id'), $input->getOption('run'), (bool) $input->getOption('dry-run')];
        if ((null === $id) === (null === $run)) {
            $io->error('Give an action, or --run=…');

            return Command::INVALID;
        }
        try {
            $report = null !== $id ? $this->rewind->undo($id, $dry, 'console') : $this->rewind->undoRun($run, $dry, 'console');
        } catch (UndoRefused $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->success(\sprintf($dry ? 'It would work: %d action(s), %d row(s). Nothing was changed.' : 'Undone: %d action(s), %d row(s).', \count($report->actions), $report->rows));
        foreach ($report->notes as $note) {
            $io->note($note);
        }

        return Command::SUCCESS;
    }
}
