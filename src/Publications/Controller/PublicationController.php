<?php

declare(strict_types=1);
namespace App\Publications\Controller;

use App\Identity\Entity\User;
use App\Crm\Service\MaterialFeed;
use App\Crm\Service\MaterialActions;
use App\Crm\Service\ClusterActions;
use App\Publications\Message\ReclusterWorkspace;
use App\Publications\Service\TextRetention;
use App\Publications\Service\PublicationMatches;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class PublicationController extends AbstractController
{
    public function __construct(private Connection $db, private TextRetention $retention) {}

    #[Route('/publications', name: 'app_publications', methods: ['GET'])]
    public function feed(Request $request, #[CurrentUser] User $user, MaterialFeed $feed): Response
    {
        $input = $request->query->all(); $filterName = '';
        if ($request->query->getInt('saved') > 0) {
            $saved = $this->db->fetchAssociative('SELECT name, filters FROM saved_filters WHERE id = :id AND workspace_id = :workspace', ['id' => $request->query->getInt('saved'), 'workspace' => $user->getWorkspace()->getId()]);
            if ($saved === false) { throw $this->createNotFoundException(); }
            $filterName = $saved['name'];
            $input = array_replace(json_decode($saved['filters'], true, flags: JSON_THROW_ON_ERROR), $input);
        }
        return $this->page('crm/feed.html.twig', ['filterName' => $filterName] + $feed->page($user, $feed->filters($input), max(1, min(1000000, $request->query->getInt('page', 1))), $input));
    }

    #[Route('/publications/all', name: 'app_publications_all', methods: ['GET'])]
    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $size=\App\Shared\Pagination\Page::requestedSize($request); $page = max(1, min(1000000, $request->query->getInt('page', 1))); $workspace = $user->getWorkspace()->getId();
        $count = (int) $this->db->fetchOne('SELECT COUNT(*) FROM user_posts WHERE workspace_id = :workspace', ['workspace' => $workspace]);
        $rows = $this->db->fetchAllAssociative('SELECT up.id, up.post_id, up.cluster_id, up.first_seen_at, up.expires_at, p.platform, p.url, p.owner_id, p.external_id, p.published_at, p.availability, p.edited_at, p.last_checked_at, p.missing_since, up.review_status FROM user_posts up JOIN posts p ON p.id = up.post_id WHERE up.workspace_id = :workspace ORDER BY up.id DESC LIMIT '.$size.' OFFSET '.(($page - 1) * $size), ['workspace' => $workspace]);
        return $this->page('publications/index.html.twig', ['rows' => $rows, 'page' => $page, 'count' => $count, 'pageSize'=>$size, 'pageSizes'=>[10,25,30,50,100]]);
    }

    #[Route('/publications/{id}', name: 'app_publication_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id, #[CurrentUser] User $user, MaterialActions $actions, PublicationMatches $matches): Response
    {
        $entry = $this->db->fetchAssociative('SELECT up.id, up.post_id, up.cluster_id, up.first_seen_at, up.expires_at, p.platform, p.url, p.owner_id, p.external_id, p.published_at, p.availability, p.edited_at, p.last_checked_at, p.missing_since, up.review_status FROM user_posts up JOIN posts p ON p.id = up.post_id WHERE up.id = :id AND up.workspace_id = :workspace', ['id' => $id, 'workspace' => $user->getWorkspace()->getId()]);
        if (!$entry) { throw $this->createNotFoundException(); }
        $source = $this->db->fetchAssociative(<<<'SQL'
            SELECT us.id, COALESCE(NULLIF(us.name, ''), s.official_name, s.screen_name) AS name
            FROM sources s JOIN user_sources us ON us.source_id = s.id
            WHERE us.workspace_id = :workspace AND
              ((:platform = 'vk' AND s.vk_id = :owner) OR (:platform = 'demo' AND s.id = :owner))
            SQL, ['workspace' => $user->getWorkspace()->getId(), 'platform' => $entry['platform'], 'owner' => -(int) $entry['owner_id']]);
        $reposts = $this->db->fetchAllAssociative('SELECT owner_id, external_id FROM post_repost_relations WHERE post_id = :id', ['id' => $entry['post_id']]);
        return $this->page('publications/show.html.twig', ['entry' => $entry, 'source' => $source, 'matches' => $matches->forMaterial($user->getWorkspace()->getId(), 'post', $id), 'versions' => $this->retention->versions($user->getWorkspace(), (int) $entry['post_id']), 'reposts' => $reposts, 'observations' => $this->db->fetchAllAssociative('SELECT kind, observed_at FROM post_observations WHERE post_id = :id ORDER BY id DESC LIMIT 100', ['id' => $entry['post_id']]), 'kind' => 'post', 'materialId' => $id, 'reviewStatus' => $entry['review_status']] + $actions->details($user->getWorkspace()->getId(), 'post', $id));
    }

    #[Route('/publications/{id}/delete', name: 'app_publication_delete', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function delete(int $id, Request $request, #[CurrentUser] User $user, MaterialActions $actions, ClusterActions $clusters): Response
    {
        $workspace = $user->getWorkspace()->getId();
        $actions->target($workspace, 'post', $id);
        $list = $request->query->getString('list') === 'all' ? 'app_publications_all' : 'app_publications';
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('publication_delete_'.$id, $request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
            $clusters->deletePost($workspace, $id);
            $this->addFlash('success', 'Публикация удалена из вашего пространства.');
            return $this->redirectToRoute($list, status: 303);
        }
        return $this->page('shared/delete.html.twig', [
            'title' => 'Удалить публикацию '.$id.'?',
            'message' => 'Публикация будет удалена из вашего пространства. Оригинал VK и данные других пользователей сохранятся. При следующем обходе она может быть найдена повторно.',
            'token' => 'publication_delete_'.$id,
            'back' => $this->generateUrl($list),
        ]);
    }

    #[Route('/clusters', name: 'app_clusters', methods: ['GET'])]
    public function clusters(Request $request, #[CurrentUser] User $user): Response
    {
        $size=\App\Shared\Pagination\Page::requestedSize($request); $page = max(1, min(1000000, $request->query->getInt('page', 1))); $workspace = $user->getWorkspace()->getId();
        $count = (int) $this->db->fetchOne('SELECT COUNT(*) FROM publication_clusters WHERE archived_at IS NULL AND workspace_id = :workspace', ['workspace' => $workspace]);
        $rows = $this->db->fetchAllAssociative('SELECT c.id, c.title, c.created_at, c.manual_protected, (SELECT COUNT(*) FROM user_posts up WHERE up.cluster_id = c.id AND up.workspace_id = :workspace) AS members FROM publication_clusters c WHERE c.archived_at IS NULL AND c.workspace_id = :workspace ORDER BY c.id DESC LIMIT '.$size.' OFFSET '.(($page - 1) * $size), ['workspace' => $workspace]);
        return $this->page('publications/clusters.html.twig', ['rows' => $rows, 'page' => $page, 'count' => $count, 'pageSize'=>$size, 'pageSizes'=>[10,25,30,50,100]]);
    }

    #[Route('/clusters/{id}', name: 'app_cluster_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function cluster(int $id, Request $request, #[CurrentUser] User $user, MaterialActions $actions): Response
    {
        $cluster = $this->db->fetchAssociative('SELECT id, representative_user_post_id, manual_protected, review_status, archived_at, title FROM publication_clusters WHERE id = :id AND workspace_id = :workspace', ['id' => $id, 'workspace' => $user->getWorkspace()->getId()]);
        if (!$cluster) { throw $this->createNotFoundException(); }
        $memberPage = max(1, min(1000000, $request->query->getInt('page', 1)));
        $members = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT up.id, up.post_id, up.expires_at, p.url,
                COALESCE(NULLIF(us.name,''),s.official_name,s.screen_name,'Источник удалён') AS source_name
            FROM user_posts up JOIN posts p ON p.id=up.post_id
            LEFT JOIN sources s ON ((p.platform='vk' AND s.vk_id=-p.owner_id) OR (p.platform='demo' AND s.id=-p.owner_id))
            LEFT JOIN user_sources us ON us.source_id=s.id AND us.workspace_id=up.workspace_id
            WHERE up.cluster_id=:id AND up.workspace_id=:workspace
            ORDER BY up.first_seen_at,up.id LIMIT 100 OFFSET
            SQL . ' ' . (($memberPage-1)*100), ['id'=>$id,'workspace'=>$user->getWorkspace()->getId()]);
        $display = $this->retention->clusterDisplay($user->getWorkspace(), $id); $text=$display['text'];
        return $this->page('publications/cluster.html.twig', ['cluster' => $cluster, 'members' => $members, 'text' => $text, 'textSourceId'=>$display['source_id'], 'memberPage' => $memberPage, 'memberCount' => $this->db->fetchOne('SELECT COUNT(*) FROM user_posts WHERE cluster_id = :id AND workspace_id = :workspace', ['id' => $id, 'workspace' => $user->getWorkspace()->getId()]), 'kind' => 'cluster', 'materialId' => $id, 'reviewStatus' => $cluster['review_status']] + $actions->details($user->getWorkspace()->getId(), 'cluster', $id));
    }

    #[Route('/clusters/rebuild', name: 'app_clusters_rebuild', methods: ['POST'])]
    public function rebuild(Request $request, #[CurrentUser] User $user, MessageBusInterface $bus): Response
    {
        if (!$this->isCsrfTokenValid('clusters_rebuild', $request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
        $bus->dispatch(new ReclusterWorkspace($user->getWorkspace()->getId()));
        $this->addFlash('success', 'Перегруппировка запланирована. Ручные решения сохраняются.');
        return $this->redirectToRoute('app_clusters', status: 303);
    }

    private function page(string $template, array $data): Response { $response = $this->render($template, $data); $response->headers->set('Cache-Control', 'no-store, private'); return $response; }
}
