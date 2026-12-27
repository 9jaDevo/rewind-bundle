<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Integration;

use Acencyril\RewindBundle\Recorder;
use Symfony\AI\Agent\Toolbox\Event\ToolCallArgumentsResolved;
use Symfony\AI\Agent\Toolbox\Event\ToolCallFailed;
use Symfony\AI\Agent\Toolbox\Event\ToolCallSucceeded;

/** Symfony AI agents: a call is recorded from the moment its arguments are ready until it succeeds or fails. */
final class AgentToolCalls
{
    public function __construct(private readonly Recorder $recorder)
    {
    }

    public function start(ToolCallArgumentsResolved $event): void
    {
        $reference = $event->getDefinition()->getReference();
        ToolMethod::start($this->recorder, $event->getDefinition()->getName(), $event->getArguments(), $reference->getClass(), $reference->getMethod());
    }

    public function succeeded(ToolCallSucceeded $event): void
    {
        $this->end($event, 'ok', $event->getResult()->getResult());
    }

    public function failed(ToolCallFailed $event): void
    {
        $this->end($event, 'error');
    }

    /** A call refused before it started (its arguments did not fit) has nothing to end: the one running is another. */
    private function end(ToolCallSucceeded|ToolCallFailed $event, string $outcome, mixed $result = null): void
    {
        $running = $this->recorder->current();
        if (null !== $running && $running->tool === $event->getDefinition()->getName() && $running->arguments === $event->getArguments()) {
            $this->recorder->end($outcome, $result);
        }
    }
}
