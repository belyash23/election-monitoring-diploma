<?php

declare(strict_types=1);
namespace App\Crm\Service;

use App\Identity\Entity\User;
use App\Crm\Value\ReviewStatus;
use App\Publications\Service\TextRetention;
use App\Publications\Service\PublicationMatches;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class MaterialFeed
{
    public const KEYS = ['source', 'group', 'type', 'tag', 'from', 'to', 'entity', 'alias', 'status', 'result', 'grouped', 'min_members', 'max_members', 'availability', 'edited'];
    public function __construct(private Connection $db, private TextRetention $retention, private FeedPreferences $preferences, private PublicationMatches $matches) {}
    public function filters(array $input): array
    {
        $filters = [];
        foreach (self::KEYS as $key) {
            if ($key==='status') {
                $status=$input[$key]??['new','postponed','review_required'];
                if ($status==='active') { $status=['new','postponed','review_required']; }
                if ($status==='all') { $status=[]; }
                $filters[$key]=\App\Shared\Filter\Selections::values($status);
                foreach ($filters[$key] as $stage) { if (!isset(ReviewStatus::LABELS[$stage])) { throw new BadRequestHttpException('Неизвестный статус.'); } }
                continue;
            }
            if (in_array($key,['group','type','tag'],true)) {
                $values=\App\Shared\Filter\Selections::values($input[$key]??[], $key==='group');
                if ($values) { $filters[$key]=$values; } continue;
            }
            if (!isset($input[$key]) || $input[$key] === '') { continue; }
            if (!is_scalar($input[$key]) || mb_strlen((string) $input[$key]) > 120) { throw new BadRequestHttpException('Некорректный фильтр.'); }
            $value = (string) $input[$key];
            if (in_array($key, ['source', 'entity', 'alias', 'min_members', 'max_members'], true) && (!ctype_digit($value) || (int) $value < 1 || (int) $value > 2147483647)) { throw new BadRequestHttpException('Некорректное число.'); }
            if ($key === 'status' && !isset(ReviewStatus::LABELS[$value]) && !in_array($value,['active','all'],true)) { throw new BadRequestHttpException('Неизвестный статус.'); }
            if ($key === 'result' && !isset(ReviewStatus::RESULTS[$value])) { throw new BadRequestHttpException('Неизвестный результат.'); }
            if ($key === 'grouped' && !in_array($value, ['yes', 'no'], true)) { throw new BadRequestHttpException('Неизвестный вид материала.'); }
            if ($key === 'availability' && $value==='missing') { $value='deleted'; }
            if ($key === 'availability' && !in_array($value, ['available', 'deleted'], true)) { throw new BadRequestHttpException('Неизвестное состояние.'); }
            if ($key === 'edited' && !in_array($value,['yes','no'],true)) { throw new BadRequestHttpException('Некорректный фильтр изменения.'); }
            if (in_array($key, ['from', 'to'], true)) {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                if (!$date || $date->format('Y-m-d') !== $value) { throw new BadRequestHttpException('Некорректная дата.'); }
            }
            $filters[$key] = $value;
        }
        if (isset($filters['from'], $filters['to']) && $filters['from'] > $filters['to']) { throw new BadRequestHttpException('Начало периода позже конца.'); }
        if (isset($filters['min_members'], $filters['max_members']) && (int) $filters['min_members'] > (int) $filters['max_members']) { throw new BadRequestHttpException('Некорректный диапазон размера кластера.'); }
        return $filters;
    }
    public function page(User $user, array $filters, int $page, array $view = []): array
    {
        $view=$this->preferences->effective($user->getId(),$view); $size=$view['page_size'];
        $workspace = $user->getWorkspace()->getId(); $params = ['workspace' => $workspace];
        $where = ["up.workspace_id = :workspace", '(c.id IS NULL OR c.archived_at IS NULL)'];
        $members = '(SELECT COUNT(*) FROM user_posts cm WHERE cm.cluster_id = c.id AND cm.workspace_id = :workspace)';
        foreach ($filters as $key => $value) {
            switch ($key) {
                case 'source': $where[] = 'us.id = :source'; break;
                case 'type': $where[]='LOWER(us.type) IN (SELECT LOWER(value) FROM jsonb_array_elements_text(CAST(:type AS jsonb)))'; $value=json_encode($value,JSON_THROW_ON_ERROR); break;
                case 'group': $where[]='EXISTS (SELECT 1 FROM source_group_members m JOIN source_groups g ON g.id=m.source_group_id AND g.workspace_id=up.workspace_id WHERE m.user_source_id=us.id AND g.id IN (SELECT CAST(value AS INT) FROM jsonb_array_elements_text(CAST(:group AS jsonb))))'; $value=json_encode($value,JSON_THROW_ON_ERROR); break;
                case 'tag': $where[]='EXISTS (SELECT 1 FROM jsonb_array_elements_text(us.tags) tag WHERE LOWER(tag) IN (SELECT LOWER(value) FROM jsonb_array_elements_text(CAST(:tag AS jsonb))))'; $value=json_encode($value,JSON_THROW_ON_ERROR); break;
                case 'entity': case 'alias':
                    $where[] = "EXISTS (SELECT 1 FROM post_search_matches pm JOIN watch_aliases wa ON wa.id = pm.alias_id JOIN watch_entities we ON we.id = wa.entity_id WHERE pm.user_post_id = up.id AND we.workspace_id = :workspace AND ".($key === 'entity' ? 'we.id = :entity' : 'wa.id = :alias').')'; break;
                case 'status':
                    if (!$value) { continue 2; }
                    $where[]='COALESCE(c.review_status,up.review_status) IN (SELECT value FROM jsonb_array_elements_text(CAST(:status AS jsonb)))'; $value=json_encode($value,JSON_THROW_ON_ERROR); break;
                case 'result': $where[]='COALESCE(c.review_results,up.review_results) @> CAST(:result AS jsonb)'; $value=json_encode([$value]); break;
                case 'grouped': $where[] = $value === 'yes' ? 'c.id IS NOT NULL' : 'c.id IS NULL'; continue 2;
                case 'min_members': case 'max_members': $where[] = "CASE WHEN c.id IS NULL THEN 1 ELSE $members END ".($key === 'min_members' ? '>=' : '<=')." :$key"; break;
                case 'availability': $where[] = 'p.availability = :availability'; break;
                case 'edited': $where[] = $value==='yes'?'p.edited_at IS NOT NULL':'p.edited_at IS NULL'; continue 2;
                case 'from': case 'to':
                    $date = new \DateTimeImmutable($value, new \DateTimeZone($user->getTimezone()));
                    if ($key === 'to') { $date = $date->modify('+1 day'); }
                    $value = $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                    $where[] = 'p.published_at '.($key === 'from' ? '>=' : '<')." :$key"; break;
            }
            $params[$key] = $value;
        }
        $base = ' FROM user_posts up JOIN posts p ON p.id = up.post_id LEFT JOIN publication_clusters c ON c.id = up.cluster_id AND c.workspace_id = up.workspace_id LEFT JOIN sources s ON ((p.platform = \'vk\' AND s.vk_id = -p.owner_id) OR (p.platform = \'demo\' AND s.id = -p.owner_id)) LEFT JOIN user_sources us ON us.source_id = s.id AND us.workspace_id = up.workspace_id WHERE '.implode(' AND ', $where);
        $group = "SELECT CASE WHEN c.id IS NULL THEN 'post' ELSE 'cluster' END AS kind, COALESCE(c.id, up.id) AS id,
            MAX(up.first_seen_at) AS found_at, MAX(p.published_at) AS published_at, MAX(p.edited_at) AS edited_at,
            MAX(COALESCE(NULLIF(c.title,''), CASE WHEN c.id IS NULL THEN 'Публикация ' || up.id ELSE 'Кластер ' || c.id END)) AS title,
            MIN(COALESCE(NULLIF(us.name,''),s.official_name,s.screen_name)) AS sources,
            MAX(CASE WHEN c.id IS NULL THEN 1 ELSE $members END) AS member_count,
            MAX(CASE COALESCE(c.review_status,up.review_status) WHEN 'new' THEN 0 WHEN 'postponed' THEN 1 WHEN 'review_required' THEN 2 ELSE 3 END) AS status_sort".$base.' GROUP BY kind, COALESCE(c.id, up.id)';
        $count = (int)$this->db->fetchOne('SELECT COUNT(*) FROM ('.$group.') materials',$params);
        $page=max(1,min($page,max(1,(int)ceil($count/$size))));
        $sort=$view['sort']==='status'?'status_sort':$view['sort']; $direction=strtoupper($view['direction']);
        $rows=$this->db->fetchAllAssociative($group." ORDER BY $sort $direction NULLS LAST, kind, id $direction LIMIT $size OFFSET ".(($page-1)*$size),$params);
        foreach ($rows as &$row) {
            $isCluster = $row['kind'] === 'cluster';
            $membersRows = $this->db->fetchAllAssociative("SELECT up.id, up.post_id, up.expires_at, up.review_status, p.platform, p.url, p.published_at, p.availability, p.edited_at, us.name AS source_name, s.official_name, s.vk_id FROM user_posts up JOIN posts p ON p.id = up.post_id LEFT JOIN sources s ON ((p.platform = 'vk' AND s.vk_id = -p.owner_id) OR (p.platform = 'demo' AND s.id = -p.owner_id)) LEFT JOIN user_sources us ON us.source_id = s.id AND us.workspace_id = up.workspace_id WHERE up.workspace_id = :workspace AND ".($isCluster ? 'up.cluster_id = :id' : 'up.id = :id')." ORDER BY up.first_seen_at, up.id LIMIT 100", ['workspace' => $workspace, 'id' => $row['id']]);
            $row['members'] = $membersRows;
            $row['member_count'] = $isCluster ? (int) $this->db->fetchOne('SELECT COUNT(*) FROM user_posts WHERE cluster_id = :id AND workspace_id = :workspace', ['id' => $row['id'], 'workspace' => $workspace]) : 1;
            $row['status'] = $isCluster ? $this->db->fetchOne('SELECT review_status FROM publication_clusters WHERE id = :id AND workspace_id = :workspace', ['id' => $row['id'], 'workspace' => $workspace]) : $membersRows[0]['review_status'];
            $row['text'] = $isCluster ? $this->retention->clusterText($user->getWorkspace(), (int) $row['id']) : null;
            foreach ($isCluster ? [] : $membersRows as $member) { $versions = $this->retention->versions($user->getWorkspace(), (int) $member['post_id']); if ($versions && ($last = end($versions))['body'] !== null) { $row['text'] = $last['body']; break; } }
            $column = $isCluster ? 'cluster_id' : 'user_post_id';
            $table=$isCluster?'publication_clusters':'user_posts';
            $metadata=$this->db->fetchAssociative("SELECT review_results,notes FROM $table WHERE workspace_id=:workspace AND id=:id",['workspace'=>$workspace,'id'=>$row['id']]);
            $row['results']=json_decode($metadata['review_results'],true,flags:JSON_THROW_ON_ERROR); $row['notes']=$metadata['notes'];
            $matches = $this->matches->forMaterial($workspace, $row['kind'], (int) $row['id']);
            $row['aliases'] = array_values(array_unique(array_column($matches, 'expression')));
            $entities = [];
            foreach ($matches as $match) { $entities[$match['entity_id']] = ['id' => $match['entity_id'], 'name' => $match['entity_name']]; }
            $row['entities'] = array_values($entities);
        }
        unset($row);
        return ['rows' => $rows, 'count' => $count, 'page' => $page, 'filters' => $filters, 'statuses' => ReviewStatus::LABELS, 'resultLabels'=>ReviewStatus::RESULTS, 'preferences'=>$view, 'columnLabels'=>FeedPreferences::COLUMNS, 'sorts'=>FeedPreferences::SORTS, 'pageSize'=>$size, 'pageSizes'=>FeedPreferences::SIZES] + $this->options($workspace);
    }
    public function options(int $workspace): array
    {
        return [
            'sources' => $this->db->fetchAllAssociative('SELECT us.id, COALESCE(NULLIF(us.name, \'\'), s.official_name, s.screen_name) AS name FROM user_sources us JOIN sources s ON s.id = us.source_id WHERE us.workspace_id = :workspace ORDER BY name, us.id', ['workspace' => $workspace]),
            'groups' => $this->db->fetchAllAssociative('SELECT id,name FROM source_groups WHERE workspace_id=:workspace ORDER BY name',['workspace'=>$workspace]),
            'types' => $this->db->fetchFirstColumn("SELECT DISTINCT type FROM user_sources WHERE workspace_id = :workspace AND type <> '' ORDER BY type", ['workspace' => $workspace]),
            'tags' => (new \App\Sources\Service\SourceTagCatalog($this->db))->choices($workspace),
            'entities' => $this->db->fetchAllAssociative('SELECT id, name FROM watch_entities WHERE workspace_id = :workspace ORDER BY name', ['workspace' => $workspace]),
            'aliases' => $this->db->fetchAllAssociative('SELECT wa.id, wa.expression FROM watch_aliases wa JOIN watch_entities we ON we.id = wa.entity_id WHERE we.workspace_id = :workspace ORDER BY wa.expression', ['workspace' => $workspace]),
            'saved' => $this->db->fetchAllAssociative('SELECT id, name FROM saved_filters WHERE workspace_id = :workspace ORDER BY name, id', ['workspace' => $workspace]),
        ];
    }
}
