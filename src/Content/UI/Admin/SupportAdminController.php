<?php

declare(strict_types=1);

namespace App\Content\UI\Admin;

use App\Content\Application\Contact\ContactRuleViolation;
use App\Content\Application\Support\ChangeContactMessageStatus;
use App\Content\Application\Support\ContactInbox;
use App\Content\Application\Support\ContactInboxPage;
use App\Content\Application\Support\ContactThread;
use App\Content\Application\Support\ContactThreadView;
use App\Content\Application\Support\ReplyToContactMessage;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Bus\QueryBus;
use App\Shared\Application\Security\CurrentAdministrator;
use App\Shared\Application\Storage\FileReader;
use App\Shared\Application\Storage\StoredFileNotFound;
use App\Shared\UI\Http\RequestValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Back-office « Messages de contact » (module support) : messages du formulaire de contact (P16) lus et traités sans
 * passer par la boîte e-mail. Liste filtrée (statut, recherche), message complet avec pièce jointe analysée, réponse
 * envoyée par e-mail à l'expéditeur (E-93) et historisée, clôture / réouverture. Pastille du menu : messages nouveaux.
 */
#[Route('/admin/messages-contact')]
final class SupportAdminController extends AbstractController
{
    private const string UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    private const int PER_PAGE = 25;

    public function __construct(private readonly QueryBus $queries, private readonly CommandBus $commands, private readonly CurrentAdministrator $admin)
    {
    }

    #[Route('', name: 'admin_support', methods: ['GET'])]
    #[IsGranted('admin.support.view')]
    public function index(Request $request): Response
    {
        $filters = ['statut' => $request->query->getString('statut', 'new'), 'q' => mb_substr(trim($request->query->getString('q')), 0, 100)];
        $status = \in_array($filters['statut'], ChangeContactMessageStatus::STATUSES, true) ? $filters['statut'] : null;
        $filters['statut'] = $status ?? 'tous';
        $page = $this->queries->ask(new ContactInbox($status, $filters['q'], max(1, RequestValue::int($request->query, 'page', 1)), self::PER_PAGE));
        \assert($page instanceof ContactInboxPage);
        $selected = $request->query->getString('message');
        $thread = '' === $selected ? null : $this->queries->ask(new ContactThread($selected));

        return $this->render('admin/support/index.html.twig', [
            'page' => $page,
            'filters' => $filters,
            'thread' => $thread instanceof ContactThreadView ? $thread : null,
        ], new Response(status: '' !== $selected && !$thread instanceof ContactThreadView ? Response::HTTP_NOT_FOUND : Response::HTTP_OK));
    }

    #[Route('/{id}/repondre', name: 'admin_support_reply', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[IsGranted('admin.support.edit')]
    public function reply(Request $request, string $id): Response
    {
        $this->assertCsrf($request, $id);
        $adminId = $this->admin->id() ?? throw new AccessDeniedHttpException();
        try {
            $this->commands->dispatch(new ReplyToContactMessage($id, $adminId, $this->admin->name() ?? 'Support TrouveMoi', $request->request->getString('body'), $request->getClientIp()));
            $this->addFlash('success', 'Réponse envoyée par e-mail à l’expéditeur : le message passe en « Répondu ».');
        } catch (ContactRuleViolation $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->back($request, $id);
    }

    #[Route('/{id}/statut', name: 'admin_support_status', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[IsGranted('admin.support.edit')]
    public function status(Request $request, string $id): Response
    {
        $this->assertCsrf($request, $id);
        $adminId = $this->admin->id() ?? throw new AccessDeniedHttpException();
        $status = $request->request->getString('status');
        try {
            $this->commands->dispatch(new ChangeContactMessageStatus($id, $status, $adminId, $request->getClientIp()));
            $this->addFlash('success', 'closed' === $status ? 'Message clôturé.' : 'Message rouvert : il repasse dans les messages à traiter.');
        } catch (ContactRuleViolation $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->back($request, $id);
    }

    /** Pièce jointe du message, une fois analysée (antivirus) ; lecture journalisée. */
    #[Route('/{id}/piece-jointe', name: 'admin_support_attachment', requirements: ['id' => self::UUID], methods: ['GET'])]
    #[IsGranted('admin.support.view')]
    public function attachment(Request $request, string $id, FileReader $files): Response
    {
        $thread = $this->queries->ask(new ContactThread($id));
        $fileId = $thread instanceof ContactThreadView ? $thread->message->attachmentFileId : null;
        if (null === $fileId) {
            throw $this->createNotFoundException();
        }
        try {
            $file = $files->available($fileId);
            $stream = $files->openForActor($fileId, 'admin', $this->admin->id(), $request->getClientIp());
        } catch (StoredFileNotFound) {
            throw $this->createNotFoundException('Pièce jointe indisponible (analyse en cours ou refusée).');
        }

        return new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, Response::HTTP_OK, [
            'Content-Type' => $file->type->value,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $file->downloadName()),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function assertCsrf(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid('admin_support_'.$id, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Jeton CSRF invalide.');
        }
    }

    private function back(Request $request, string $id): Response
    {
        $statut = $request->request->getString('statut', 'new');

        return $this->redirectToRoute('admin_support', ['statut' => $statut, 'q' => $request->request->getString('q') ?: null, 'message' => $id], Response::HTTP_SEE_OTHER);
    }
}
