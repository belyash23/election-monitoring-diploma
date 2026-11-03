<?php

declare(strict_types=1);

namespace App\Sources\Controller;

use App\Identity\Entity\User;
use App\Shared\Pagination\Page;
use App\Sources\Entity\SourceGroup;
use App\Sources\Entity\UserSource;
use App\Workspace\Repository\WorkspaceResources;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class GroupController extends AbstractController
{
    public function __construct(private WorkspaceResources $resources, private EntityManagerInterface $em) {}

    #[Route('/source-groups', name: 'app_source_groups', methods: ['GET'])]
    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        return $this->render('sources/groups.html.twig', ['page' => new Page($this->resources->query(SourceGroup::class, $user->getWorkspace())->orderBy('r.name', 'ASC'), $request->query->getInt('page', 1), Page::requestedSize($request))]);
    }

    #[Route('/source-groups/new', name: 'app_source_group_new', methods: ['GET', 'POST'])]
    #[Route('/source-groups/{id}/edit', name: 'app_source_group_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, #[CurrentUser] User $user, ?int $id = null): Response
    {
        $workspace = $user->getWorkspace();
        $group = $id !== null ? $this->resources->get(SourceGroup::class, $id, $workspace) : new SourceGroup($workspace);
        $existing = $group->getMembers()->toArray();
        $form = $this->createFormBuilder($group)->add('name', TextType::class, ['label' => 'Название группы'])
            ->add('members', EntityType::class, ['label' => 'Источники в группе', 'class' => UserSource::class, 'choice_label' => 'name', 'mapped' => false, 'multiple' => true, 'required' => false, 'data' => $existing,
                'query_builder' => fn (EntityRepository $repo) => $repo->createQueryBuilder('s')->join('s.source', 'technical')->addSelect('technical')->where('s.workspace = :workspace')->setParameter('workspace', $workspace)->orderBy('s.id', 'DESC')])->getForm();
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $selected = $form->get('members')->getData();
            foreach ($existing as $source) { $source->removeGroup($group); }
            foreach ($selected as $source) { $source->addGroup($group); }
            $this->em->persist($group); $this->em->flush();
            $this->addFlash('success', 'Группа сохранена.');
            return $this->redirectToRoute('app_source_groups', status: Response::HTTP_SEE_OTHER);
        }
        return $this->render('shared/form.html.twig', ['title' => $id === null ? 'Создать группу' : 'Настройки группы', 'form' => $form, 'back' => $this->generateUrl('app_source_groups')]);
    }

    #[Route('/source-groups/{id}/delete', name: 'app_source_group_delete', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function delete(int $id, Request $request, #[CurrentUser] User $user): Response
    {
        $group = $this->resources->get(SourceGroup::class, $id, $user->getWorkspace());
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('group_delete_'.$id, $request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
            $this->em->remove($group); $this->em->flush();
            $this->addFlash('success', 'Группа удалена. Источники остались в реестре.');
            return $this->redirectToRoute('app_source_groups', status: Response::HTTP_SEE_OTHER);
        }
        return $this->render('shared/delete.html.twig', ['title' => 'Удалить группу «'.$group->getName().'»?', 'message' => 'Источники сохранятся. Привязки поиска к этой группе будут удалены.', 'token' => 'group_delete_'.$id, 'back' => $this->generateUrl('app_source_groups')]);
    }
}
