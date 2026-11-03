<?php

declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261029130000 extends AbstractMigration
{
    public function getDescription(): string { return 'One shared wall snapshot task and schedule per source; expressions remain delivery subscriptions.'; }

    public function up(Schema $schema): void
    {
        // Old messages contain per-expression task IDs. Safely retire active work;
        // the source scheduler will create fresh snapshots under the new invariant.
        $this->addSql("UPDATE search_tasks SET state = 'cancelled', lease_until = NULL, completed_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE state IN ('queued','dispatched','running')");
        $this->addSql("UPDATE search_runs SET state = 'superseded', completed_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE state IN ('pending','searching')");
        $this->addSql('DROP INDEX search_task_pending_unique');
        $this->addSql('ALTER TABLE search_tasks DROP query_text, DROP query_key, DROP exact_match');
        $this->addSql("CREATE UNIQUE INDEX search_task_pending_unique ON search_tasks (source_id, kind) WHERE state IN ('queued','dispatched','running')");
        $this->addSql('ALTER TABLE sources ADD next_check_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Expression-specific jobs cannot be reconstructed from source snapshot history.');
    }
}
