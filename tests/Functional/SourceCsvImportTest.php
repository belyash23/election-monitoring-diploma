<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Sources\Entity\ImportRun;
use App\Sources\Entity\UserSource;
use App\Sources\Service\SourceCsvImporter;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class SourceCsvImportTest extends ApplicationTestCase
{
    use SourceFixtures;
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) { if (is_file($path)) { unlink($path); } }
        parent::tearDown();
    }
    private function csv(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sources-test-');
        file_put_contents($path, $contents); $this->temporaryFiles[] = $path;
        return $path;
    }

    public function testUploadReportsAddedDuplicateAndInvalidRows(): void
    {
        $user = $this->createUser();
        $path = $this->csv("\xEF\xBB\xBFurl;type;tags;name\nvk.com/club123;school;Самарская область;Первая школа\nvk.com/public123;Школа;Самарская область;Дубликат\nvk.com/id456;school;Регион;Профиль\nvk.com/id222;unknown;Регион;Неизвестный тип\n");
        $this->client->loginUser($user);
        $this->client->request('GET', '/sources/import');
        $this->client->submitForm('Импортировать', ['form[file]' => new UploadedFile($path, 'sources.csv', 'text/csv', test: true)]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-count="added"]', '1');
        self::assertSelectorTextSame('[data-count="duplicates"]', '1');
        self::assertSelectorTextSame('[data-count="errors"]', '2');
        self::assertSame(1, $this->em()->getRepository(UserSource::class)->count([]));
        $this->client->request('GET', '/sources/import');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('details');
    }

    public function testImportOfOneThousandSourcesIsRepeatableAndDoesNotRewriteUserData(): void
    {
        $user = $this->createUser();
        $csv = "url,type,tags\n";
        for ($id = 1; $id <= 1000; ++$id) { $csv .= 'vk.com/club'.$id.",school,Учебная территория|Район\n"; }
        $path = $this->csv($csv);
        $importer = static::getContainer()->get(SourceCsvImporter::class);
        $first = $importer->import($user->getWorkspace(), $path);
        self::assertSame(1000, $first->getAdded());
        self::assertSame(0, $first->getErrors());
        $second = $importer->import($user->getWorkspace(), $path);
        self::assertSame(0, $second->getAdded());
        self::assertSame(1000, $second->getDuplicates());
        self::assertSame(1000, $this->em()->getRepository(UserSource::class)->count([]));
    }

    public function testQuotedMultilineFieldsAndMixedRowErrorsDoNotAbortValidRows(): void
    {
        $user = $this->createUser();
        $path = $this->csv("url,type,tags,name\nvk.com/club1,school,Регион,\"Школа, корпус 1\nимени автора\"\nwrong,row\nvk.com/club2,school,Регион,Вторая\nvk.com/id3,school,,Некорректный адрес\n");
        $run = static::getContainer()->get(SourceCsvImporter::class)->import($user->getWorkspace(), $path);
        self::assertSame(2, $run->getAdded());
        self::assertSame(2, $run->getErrors());
    }

    public function testInvalidHeaderDoesNotImportAnything(): void
    {
        $user = $this->createUser();
        $path = $this->csv("url,type,region,url\nvk.com/club1,school,Регион,vk.com/club1\n");
        try { static::getContainer()->get(SourceCsvImporter::class)->import($user->getWorkspace(), $path); self::fail('Expected header rejection'); }
        catch (\InvalidArgumentException) { self::assertSame(0, $this->em()->getRepository(UserSource::class)->count([])); }
    }

    public function testArbitraryTypesAreAcceptedAndInvalidUtf8IsCountedAsError(): void
    {
        $user = $this->createUser();
        $path = $this->csv("url,type,tags\nvk.com/club1,school,Регион\nvk.com/club2,hospital,\xFF\nvk.com/club3,hospital,Регион\n");
        $run = static::getContainer()->get(SourceCsvImporter::class)->import($user->getWorkspace(), $path);
        self::assertSame(2, $run->getAdded());
        self::assertSame(1, $run->getErrors());
    }

    public function testImportReportBelongsOnlyToItsOwner(): void
    {
        $owner = $this->createUser(); $other = $this->createUser('other@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $run = new ImportRun($owner->getWorkspace());
        $this->em()->persist($run); $this->em()->flush();
        $this->client->loginUser($other);
        $this->client->request('GET', '/sources/imports/'.$run->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testCsvTypeIsStoredAsGivenWithoutCatalogLookup(): void
    {
        $user = $this->createUser();
        $run = static::getContainer()->get(SourceCsvImporter::class)->import($user->getWorkspace(), $this->csv("url,type,tags\nvk.com/club1,school,Регион\n"));
        self::assertSame(1, $run->getAdded());
        self::assertSame('school', $this->em()->getRepository(UserSource::class)->findOneBy([])->getType());
    }

    public function testRowLimitIsBoundedAndCountsEverySkippedRecord(): void
    {
        $user = $this->createUser();
        $csv = "url,type,tags\n\n";
        for ($id = 1; $id <= 5002; ++$id) { $csv .= 'vk.com/club'.$id.",school,Регион\n"; }
        $run = static::getContainer()->get(SourceCsvImporter::class)->import($user->getWorkspace(), $this->csv($csv));
        self::assertSame(5000, $run->getAdded());
        self::assertSame(2, $run->getErrors());
        self::assertCount(2, $run->getErrorDetails());
    }

    public function testEmptyUploadIsRejectedAsAFormError(): void
    {
        $this->client->loginUser($this->createUser());
        $this->client->request('GET', '/sources/import');
        $this->client->submitForm('Импортировать');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Выберите CSV-файл');
    }
}
