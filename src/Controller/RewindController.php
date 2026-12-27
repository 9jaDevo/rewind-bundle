<?php

declare(strict_types=1);

namespace Acencyril\RewindBundle\Controller;

use Acencyril\RewindBundle\ActionStore;
use Acencyril\RewindBundle\Rewind;
use Acencyril\RewindBundle\UndoRefused;
use Acencyril\RewindBundle\View\Diff;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

/** The undo page: what the agents did, row by row, with a button. */
final class RewindController
{
    /** @param list<string> $hidden */
    public function __construct(
        private readonly ActionStore $store,
        private readonly Rewind $rewind,
        private readonly ?Environment $twig,
        private readonly ?AuthorizationCheckerInterface $auth,
        private readonly ?CsrfTokenManagerInterface $csrf,
        private readonly ?UrlGeneratorInterface $urls,
        private readonly string $role,
        private readonly array $hidden = [],
    ) {
    }

    public function index(Request $request): Response
    {
        $this->check();
        $actions = [];
        foreach ($this->store->latest(50, $request->query->getString('run') ?: null) as $summary) {
            $action = $this->store->get($summary->id) ?? $summary;
            $actions[] = [
                'action' => $action,
                'arguments' => Diff::arguments($action->arguments, $this->hidden),
                'changes' => array_map(fn ($c): array => ['change' => $c, 'rows' => Diff::rows($c, $this->hidden)], \array_slice($action->changes, 0, 20)),
                'more' => max(0, \count($action->changes) - 20),
            ];
        }

        return $this->private(new Response((string) $this->twig?->render('@Rewind/index.html.twig', ['actions' => $actions, 'run' => $request->query->getString('run') ?: null])));
    }

    public function undo(Request $request, string $id): Response
    {
        $this->check();
        $this->csrfCheck($request);

        return $this->answer($request, fn () => $this->rewind->undo($id), $id);
    }

    public function undoRun(Request $request): Response
    {
        $this->check();
        $this->csrfCheck($request);

        return $this->answer($request, fn () => $this->rewind->undoRun($request->request->getString('run')));
    }

    private function answer(Request $request, \Closure $undo, ?string $id = null): Response
    {
        try {
            $report = $undo();
            [$type, $message] = ['done', trim(\sprintf('Undone: %d row(s) put back. %s', $report->rows, implode(' ', $report->notes)))];
        } catch (UndoRefused $e) {
            [$type, $message] = ['refused', $e->getMessage()];
        }
        if ($request->hasSession()) {
            $request->getSession()->getFlashBag()->add('rewind_'.$type, $message);
        }

        return $this->private(new RedirectResponse($this->urls?->generate('rewind_index').(null === $id ? '' : '#a-'.$id), 303));
    }

    private function csrfCheck(Request $request): void
    {
        if (null === $this->csrf || !$this->csrf->isTokenValid(new CsrfToken('rewind', (string) $request->request->get('_token')))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    private function check(): void
    {
        if (null === $this->twig || null === $this->auth || null === $this->urls) {
            throw new NotFoundHttpException();
        }
        try {
            $ok = $this->auth->isGranted($this->role);
        } catch (\Throwable) {
            $ok = false;
        }
        if (!$ok) {
            throw new AccessDeniedHttpException();
        }
    }

    private function private(Response $r): Response
    {
        $r->headers->set('Cache-Control', 'no-store, private');
        $r->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $r;
    }
}
