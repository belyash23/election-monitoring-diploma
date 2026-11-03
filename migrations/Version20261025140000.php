<?php

declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261025140000 extends AbstractMigration
{
    public function getDescription(): string { return 'Свободный тип и теги источников вместо справочника и территорий; удаление типа сущности.'; }
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE user_sources ADD type VARCHAR(120) DEFAULT '' NOT NULL, ADD tags JSONB DEFAULT '[]' NOT NULL");
        $this->addSql('UPDATE user_sources us SET type = st.name FROM source_types st WHERE st.id = us.type_id');
        $this->addSql("UPDATE user_sources SET tags = (SELECT COALESCE(jsonb_agg(label ORDER BY ord), '[]'::jsonb) FROM (SELECT DISTINCT ON (LOWER(BTRIM(value))) BTRIM(value) AS label, ord FROM (VALUES (region, 1), (district, 2)) old(value, ord) WHERE BTRIM(value) <> '' ORDER BY LOWER(BTRIM(value)), ord) labels)");
        // Convert saved filters while the type dictionary is still present.
        $this->addSql("UPDATE saved_filters sf SET filters = (sf.filters - 'type' - 'district') || CASE WHEN st.name IS NOT NULL THEN jsonb_build_object('type', st.name) ELSE '{}'::jsonb END || CASE WHEN COALESCE(sf.filters->>'district', '') <> '' THEN jsonb_build_object('tag', sf.filters->>'district') ELSE '{}'::jsonb END FROM (SELECT f.id, t.name FROM saved_filters f LEFT JOIN source_types t ON t.id::text = f.filters->>'type') st WHERE st.id = sf.id");
        $this->addSql('ALTER TABLE user_sources DROP CONSTRAINT FK_8A507BF8C54C8C93');
        $this->addSql('DROP INDEX IDX_8A507BF8C54C8C93');
        $this->addSql('ALTER TABLE user_sources DROP type_id, DROP region, DROP district, ALTER type DROP DEFAULT, ALTER tags DROP DEFAULT');
        $this->addSql('DROP TABLE source_types');
        $this->addSql('ALTER TABLE watch_entities DROP type');
    }
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Произвольные теги и текстовые типы не восстанавливают старый справочник и типы сущностей. Используйте резервную копию.');
    }
}
