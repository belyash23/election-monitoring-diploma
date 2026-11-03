<?php

declare(strict_types=1);
namespace App\Publications\Handler;

use App\Publications\Message\ReclusterWorkspace;
use App\Publications\Service\PublicationClusterer;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final class ReclusterWorkspaceHandler
{
    public function __construct(private Connection $db, private PublicationClusterer $clusterer, private MessageBusInterface $bus) {}
    public function __invoke(ReclusterWorkspace $message): void
    {
        try {
            if (!$this->db->fetchOne('SELECT 1 FROM workspaces WHERE id = :id', ['id' => $message->workspaceId])) { return; }
            if ($message->afterId === 0) { $this->clusterer->resetAutomatic($message->workspaceId); }
            $ids = $this->db->fetchFirstColumn('SELECT id FROM user_posts WHERE workspace_id = :workspace AND id > :after ORDER BY id LIMIT 100', ['workspace' => $message->workspaceId, 'after' => $message->afterId]);
            foreach ($ids as $id) { $this->clusterer->assign((int) $id); }
            if (count($ids) === 100) { $this->bus->dispatch(new ReclusterWorkspace($message->workspaceId, (int) end($ids))); }
        } catch (\Throwable) { throw new \RuntimeException('Publication regrouping failed.'); }
    }
}
