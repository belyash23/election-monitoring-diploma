<?php

declare(strict_types=1);
namespace App\Sources\Controller;
use App\Identity\Entity\User;
use App\Sources\Service\SourceTagCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request,Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
final class TagController extends AbstractController
{
    #[Route('/source-tags', name:'app_source_tag_create', methods:['POST'])]
    public function create(Request $request, #[CurrentUser] User $user, SourceTagCatalog $tags): Response
    {
        if (!$this->isCsrfTokenValid('source_tag_create', $request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
        try { return $this->json(['value'=>$tags->add($user->getWorkspace()->getId(), $request->request->getString('name'))], 201); }
        catch (\InvalidArgumentException|\DomainException $error) { return $this->json(['error'=>$error->getMessage()],422); }
    }
}
