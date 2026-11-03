<?php

declare(strict_types=1);

namespace App\Sources\Controller;

use App\Identity\Entity\User;
use App\Integration\Service\IntegrationControl;
use App\Integration\Service\SearchPlanner;
use App\Search\Service\ActiveSearchResolver;
use App\Shared\Pagination\Page;
use App\Sources\Entity\SourceGroup;
use App\Sources\Entity\UserSource;
use App\Sources\Form\SourceInput;
use App\Sources\Form\SourceInputType;
use App\Sources\Service\SourceRegistry;
use App\Workspace\Repository\WorkspaceResources;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class SourceController extends AbstractController
{
    public function __construct(private WorkspaceResources $resources, private EntityManagerInterface $em, private SourceRegistry $registry) {}

    #[Route('/sources', name: 'app_sources', methods: ['GET'])]
    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $workspace = $user->getWorkspace();
        $query = $this->resources->query(UserSource::class, $workspace)->join('r.source', 'technical')->addSelect('technical')->orderBy('r.id', 'DESC');
        $search = trim(mb_substr($request->query->getString('q'), 0, 200));
        if ($search !== '') { $query->andWhere('(LOWER(r.name) LIKE :q OR LOWER(technical.url) LIKE :q)')->setParameter('q', '%'.mb_strtolower($search).'%'); }
        $groups=\App\Shared\Filter\Selections::values($request->query->all()['group']??[],true);
        $types=\App\Shared\Filter\Selections::values($request->query->all()['type']??[]);
        $tags=\App\Shared\Filter\Selections::values($request->query->all()['tag']??[]);
        if ($groups) {
            $owned=(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM source_groups WHERE workspace_id=:workspace AND id IN (:ids)',['workspace'=>$workspace->getId(),'ids'=>$groups],['ids'=>\Doctrine\DBAL\ArrayParameterType::INTEGER]);
            if ($owned!==count($groups)) { throw $this->createNotFoundException(); }
            $ids=$this->em->getConnection()->fetchFirstColumn('SELECT DISTINCT user_source_id FROM source_group_members m JOIN user_sources us ON us.id=m.user_source_id WHERE us.workspace_id=:workspace AND m.source_group_id IN (:groups)',['workspace'=>$workspace->getId(),'groups'=>$groups],['groups'=>\Doctrine\DBAL\ArrayParameterType::INTEGER]);
            $query->andWhere('r.id IN (:groupSources)')->setParameter('groupSources',$ids?:[0]);
        }
        if ($types) { $query->andWhere('LOWER(r.type) IN (:types)')->setParameter('types',array_map('mb_strtolower',$types)); }
        if ($tags) { $ids=$this->em->getConnection()->fetchFirstColumn('SELECT id FROM user_sources WHERE workspace_id=:workspace AND EXISTS (SELECT 1 FROM jsonb_array_elements_text(tags) tag WHERE LOWER(tag) IN (:tags))',['workspace'=>$workspace->getId(),'tags'=>array_map('mb_strtolower',$tags)],['tags'=>\Doctrine\DBAL\ArrayParameterType::STRING]); $query->andWhere('r.id IN (:tagSources)')->setParameter('tagSources',$ids?:[0]); }
        $state=$request->query->getString('state');
        if ($state==='paused') { $query->andWhere('r.monitoringEnabled = false'); }
        elseif ($state==='unavailable') { $query->andWhere("r.monitoringEnabled = true AND r.technicalStatus IN ('error','access_denied','unavailable')"); }
        elseif ($state==='active') { $query->andWhere("r.monitoringEnabled = true AND r.technicalStatus NOT IN ('error','access_denied','unavailable')"); }
        $enabled = $request->query->getString('enabled');
        if (in_array($enabled, ['yes', 'no'], true)) { $query->andWhere('r.monitoringEnabled = :enabled')->setParameter('enabled', $enabled === 'yes'); }
        return $this->render('sources/index.html.twig', ['page' => new Page($query, $request->query->getInt('page', 1), Page::requestedSize($request)),
            'selectedGroups'=>$groups,'selectedTypes'=>$types,'selectedTags'=>$tags,
            'tags' => (new \App\Sources\Service\SourceTagCatalog($this->em->getConnection()))->choices($workspace->getId()),
            'types' => $this->em->getConnection()->fetchFirstColumn("SELECT DISTINCT type FROM user_sources WHERE workspace_id=:workspace AND type<>'' ORDER BY type", ['workspace'=>$workspace->getId()]),
            'groups' => $this->resources->query(SourceGroup::class, $workspace)->orderBy('r.name', 'ASC')->getQuery()->getResult()]);
    }

    #[Route('/sources/new', name: 'app_source_new', methods: ['GET', 'POST'])]
    public function create(Request $request, #[CurrentUser] User $user): Response
    {
        $input = new SourceInput();
        $form = $this->createForm(SourceInputType::class, $input, ['workspace' => $user->getWorkspace()]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if ($this->registry->add($user->getWorkspace(), $input)) {
                $this->addFlash('success', 'Источник добавлен.');
                return $this->redirectToRoute('app_sources', status: Response::HTTP_SEE_OTHER);
            }
            $form->get('url')->addError(new FormError('Это сообщество уже есть в вашем реестре.'));
        }
        return $this->render('shared/form.html.twig', ['title' => 'Добавить источник', 'form' => $form, 'back' => $this->generateUrl('app_sources')]);
    }

    #[Route('/sources/{id}', name: 'app_source_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id, #[CurrentUser] User $user, ActiveSearchResolver $searches): Response
    {
        $source = $this->resources->get(UserSource::class, $id, $user->getWorkspace());
        return $this->render('sources/show.html.twig', ['entry'=>$source,'aliases'=>$searches->forSourceId($id,false)]);
    }

    #[Route('/sources/{id}/check', name: 'app_source_check', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function check(int $id, Request $request, #[CurrentUser] User $user, IntegrationControl $integration, SearchPlanner $planner): Response
    {
        $source = $this->resources->get(UserSource::class, $id, $user->getWorkspace());
        if (!$this->isCsrfTokenValid('source_check_'.$id, $request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
        if (!$integration->ready()) { $this->addFlash('warning', 'Интеграция VK пока не включена администратором.'); }
        elseif (!$source->isMonitoringEnabled()) { $this->addFlash('warning', 'Сначала включите мониторинг источника.'); }
        else { $planner->request($id); $this->addFlash('success', 'Проверка запланирована. Повторное нажатие не создаёт дубликат активного задания.'); }
        return $this->redirectToRoute('app_source_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route('/sources/{id}/edit', name: 'app_source_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request, #[CurrentUser] User $user): Response
    {
        $source = $this->resources->get(UserSource::class, $id, $user->getWorkspace());
        $input = SourceInput::fromSource($source);
        $form = $this->createForm(SourceInputType::class, $input, ['workspace' => $user->getWorkspace(), 'editing' => true]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->registry->update($source, $input);
            $this->addFlash('success', 'Источник сохранён.');
            return $this->redirectToRoute('app_source_show', ['id' => $id], Response::HTTP_SEE_OTHER);
        }
        return $this->render('shared/form.html.twig', ['title' => 'Настройки источника', 'form' => $form, 'back' => $this->generateUrl('app_source_show', ['id' => $id])]);
    }

    #[Route('/sources/{id}/toggle', name: 'app_source_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggle(int $id, Request $request, #[CurrentUser] User $user): Response
    {
        $source = $this->resources->get(UserSource::class, $id, $user->getWorkspace());
        if (!$this->isCsrfTokenValid('source_toggle_'.$id, $request->request->getString('_token'))) { throw $this->createAccessDeniedException('Недействительный CSRF-токен.'); }
        $source->setMonitoringEnabled(!$source->isMonitoringEnabled());
        $this->em->flush();
        return $this->redirectToRoute('app_source_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route('/sources/{id}/delete', name: 'app_source_delete', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function delete(int $id, Request $request, #[CurrentUser] User $user): Response
    {
        $source = $this->resources->get(UserSource::class, $id, $user->getWorkspace());
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('source_delete_'.$id, $request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
            $this->em->remove($source); $this->em->flush();
            $this->addFlash('success', 'Источник удалён из вашего реестра.');
            return $this->redirectToRoute('app_sources', status: Response::HTTP_SEE_OTHER);
        }
        return $this->render('shared/delete.html.twig', ['title' => 'Удалить источник «'.$source->getName().'»?', 'message' => 'Он будет удалён из ваших групп и прямых поисковых привязок. Реестры других пользователей сохранятся.', 'token' => 'source_delete_'.$id, 'back' => $this->generateUrl('app_source_show', ['id' => $id])]);
    }
}
