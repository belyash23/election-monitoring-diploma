<?php

declare(strict_types=1);

namespace App\Workspace\Controller;

use App\Identity\Entity\User;
use App\Workspace\Repository\WorkspaceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class WorkspaceController extends AbstractController
{
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function home(#[CurrentUser] User $user): Response
    {
        return $this->redirectToRoute('app_publications');
    }

}
