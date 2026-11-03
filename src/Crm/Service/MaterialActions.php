<?php

declare(strict_types=1);
namespace App\Crm\Service;

use App\Crm\Value\ReviewStatus;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class MaterialActions
{
    public function __construct(private Connection $db, private \App\Publications\Service\TextRetention $retention) {}
    public function target(int $workspace, string $kind, int $id, bool $active = false): array
    {
        $table = match ($kind) { 'post' => 'user_posts', 'cluster' => 'publication_clusters', default => throw new NotFoundHttpException() };
        return $this->db->fetchAssociative("SELECT * FROM $table WHERE id = :id AND workspace_id = :workspace".($active && $kind === 'cluster' ? ' AND archived_at IS NULL' : ''), ['id' => $id, 'workspace' => $workspace]) ?: throw new NotFoundHttpException();
    }
    public function transaction(int $workspace, callable $work): mixed
    {
        return $this->db->transactional(function () use ($workspace, $work) {
            $this->db->executeQuery('SELECT pg_advisory_xact_lock(7303, :workspace)', ['workspace' => $workspace]);
            return $work();
        });
    }
    public function log(int $workspace, string $kind, int $id, string $action, array $details = []): void
    {
        $this->db->executeStatement("INSERT INTO crm_operations (workspace_id, target_kind, target_id, action, details, created_at) VALUES (:workspace, :kind, :id, :action, :details, CURRENT_TIMESTAMP AT TIME ZONE 'UTC')", ['workspace' => $workspace, 'kind' => $kind, 'id' => $id, 'action' => $action, 'details' => json_encode($details, JSON_THROW_ON_ERROR)]);
    }
    public function protect(int $workspace, int $cluster): void
    {
        $this->db->executeStatement("UPDATE publication_clusters SET manual_protected = TRUE, updated_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE id = :id AND workspace_id = :workspace", ['id' => $cluster, 'workspace' => $workspace]);
    }
    public function status(int $workspace, string $kind, int $id, string $status, ?array $results = null): void
    {
        if (!isset(ReviewStatus::LABELS[$status])) { throw new \DomainException('Неизвестный статус.'); }
        if ($results !== null) { $results = ReviewStatus::results($results); }
        $this->transaction($workspace, function () use ($workspace, $kind, $id, $status, $results) {
            $target = $this->target($workspace, $kind, $id);
            $table = $kind === 'post' ? 'user_posts' : 'publication_clusters';
            $this->db->executeStatement("UPDATE $table SET review_status = :status WHERE id = :id AND workspace_id = :workspace", ['status' => $status, 'id' => $id, 'workspace' => $workspace]);
            if ($results !== null) { $this->saveResults($workspace,$kind,$id,$results); }
            if ($kind === 'cluster') { $this->protect($workspace, $id); }
            $this->log($workspace, $kind, $id, 'status', ['from' => $target['review_status'], 'to' => $status]);
        });
    }
    private function saveResults(int $workspace, string $kind, int $id, array $results): void
    {
        $target = $this->target($workspace,$kind,$id); $table = $kind==='post'?'user_posts':'publication_clusters';
        $this->db->executeStatement("UPDATE $table SET review_results=:results WHERE id=:id AND workspace_id=:workspace", ['results'=>json_encode($results,JSON_THROW_ON_ERROR),'id'=>$id,'workspace'=>$workspace]);
        if ($kind==='cluster') { $this->protect($workspace,$id); }
        $this->log($workspace,$kind,$id,'results',['from'=>json_decode($target['review_results'],true),'to'=>$results]);
    }
    public function results(int $workspace, string $kind, int $id, array $results): void
    {
        $results = ReviewStatus::results($results);
        $this->transaction($workspace, fn ()=>$this->saveResults($workspace,$kind,$id,$results));
    }
    public function notes(int $workspace, string $kind, int $id, string $body, int $revision): void
    {
        $body = trim($body);
        if (!mb_check_encoding($body,'UTF-8') || mb_strlen($body)>10000 || str_contains($body,"\0")) { throw new \DomainException('Заметки: не более 10000 символов.'); }
        $this->transaction($workspace,function () use ($workspace,$kind,$id,$body,$revision) {
            $target=$this->target($workspace,$kind,$id);
            if ((int)$target['notes_revision']!==$revision) { throw new ConflictHttpException('Заметки изменены. Обновите страницу.'); }
            if ($body===$target['notes']) { return; }
            $table=$kind==='post'?'user_posts':'publication_clusters';
            $this->db->executeStatement("UPDATE $table SET notes=:body, notes_revision=notes_revision+1 WHERE id=:id AND workspace_id=:workspace",['body'=>$body,'id'=>$id,'workspace'=>$workspace]);
            $this->db->executeStatement("INSERT INTO material_note_revisions (workspace_id,target_kind,target_id,revision,body,created_at) VALUES (:workspace,:kind,:id,:revision,:body,CURRENT_TIMESTAMP AT TIME ZONE 'UTC')",['workspace'=>$workspace,'kind'=>$kind,'id'=>$id,'revision'=>$revision+1,'body'=>$body]);
            if ($kind==='cluster') { $this->protect($workspace,$id); }
            $this->log($workspace,$kind,$id,'notes',['revision'=>$revision+1]);
        });
    }
    public function editCluster(\App\Workspace\Entity\Workspace $workspace, int $id, string $title, string $text, ?int $source, bool $reset = false): void
    {
        $title=trim($title); $text=trim($text);
        if (!mb_check_encoding($title.$text,'UTF-8') || mb_strlen($title)>200 || mb_strlen($text)>50000 || str_contains($title.$text,"\0")) { throw new \DomainException('Название: до 200 символов; текст: до 50000 символов.'); }
        $this->db->transactional(function () use ($workspace,$id,$title,$text,$source,$reset) {
            $this->db->executeQuery('SELECT pg_advisory_xact_lock(7302, 1)');
            $this->transaction($workspace->getId(),function () use ($workspace,$id,$title,$text,$source,$reset) {
                $this->target($workspace->getId(),'cluster',$id,true);
                $current=$this->retention->clusterDisplay($workspace,$id);
                if ($reset) { $this->db->executeStatement('UPDATE publication_clusters SET edited_text=NULL, edited_text_user_post_id=NULL WHERE id=:id',['id'=>$id]); }
                elseif ($text!==trim($current['text']??'')) {
                    if ($current['text']===null || (int)$current['source_id']!==$source) { throw new ConflictHttpException('Исходный текст изменился или срок доступа истёк. Обновите страницу.'); }
                    $this->db->executeStatement('UPDATE publication_clusters SET edited_text=:text, edited_text_user_post_id=:source WHERE id=:id',['text'=>$text,'source'=>$source,'id'=>$id]);
                }
                $this->db->executeStatement('UPDATE publication_clusters SET title=:title WHERE id=:id',['title'=>$title,'id'=>$id]);
                $this->protect($workspace->getId(),$id);
                // Edited source text is never copied to history.
                $this->log($workspace->getId(),'cluster',$id,'cluster.edited');
            });
        });
    }
    /** User text is never copied into operation logs. */
    public function writeEntry(int $workspace, string $kind, ?string $targetKind, ?int $target, string $body, ?int $entryId = null, ?int $revision = null): int
    {
        $body = trim($body);
        if (!in_array($kind, ['comment', 'note'], true) || $body === '' || mb_strlen($body) > 10000 || str_contains($body, "\0") || ($kind === 'comment' && $targetKind === null && $entryId === null)) { throw new \DomainException('Введите текст длиной от 1 до 10000 символов.'); }
        return $this->transaction($workspace, function () use ($workspace, $kind, $targetKind, $target, $body, $entryId, $revision): int {
            if ($targetKind !== null) { $this->target($workspace, $targetKind, (int) $target); }
            if ($entryId) {
                $entry = $this->entry($workspace, $entryId);
                if ($entry['deleted_at'] || $entry['kind'] !== $kind || (int) $entry['revision'] !== $revision) { throw new ConflictHttpException('Запись уже изменена. Обновите страницу.'); }
                $this->db->executeStatement("UPDATE material_entries SET body = :body, revision = revision + 1, updated_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE id = :id AND workspace_id = :workspace", ['body' => $body, 'id' => $entryId, 'workspace' => $workspace]);
                $revision = $entry['revision'] + 1;
                $targetKind = $entry['user_post_id'] ? 'post' : ($entry['cluster_id'] ? 'cluster' : null);
                $target = $entry['user_post_id'] ?: $entry['cluster_id'];
            } else {
                $entryId = (int) $this->db->fetchOne("INSERT INTO material_entries (workspace_id, kind, user_post_id, cluster_id, body, revision, created_at, updated_at) VALUES (:workspace, :kind, :post, :cluster, :body, 1, CURRENT_TIMESTAMP AT TIME ZONE 'UTC', CURRENT_TIMESTAMP AT TIME ZONE 'UTC') RETURNING id", ['workspace' => $workspace, 'kind' => $kind, 'post' => $targetKind === 'post' ? $target : null, 'cluster' => $targetKind === 'cluster' ? $target : null, 'body' => $body]);
                $revision = 1;
            }
            if ($kind === 'comment') { $this->db->executeStatement("INSERT INTO material_entry_revisions (entry_id, revision, body, created_at) VALUES (:id, :revision, :body, CURRENT_TIMESTAMP AT TIME ZONE 'UTC')", ['id' => $entryId, 'revision' => $revision, 'body' => $body]); }
            if ($targetKind === 'cluster') { $this->protect($workspace, (int) $target); }
            $this->log($workspace, 'entry', $entryId, 'entry.saved', ['kind' => $kind, 'revision' => $revision]);
            return $entryId;
        });
    }
    public function entry(int $workspace, int $id): array
    {
        return $this->db->fetchAssociative('SELECT * FROM material_entries WHERE id = :id AND workspace_id = :workspace', ['id' => $id, 'workspace' => $workspace]) ?: throw new NotFoundHttpException();
    }
    public function deleteEntry(int $workspace, int $id, int $revision): void
    {
        $this->transaction($workspace, function () use ($workspace, $id, $revision) {
            $entry = $this->entry($workspace, $id);
            if ($entry['revision'] !== $revision || $entry['deleted_at']) { throw new ConflictHttpException('Запись уже изменена.'); }
            if ($entry['kind'] === 'note') { $this->db->executeStatement('DELETE FROM material_entries WHERE id = :id', ['id' => $id]); }
            else {
                $this->db->executeStatement("UPDATE material_entries SET body = NULL, deleted_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC', revision = revision + 1 WHERE id = :id", ['id' => $id]);
                $this->db->executeStatement("INSERT INTO material_entry_revisions (entry_id, revision, body, created_at) VALUES (:id, :revision, NULL, CURRENT_TIMESTAMP AT TIME ZONE 'UTC')", ['id' => $id, 'revision' => $revision + 1]);
            }
            $this->log($workspace, 'entry', $id, 'entry.deleted', ['kind' => $entry['kind']]);
        });
    }
    public function details(int $workspace, string $kind, int $id): array
    {
        $column = $kind === 'post' ? 'user_post_id' : 'cluster_id';
        $operations = $this->db->fetchAllAssociative('SELECT * FROM crm_operations WHERE workspace_id = :workspace AND target_kind = :kind AND target_id = :id ORDER BY id DESC LIMIT 100', ['workspace' => $workspace, 'kind' => $kind, 'id' => $id]);
        foreach ($operations as &$operation) { $operation['details'] = json_decode($operation['details'], true, flags: JSON_THROW_ON_ERROR); }
        unset($operation);
        return [
            'entries' => $this->db->fetchAllAssociative("SELECT * FROM material_entries WHERE workspace_id = :workspace AND $column = :id AND kind = 'comment' ORDER BY id DESC", ['workspace' => $workspace, 'id' => $id]),
            'operations' => $operations,
            'statuses' => ReviewStatus::LABELS,
            'resultLabels' => ReviewStatus::RESULTS,
            'material' => $this->target($workspace,$kind,$id),
            'reviewResults' => json_decode($this->target($workspace,$kind,$id)['review_results'],true,flags:JSON_THROW_ON_ERROR),
            'noteRevisions' => $this->db->fetchAllAssociative('SELECT revision,body,created_at FROM material_note_revisions WHERE workspace_id=:workspace AND target_kind=:kind AND target_id=:id ORDER BY id DESC LIMIT 100', ['workspace'=>$workspace,'kind'=>$kind,'id'=>$id]),
            'clusterChoices' => $this->db->fetchAllAssociative('SELECT id,title FROM publication_clusters WHERE workspace_id = :workspace AND archived_at IS NULL ORDER BY id DESC LIMIT 200', ['workspace' => $workspace]),
        ];
    }
}
