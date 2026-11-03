<?php

declare(strict_types=1);
namespace App\Crm\Controller;

use App\Crm\Service\ClusterActions;
use App\Crm\Service\MaterialActions;
use App\Crm\Service\MaterialFeed;
use App\Identity\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Validator\Constraints as Assert;

final class CrmController extends AbstractController
{
    public function __construct(private Connection $db, private MaterialActions $actions, private ClusterActions $clusters, private MaterialFeed $feed) {}

    #[Route('/crm/{kind}/{id}/action', name: 'app_material_action', requirements: ['kind' => 'post|cluster', 'id' => '\d+'], methods: ['POST'])]
    public function action(string $kind, int $id, Request $request, #[CurrentUser] User $user): Response
    {
        $workspace = $user->getWorkspace()->getId();
        $this->actions->target($workspace, $kind, $id);
        $this->csrf($request, 'crm_'.$kind.'_'.$id);
        $destination = $id;
        try {
            $action = $request->request->getString('action');
            $ids = $request->request->all('posts');
            foreach ($ids as $value) { if (!is_scalar($value) || !ctype_digit((string) $value)) { throw new \DomainException('Некорректная публикация.'); } }
            $target = $request->request->getInt('target');
            if ($action === 'status') { $this->actions->status($workspace, $kind, $id, $request->request->getString('status')); }
            elseif ($action === 'results') { $this->actions->results($workspace,$kind,$id,$request->request->all('results')); }
            elseif ($action === 'review') { $this->actions->status($workspace,$kind,$id,$request->request->getString('status'),$request->request->all('results')); }
            elseif ($action === 'notes') { $this->actions->notes($workspace,$kind,$id,$request->request->getString('notes'),$request->request->getInt('revision')); }
            elseif ($kind === 'cluster' && $action === 'edit') { $this->actions->editCluster($user->getWorkspace(),$id,$request->request->getString('title'),$request->request->getString('text'),$request->request->getInt('text_source')?:null,$request->request->getBoolean('reset_text')); }
            elseif ($action === 'entry') { if ($request->request->getString('entry_kind') !== 'comment') { throw new \DomainException('Доступны только комментарии.'); } $this->actions->writeEntry($workspace, $request->request->getString('entry_kind'), $kind, $id, $request->request->getString('body')); }
            elseif ($kind === 'post') {
                if ($action === 'create') { $destination = $this->clusters->create($workspace, [$id]); $kind = 'cluster'; }
                elseif ($action === 'move') { $this->clusters->move($workspace, [$id], $target > 0 ? $target : null); }
                else { throw new \DomainException('Неизвестное действие.'); }
            } else {
                if ($action === 'create') {
                    $members = array_map('intval', $ids);
                    foreach ($members as $member) { if ($this->actions->target($workspace, 'post', $member)['cluster_id'] !== $id) { throw new \DomainException('Выбрана публикация другого кластера.'); } }
                    $destination = $this->clusters->create($workspace, $members);
                } elseif ($action === 'move') {
                    foreach ($ids as $member) { if ($this->actions->target($workspace, 'post', (int) $member)['cluster_id'] !== $id) { throw new \DomainException('Выбрана публикация другого кластера.'); } }
                    $this->clusters->move($workspace, $ids, $target > 0 ? $target : null);
                } elseif ($action === 'merge') { $this->clusters->merge($workspace, $id, $target); $destination = $target; }
                elseif ($action === 'delete') { $this->clusters->remove($workspace, $id); }
                else { throw new \DomainException('Выберите действие и нужные публикации.'); }
            }
            if ($request->isXmlHttpRequest() && in_array($action,['status','results','review'],true)) {
                $target=$this->actions->target($workspace,$kind,$destination);
                return $this->json(['saved'=>true,'status'=>$target['review_status'],'results'=>json_decode($target['review_results'],true,flags:JSON_THROW_ON_ERROR)]);
            }
            $this->addFlash('success', 'Изменения сохранены.');
        } catch (\DomainException $error) { if ($request->isXmlHttpRequest()) { return $this->json(['error'=>$error->getMessage()],422); } $this->addFlash('danger', $error->getMessage()); }
        if ($request->request->getBoolean('from_grid')) { return $this->redirectToRoute('app_publications', $this->feed->filters($request->request->all('filters')),303); }
        return $this->redirectToRoute($kind === 'post' ? 'app_publication_show' : 'app_cluster_show', ['id' => $destination], 303);
    }

    #[Route('/crm/entries/{id}/edit', name: 'app_entry_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request, #[CurrentUser] User $user): Response
    {
        $workspace = $user->getWorkspace()->getId(); $entry = $this->actions->entry($workspace, $id);
        if ($entry['kind'] !== 'comment' || $entry['deleted_at']) { throw $this->createNotFoundException(); }
        $form = $this->createFormBuilder(['body' => $entry['body'], 'revision' => $entry['revision']])
            ->add('body', TextareaType::class, ['label' => 'Текст', 'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 10000)]])
            ->add('revision', HiddenType::class)->add('save', SubmitType::class, ['label' => 'Сохранить запись'])->getForm();
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            try { $this->actions->writeEntry($workspace, $entry['kind'], null, null, $data['body'], $id, (int) $data['revision']); }
            catch (\DomainException $error) { throw $this->createAccessDeniedException($error->getMessage()); }
            return $this->entryRedirect($entry);
        }
        return $this->privatePage('crm/edit.html.twig', ['form' => $form, 'entry' => $entry]);
    }
    #[Route('/crm/entries/{id}/delete', name: 'app_entry_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(int $id, Request $request, #[CurrentUser] User $user): Response
    {
        $entry = $this->actions->entry($user->getWorkspace()->getId(), $id);
        if ($entry['kind'] !== 'comment') { throw $this->createNotFoundException(); } $this->csrf($request, 'entry_delete_'.$id);
        $this->actions->deleteEntry($user->getWorkspace()->getId(), $id, $request->request->getInt('revision'));
        return $this->entryRedirect($entry);
    }
    #[Route('/crm/entries/{id}/history', name: 'app_entry_history', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function history(int $id, #[CurrentUser] User $user): Response
    {
        $entry = $this->actions->entry($user->getWorkspace()->getId(), $id);
        if ($entry['kind'] !== 'comment') { throw $this->createNotFoundException(); }
        return $this->privatePage('crm/history.html.twig', ['entry' => $entry, 'revisions' => $this->db->fetchAllAssociative('SELECT revision, body, created_at FROM material_entry_revisions WHERE entry_id = :id ORDER BY revision DESC', ['id' => $id])]);
    }
    #[Route('/crm/feed/preferences', name:'app_feed_preferences', methods:['POST'])]
    public function preferences(Request $request, #[CurrentUser] User $user, \App\Crm\Service\FeedPreferences $preferences): Response
    {
        if (!$this->isCsrfTokenValid('feed_preferences',$request->headers->get('X-CSRF-Token'))) { throw $this->createAccessDeniedException(); }
        $preferences->save($user->getId(),$request->toArray()); return $this->json(['saved'=>true]);
    }
    #[Route('/crm/filters/save', name: 'app_filter_save', methods: ['POST'])]
    public function saveFilter(Request $request, #[CurrentUser] User $user, \App\Crm\Service\SavedFilters $saved): Response
    {
        $this->csrf($request,'filter_save'); $name=$request->request->getString('name');
        $filters=$this->feed->filters($request->request->all('filters'));
        try { $id=$saved->save($user->getWorkspace()->getId(),$name,$filters); }
        catch (\DomainException $error) {
            return $this->render('crm/feed.html.twig', ['filterError'=>$error->getMessage(),'filterName'=>$name]+$this->feed->page($user,$filters,1),new Response(status:422,headers:['Cache-Control'=>'no-store, private']));
        }
        return $this->redirectToRoute('app_publications',['saved'=>$id],303);
    }
    #[Route('/crm/filters/{id}/edit',name:'app_filter_edit',requirements:['id'=>'\\d+'],methods:['GET','POST'])]
    public function editFilter(int $id,Request $request,#[CurrentUser] User $user,\App\Crm\Service\SavedFilters $saved): Response
    {
        $row=$saved->get($user->getWorkspace()->getId(),$id); $error=null;
        if ($request->isMethod('POST')) {
            $this->csrf($request,'filter_edit_'.$id); $row['name']=$request->request->getString('name');
            $row['filters']=$this->feed->filters($request->request->all('filters'));
            try { $saved->save($user->getWorkspace()->getId(),$row['name'],$row['filters'],$id); return $this->redirectToRoute('app_publications',['saved'=>$id],303); }
            catch (\DomainException $exception) { $error=$exception->getMessage(); }
        }
        return $this->render('crm/filter_edit.html.twig',['set'=>$row,'filters'=>$row['filters'],'error'=>$error,'statuses'=>\App\Crm\Value\ReviewStatus::LABELS,'resultLabels'=>\App\Crm\Value\ReviewStatus::RESULTS]+$this->feed->options($user->getWorkspace()->getId()),new Response(status:$error?422:200));
    }
    #[Route('/crm/filters/{id}/delete', name: 'app_filter_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function deleteFilter(int $id, Request $request, #[CurrentUser] User $user): Response
    {
        $this->csrf($request, 'filter_delete_'.$id);
        if (!$this->db->executeStatement('DELETE FROM saved_filters WHERE id = :id AND workspace_id = :workspace', ['id' => $id, 'workspace' => $user->getWorkspace()->getId()])) { throw $this->createNotFoundException(); }
        return $this->redirectToRoute('app_publications', status: 303);
    }
    private function entryRedirect(array $entry): Response
    {
        if ($entry['user_post_id']) { return $this->redirectToRoute('app_publication_show', ['id' => $entry['user_post_id']], 303); }
        if ($entry['cluster_id']) { return $this->redirectToRoute('app_cluster_show', ['id' => $entry['cluster_id']], 303); }
        return $this->redirectToRoute('app_publications', status: 303);
    }
    private function csrf(Request $request, string $id): void { if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) { throw $this->createAccessDeniedException(); } }
    private function privatePage(string $template, array $data): Response { $response = $this->render($template, $data); $response->headers->set('Cache-Control', 'no-store, private'); return $response; }
}
