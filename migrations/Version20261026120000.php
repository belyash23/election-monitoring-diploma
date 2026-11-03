<?php

declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261026120000 extends AbstractMigration
{
    public function getDescription(): string { return 'Отсутствующие в проверенном участке публикации считаются удалёнными.'; }
    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE posts SET availability='deleted' WHERE availability='missing'");
        $this->addSql("UPDATE post_observations SET kind='deleted' WHERE kind='missing'");
        $this->addSql("UPDATE saved_filters SET filters=jsonb_set(filters,'{availability}','\"deleted\"') WHERE filters->>'availability'='missing'");
    }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Прежние категории удаления объединены.'); }
}
