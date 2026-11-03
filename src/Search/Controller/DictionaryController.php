<?php

declare(strict_types=1);

namespace App\Search\Controller;

use App\Identity\Entity\User;
use App\Search\Entity\WatchAlias;
use App\Search\Entity\WatchEntity;
use App\Search\Form\WatchAliasType;
use App\Shared\Pagination\Page;
use App\Workspace\Repository\WorkspaceResources;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class DictionaryController extends AbstractController
{
    public function __construct(private WorkspaceResources $resources, private EntityManagerInterface $em, private \Symfony\Component\Form\FormFactoryInterface $forms) {}

    #[Route('/entities', name: 'app_entities', methods: ['GET'])]
    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $query = $this->resources->query(WatchEntity::class, $user->getWorkspace())->orderBy('r.id', 'DESC');
        $search = trim(mb_substr($request->query->getString('q'), 0, 200));
        if ($search !== '') { $query->andWhere('LOWER(r.name) LIKE :q')->setParameter('q', '%'.mb_strtolower($search).'%'); }
        return $this->render('search/index.html.twig', ['page' => new Page($query, $request->query->getInt('page', 1), Page::requestedSize($request))]);
    }

    #[Route('/entities/new', name: 'app_entity_new', methods: ['GET', 'POST'])]
    #[Route('/entities/{id}/edit', name: 'app_entity_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, #[CurrentUser] User $user, ?int $id = null): Response
    {
        $entity = $id !== null ? $this->resources->get(WatchEntity::class, $id, $user->getWorkspace()) : new WatchEntity($user->getWorkspace());
        $form = $this->createFormBuilder($entity)
            ->add('name', TextType::class, ['label' => 'Название'])
            ->add('description', TextareaType::class, ['label' => 'Описание', 'required' => false])
            ->add('active', CheckboxType::class, ['label' => 'Субъект включён', 'required' => false])->getForm();
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->em->persist($entity); $this->em->flush();
            $this->addFlash('success', 'Субъект сохранён. Добавьте ключевые слова и укажите, где их искать.');
            return $this->redirectToRoute('app_entity_show', ['id' => $entity->getId()], Response::HTTP_SEE_OTHER);
        }
        return $this->render('shared/form.html.twig', ['title' => $id === null ? 'Создать субъекта' : 'Настройки субъекта', 'form' => $form, 'back' => $this->generateUrl('app_entities')]);
    }

    #[Route('/entities/{id}', name: 'app_entity_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id, Request $request, #[CurrentUser] User $user): Response
    {
        $entity = $this->resources->get(WatchEntity::class, $id, $user->getWorkspace());
        $query = $this->resources->query(WatchAlias::class, $user->getWorkspace())->join('r.subscription', 's')->addSelect('s')->andWhere('r.entity = :entity')->setParameter('entity', $entity)->orderBy('r.id', 'ASC');
        $page=new Page($query,$request->query->getInt('page',1),Page::requestedSize($request)); $keywordForms=[];
        foreach ($page->items as $alias) { $keywordForms[$alias->getId()]=$this->forms->createNamed('keyword_'.$alias->getId(),WatchAliasType::class,$alias,['workspace'=>$user->getWorkspace(),'action'=>$this->generateUrl('app_alias_edit',['id'=>$alias->getId()])])->createView(); }
        $new=$this->forms->createNamed('keyword_new',WatchAliasType::class,new WatchAlias($entity),['workspace'=>$user->getWorkspace(),'action'=>$this->generateUrl('app_alias_new',['entityId'=>$id])]);
        return $this->render('search/show.html.twig',['entity'=>$entity,'page'=>$page,'keywordForms'=>$keywordForms,'newKeywordForm'=>$new->createView()]);
    }

    #[Route('/entities/{id}/delete', name: 'app_entity_delete', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function delete(int $id, Request $request, #[CurrentUser] User $user): Response
    {
        $entity = $this->resources->get(WatchEntity::class, $id, $user->getWorkspace());
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('entity_delete_'.$id, $request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
            $this->em->remove($entity); $this->em->flush();
            $this->addFlash('success', 'Субъект и его ключевые слова удалены.');
            return $this->redirectToRoute('app_entities', status: Response::HTTP_SEE_OTHER);
        }
        return $this->render('shared/delete.html.twig', ['title' => 'Удалить субъекта «'.$entity->getName().'»?', 'message' => 'Будут удалены его ключевые слова и поисковые привязки.', 'token' => 'entity_delete_'.$id, 'back' => $this->generateUrl('app_entity_show', ['id' => $id])]);
    }

    #[Route('/entities/{entityId}/aliases/new', name: 'app_alias_new', requirements: ['entityId' => '\d+'], methods: ['GET', 'POST'])]
    #[Route('/aliases/{id}/edit', name: 'app_alias_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function alias(Request $request, #[CurrentUser] User $user, ?int $entityId = null, ?int $id = null): Response
    {
        $workspace = $user->getWorkspace();
        $alias = $id !== null ? $this->resources->get(WatchAlias::class, $id, $workspace)
            : new WatchAlias($this->resources->get(WatchEntity::class, $entityId, $workspace));
        if ($request->isMethod('GET')) { return $this->redirectToRoute('app_entity_show',['id'=>$alias->getEntity()->getId(),'_fragment'=>$id===null?'keyword-new':'keyword-'.$id]); }
        $inlineName=$id===null?'keyword_new':'keyword_'.$id;
        $inline=$request->request->has($inlineName);
        $form=$inline?$this->forms->createNamed($inlineName,WatchAliasType::class,$alias,['workspace'=>$workspace]):$this->createForm(WatchAliasType::class,$alias,['workspace'=>$workspace]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->em->persist($alias); $this->em->flush();
            if ($request->isXmlHttpRequest() && $inline && $id!==null) { return $this->json(['saved'=>true,'id'=>$id]); }
            $this->addFlash('success', 'Ключевое слово и привязки сохранены.');
            return $this->redirectToRoute('app_entity_show', ['id' => $alias->getEntity()->getId()], Response::HTTP_SEE_OTHER);
        }
        if ($request->isXmlHttpRequest()) { $errors=[]; foreach ($form->getErrors(true) as $error) { $errors[]=$error->getMessage(); } return $this->json(['error'=>implode(' ',array_unique($errors))?:'Проверьте поля ключевого слова.'],422); }
        return $this->render('shared/form.html.twig', ['title' => $id === null ? 'Добавить ключевое слово' : 'Ключевое слово и привязки', 'subtitle' => $alias->getEntity()->getName(), 'form' => $form, 'back' => $this->generateUrl('app_entity_show', ['id' => $alias->getEntity()->getId()])]);
    }

    #[Route('/aliases/{id}/toggle', name: 'app_alias_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggleAlias(int $id, Request $request, #[CurrentUser] User $user): Response
    {
        $alias = $this->resources->get(WatchAlias::class, $id, $user->getWorkspace());
        if (!$this->isCsrfTokenValid('alias_toggle_'.$id, $request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
        $alias->setActive(!$alias->isActive()); $this->em->flush();
        return $this->redirectToRoute('app_entity_show', ['id' => $alias->getEntity()->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/aliases/{id}/delete', name: 'app_alias_delete', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function deleteAlias(int $id, Request $request, #[CurrentUser] User $user): Response
    {
        $alias = $this->resources->get(WatchAlias::class, $id, $user->getWorkspace());
        $entityId = $alias->getEntity()->getId();
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('alias_delete_'.$id, $request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
            $this->em->remove($alias); $this->em->flush();
            return $this->redirectToRoute('app_entity_show', ['id' => $entityId], Response::HTTP_SEE_OTHER);
        }
        return $this->render('shared/delete.html.twig', ['title' => 'Удалить ключевое слово «'.$alias->getExpression().'»?', 'message' => 'Будут удалены все привязки этого ключевого слова.', 'token' => 'alias_delete_'.$id, 'back' => $this->generateUrl('app_entity_show', ['id' => $entityId])]);
    }
}
