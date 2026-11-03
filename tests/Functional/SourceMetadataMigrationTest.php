<?php

declare(strict_types=1);
namespace App\Tests\Functional;

use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261025140000;
use Psr\Log\NullLogger;

final class SourceMetadataMigrationTest extends ApplicationTestCase
{
    public function testMigrationPreservesNamesTagsAndSavedFilters(): void
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261025140000.php';
        $db = $this->em()->getConnection();
        $db->beginTransaction();
        try {
            // Exercise the real migration against an isolated old schema, never the application tables.
            $db->executeStatement('CREATE SCHEMA source_metadata_migration_test');
            $db->executeStatement('SET LOCAL search_path TO source_metadata_migration_test');
            $db->executeStatement('CREATE TABLE source_types (id INT PRIMARY KEY, name VARCHAR(120))');
            $db->executeStatement('CREATE TABLE user_sources (id INT PRIMARY KEY, type_id INT, region VARCHAR(120), district VARCHAR(120), CONSTRAINT FK_8A507BF8C54C8C93 FOREIGN KEY (type_id) REFERENCES source_types(id))');
            $db->executeStatement('CREATE INDEX IDX_8A507BF8C54C8C93 ON user_sources(type_id)');
            $db->executeStatement('CREATE TABLE watch_entities (id INT, type VARCHAR(30), name VARCHAR(200))');
            $db->executeStatement('CREATE TABLE saved_filters (id INT, filters JSONB)');
            $db->executeStatement("INSERT INTO source_types VALUES (1, 'Произвольное имя')");
            $db->executeStatement("INSERT INTO user_sources VALUES (1,1,' Территория А ','Район Б'),(2,1,'Территория А','территория а'),(3,1,'','')");
            $db->executeStatement("INSERT INTO watch_entities VALUES (1,'candidate','Сущность')");
            $db->executeStatement(<<<'SQL'
                INSERT INTO saved_filters VALUES (1,'{"type":"1","district":"Район Б","status":"new"}'), (2,'{"type":"999","district":""}')
                SQL);
            $migration = new Version20261025140000($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) { $db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes()); }
            self::assertSame('Произвольное имя', $db->fetchOne('SELECT type FROM user_sources WHERE id=1'));
            self::assertSame(['Территория А','Район Б'], json_decode($db->fetchOne('SELECT tags FROM user_sources WHERE id=1'), true));
            self::assertSame(['Территория А'], json_decode($db->fetchOne('SELECT tags FROM user_sources WHERE id=2'), true));
            self::assertSame([], json_decode($db->fetchOne('SELECT tags FROM user_sources WHERE id=3'), true));
            self::assertEquals(['type'=>'Произвольное имя','tag'=>'Район Б','status'=>'new'], json_decode($db->fetchOne('SELECT filters FROM saved_filters WHERE id=1'), true));
            self::assertSame('{}', $db->fetchOne('SELECT filters::text FROM saved_filters WHERE id=2'));
            self::assertSame('Сущность', $db->fetchOne('SELECT name FROM watch_entities'));
        } finally { $db->rollBack(); }
    }
}
