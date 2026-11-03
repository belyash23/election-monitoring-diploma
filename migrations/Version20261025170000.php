<?php

declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261025170000 extends AbstractMigration
{
    public function getDescription(): string { return 'Русский поиск по формам слов с сохранением всех слов фразы, включая инициалы и предлоги.'; }
    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TEXT SEARCH DICTIONARY public.keyword_russian_stem (TEMPLATE=pg_catalog.snowball, Language=russian)");
        $this->addSql('CREATE TEXT SEARCH CONFIGURATION public.keyword_russian (COPY=pg_catalog.simple)');
        $this->addSql('ALTER TEXT SEARCH CONFIGURATION public.keyword_russian ALTER MAPPING FOR word,hword,hword_part WITH public.keyword_russian_stem');
    }
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TEXT SEARCH CONFIGURATION public.keyword_russian');
        $this->addSql('DROP TEXT SEARCH DICTIONARY public.keyword_russian_stem');
    }
}
