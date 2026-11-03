<?php

declare(strict_types=1);
namespace App\Tests\Functional;

use App\Integration\Service\SearchPlanner;
use App\Integration\Value\Publication;
use App\Integration\Value\WallSnapshot;
use App\Publications\Service\PublicationStore;
use App\Publications\Service\TextRetention;

final class WallObservationTest extends ApplicationTestCase
{
    use SourceFixtures;
    private function setupPosts(): array
    {
        $user = $this->createUser(); $source = $this->source($user); $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE sources SET verified = TRUE, verified_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC'");
        $alias = $this->alias($this->watchEntity($user),'Искомая фраза'); $alias->getSubscription()->addSource($source); $this->em()->flush();
        $run = static::getContainer()->get(SearchPlanner::class)->request($source->getId());
        $task = (int) $db->fetchOne('SELECT task_id FROM search_run_tasks WHERE run_id = :run',['run'=>$run]);
        $db->transactional(fn () => static::getContainer()->get(PublicationStore::class)->store($task,[$this->post(1,'2026-01-03'),$this->post(2,'2025-01-01'),$this->post(3,'2026-01-01')]));
        return [$user,$task];
    }
    private function post(int $id,string $date,string $text='Искомая фраза',bool $pinned=false): Publication { return new Publication(-123,$id,new \DateTimeImmutable($date.' UTC'),$text,pinned:$pinned); }
    private function observe(int $task,WallSnapshot $snapshot): void { $this->em()->getConnection()->transactional(fn () => static::getContainer()->get(PublicationStore::class)->observe($task,$snapshot)); }
    public function testMissingWithinCoveredRangeDoesNotMarkOlderOrBoundaryPostsDeleted(): void
    {
        [, $task] = $this->setupPosts();
        $this->observe($task,new WallSnapshot(123,[$this->post(90,'2026-01-01'),$this->post(91,'2026-01-05'),$this->post(92,'2020-01-01','Закреплённый',true)]));
        self::assertSame(['deleted','available','available'],$this->em()->getConnection()->fetchFirstColumn('SELECT availability FROM posts ORDER BY external_id'));
        self::assertSame(['deleted'],$this->em()->getConnection()->fetchFirstColumn('SELECT kind FROM post_observations'));
        $this->observe($task,new WallSnapshot(123,[$this->post(90,'2026-01-01'),$this->post(91,'2026-01-05')])); self::assertSame(1,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM post_observations'));
    }
    public function testExplicitDeletionAndRestorationAreRecordedWithoutRemovingUserData(): void
    {
        [, $task] = $this->setupPosts();
        $this->observe($task,new WallSnapshot(123,[],[2])); self::assertSame('deleted',$this->em()->getConnection()->fetchOne('SELECT availability FROM posts WHERE external_id = 2'));
        $this->observe($task,new WallSnapshot(123,[$this->post(2,'2025-01-01')])); self::assertSame('available',$this->em()->getConnection()->fetchOne('SELECT availability FROM posts WHERE external_id = 2'));
        self::assertSame(['deleted','restored'],$this->em()->getConnection()->fetchFirstColumn('SELECT kind FROM post_observations ORDER BY id')); self::assertSame(3,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM user_posts'));
    }
    public function testEditedNonmatchingTextUpdatesVersionsAndKeepsDeadline(): void
    {
        [$user,$task] = $this->setupPosts(); $db = $this->em()->getConnection(); $expiry = $db->fetchOne('SELECT expires_at FROM user_posts WHERE id = 1');
        $snapshot = new WallSnapshot(123,[$this->post(1,'2026-01-03','Новый текст без ключевых слов')]);
        $this->observe($task,$snapshot); $this->observe($task,$snapshot);
        self::assertSame(4,$db->fetchOne('SELECT COUNT(*) FROM post_versions')); self::assertSame(['edited'],$db->fetchFirstColumn('SELECT kind FROM post_observations'));
        self::assertSame($expiry,$db->fetchOne('SELECT expires_at FROM user_posts WHERE id = 1')); self::assertNotNull($db->fetchOne('SELECT edited_at FROM posts WHERE external_id = 1'));
        self::assertSame('Новый текст без ключевых слов',static::getContainer()->get(TextRetention::class)->versions($user->getWorkspace(),1)[1]['body']);
    }
    public function testEmptyIncompletePageAndChangedBindingsCannotImplyDeletion(): void
    {
        [, $task] = $this->setupPosts();
        $this->observe($task,new WallSnapshot(123,[])); self::assertSame(0,$this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM posts WHERE availability <> 'available'"));
        $this->em()->getConnection()->executeStatement('UPDATE watch_aliases SET active = FALSE');
        $this->observe($task,new WallSnapshot(123,[],[1],true)); self::assertSame(0,$this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM posts WHERE availability <> 'available'"));
    }
    public function testCompleteEmptyWallMarksPostsDeleted(): void
    {
        [, $task] = $this->setupPosts(); $this->observe($task,new WallSnapshot(123,[],[],true));
        self::assertSame(['deleted','deleted','deleted'],$this->em()->getConnection()->fetchFirstColumn('SELECT availability FROM posts ORDER BY id'));
    }
    public function testExpiredTextIsNotRestoredByObservationOfAnEdit(): void
    {
        [, $task] = $this->setupPosts(); $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE user_posts SET first_seen_at = CURRENT_TIMESTAMP - INTERVAL '10 days', expires_at = CURRENT_TIMESTAMP - INTERVAL '3 days'"); static::getContainer()->get(TextRetention::class)->clean();
        $this->observe($task,new WallSnapshot(123,[$this->post(1,'2026-01-03','Новая редакция после срока')]));
        self::assertSame(0,$db->fetchOne('SELECT COUNT(*) FROM post_contents WHERE body IS NOT NULL')); self::assertNotNull($db->fetchOne('SELECT edited_at FROM posts WHERE external_id = 1'));
    }
    public function testVkEditTimestampWithoutTextChangeDoesNotCreateDuplicateVersion(): void
    {
        [, $task] = $this->setupPosts();
        $publication = new Publication(-123,1,new \DateTimeImmutable('2026-01-03 UTC'),'Искомая фраза',editedAt:new \DateTimeImmutable('2026-02-01 UTC'));
        $this->observe($task,new WallSnapshot(123,[$publication])); $this->observe($task,new WallSnapshot(123,[$publication]));
        self::assertSame(3,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM post_versions'));
        self::assertSame(['edited_metadata'],$this->em()->getConnection()->fetchFirstColumn('SELECT kind FROM post_observations'));
    }

}
