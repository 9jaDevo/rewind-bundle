<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Integration;

use Acencyril\RewindBundle\ActionStore;
use Acencyril\RewindBundle\CurrentUser;
use Acencyril\RewindBundle\Rewind;
use Acencyril\RewindBundle\UndoRefused;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

/**
 * Lets the agent undo when it is asked to ("no, put it back"). Off by default. Only what was done for
 * the signed-in user: without one, both tools refuse.
 */
#[AsTool('list_recent_changes', description: 'Lists what was changed for this user by earlier tool calls and can be undone, newest first.', method: 'list')]
#[AsTool('undo_change', description: 'Undoes one earlier change, by its id from list_recent_changes. Only when the user asks for it.', method: 'undo')]
final class UndoTools
{
    public function __construct(private readonly ActionStore $store, private readonly Rewind $rewind, private readonly CurrentUser $user)
    {
    }

    /** @return list<array{id: string, tool: string, arguments: array<string, mixed>, at: string}>|string */
    public function list(): array|string
    {
        if (null === $user = $this->user->identifier()) {
            return 'Nobody is signed in: nothing can be undone from here.';
        }
        $changes = array_values(array_filter($this->store->latest(20, actor: $user, undoneToo: false), static fn ($a): bool => $a->isUndoable()));

        return [] === $changes ? 'Nothing to undo.' : array_map(static fn ($a): array => ['id' => $a->id, 'tool' => $a->tool, 'arguments' => $a->arguments, 'at' => $a->at->format('Y-m-d H:i')], $changes);
    }

    /** @param string $id The id of the change, from list_recent_changes */
    public function undo(string $id): string
    {
        $user = $this->user->identifier();
        $action = $this->store->get($id);
        // someone else's change answers like one that does not exist
        if (null === $user || null === $action || $action->actor !== $user) {
            return 'There is no such change for this user.';
        }
        try {
            $report = $this->rewind->undo($id);
        } catch (UndoRefused $e) {
            return $e->getMessage();
        }

        return trim('Undone. '.implode(' ', $report->notes));
    }
}
