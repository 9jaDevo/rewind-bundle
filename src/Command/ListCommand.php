<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Command;

use Acencyril\RewindBundle\ActionStore;
use Acencyril\RewindBundle\Change;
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
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'How many', '20')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Table or JSON', 'table');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $format = $input->getOption('format');
        if (!\in_array($format, ['table', 'json'], true)) {
            $io->error('Format must be "table" or "json".');

            return Command::INVALID;
        }
        if (null !== $id = $input->getArgument('id')) {
            if (null === $action = $this->store->get($id)) {
                $io->error(\sprintf('No action "%s".', $id));

                return Command::FAILURE;
            }
            if ('json' === $format) {
                $this->writeJson($output, [
                    'id' => $action->id,
                    'tool' => $action->tool,
                    'arguments' => Diff::arguments($action->arguments, $this->hidden),
                    'changes' => array_map(fn (Change $change): array => [
                        'operation' => $change->operation,
                        'table' => $change->table,
                        'key' => Diff::arguments($change->key, $this->hidden),
                        'rows' => array_map(static fn (array $row): array => ['column' => $row[0], 'before' => $row[1], 'after' => $row[2]], Diff::rows($change, $this->hidden)),
                    ], $action->changes),
                    'notes' => $action->notes(),
                ]);

                return Command::SUCCESS;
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
            $rows[] = [
                'id' => $a->id,
                'at' => $a->at->format('Y-m-d H:i:s'),
                'tool' => $a->tool,
                'actor' => 'json' === $format ? $a->actor : ($a->actor ?? '-'),
                'run' => $a->run,
                'rows' => $a->rows,
                'undo' => match (true) {
                    $a->isUndone() => 'undone',
                    !$a->isUndoable() => 'cannot be undone',
                    'error' === $a->outcome => 'failed, can be undone',
                    default => 'can be undone',
                },
            ];
        }
        if ('json' === $format) {
            $this->writeJson($output, $rows);
        } else {
            [] === $rows ? $io->text('Nothing recorded yet.') : $io->table(['Id', 'When', 'Tool', 'For', 'Run', 'Rows', 'Undo'], array_map('array_values', $rows));
        }

        return Command::SUCCESS;
    }

    /** @param array<mixed> $data */
    private function writeJson(OutputInterface $output, array $data): void
    {
        $output->writeln(json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
    }
}
