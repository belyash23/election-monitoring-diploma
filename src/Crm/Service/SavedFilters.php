<?php

declare(strict_types=1);
namespace App\Crm\Service;
use App\Shared\Text\TextKey;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
final class SavedFilters
{
    public function __construct(private Connection $db, private MaterialFeed $feed) {}
    public function get(int $workspace,int $id): array
    {
        $row=$this->db->fetchAssociative('SELECT id,name,filters FROM saved_filters WHERE workspace_id=:workspace AND id=:id',['workspace'=>$workspace,'id'=>$id])?:throw new NotFoundHttpException();
        $row['filters']=$this->feed->filters(json_decode($row['filters'],true,flags:JSON_THROW_ON_ERROR)); return $row;
    }
    public function save(int $workspace,string $name,array $input,?int $id=null): int
    {
        $name=TextKey::clean($name);
        if ($name==='' || !mb_check_encoding($name,'UTF-8') || mb_strlen($name)>120 || str_contains($name,"\0")) { throw new \DomainException('Введите название длиной до 120 символов.'); }
        $params=['workspace'=>$workspace,'name'=>$name,'key'=>TextKey::of($name),'filters'=>json_encode($this->feed->filters($input),JSON_THROW_ON_ERROR)];
        if ($id!==null) { $this->get($workspace,$id); $params['id']=$id; }
        try {
            if ($id!==null) { $this->db->executeStatement('UPDATE saved_filters SET name=:name,name_key=:key,filters=:filters WHERE id=:id AND workspace_id=:workspace',$params); return $id; }
            return (int)$this->db->fetchOne("INSERT INTO saved_filters (workspace_id,name,name_key,filters,created_at) VALUES (:workspace,:name,:key,:filters,CURRENT_TIMESTAMP AT TIME ZONE 'UTC') ON CONFLICT (workspace_id,name_key) DO UPDATE SET name=EXCLUDED.name,filters=EXCLUDED.filters RETURNING id",$params);
        } catch (UniqueConstraintViolationException) { throw new \DomainException('Фильтр с таким названием уже существует.'); }
    }
}
