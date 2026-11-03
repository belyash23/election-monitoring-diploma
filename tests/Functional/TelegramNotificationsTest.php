<?php

declare(strict_types=1);
namespace App\Tests\Functional;

use App\Notifications\Channel\NotificationChannelInterface;
use App\Notifications\Channel\TelegramNotificationChannel;
use App\Notifications\Handler\SendNotificationHandler;
use App\Notifications\Message\SendNotification;
use App\Notifications\Service\NotificationOutbox;
use App\Notifications\Service\TelegramApiClient;
use App\Notifications\Service\TelegramConfiguration;
use App\Notifications\Service\TelegramPoller;
use App\Notifications\Service\TelegramSubscriptions;
use App\Notifications\Service\TechnicalDigest;
use App\Notifications\Value\TelegramFailure;
use App\Integration\Service\FailedSearches;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

final class TelegramNotificationsTest extends ApplicationTestCase
{
    private function setupTelegram(): array
    {
        $user = $this->createUser(); $db = $this->em()->getConnection();
        $config = new TelegramConfiguration('123456:telegram-test-secret-123456789', 'MonitoringTestBot', 'test-secret');
        $locks = new LockFactory(new InMemoryStore());
        $subscriptions = new TelegramSubscriptions($db, $config, $locks);
        $outbox = new NotificationOutbox($db, $config, $subscriptions, static::getContainer()->get(MessageBusInterface::class));
        return [$user,$config,$subscriptions,$outbox,$locks];
    }
    private function connect($user, TelegramSubscriptions $subscriptions, string $chat = '12345'): void
    {
        $code = $subscriptions->begin($user->getWorkspace()->getId(), $user->getTimezone()); $subscriptions->connectFromLink($code,$chat);
    }
    private function delivery($user, NotificationOutbox $outbox): int { return $outbox->manual($user->getWorkspace()->getId(),bin2hex(random_bytes(16))); }
    private function handler($config,$subscriptions,$channel): SendNotificationHandler { return new SendNotificationHandler($this->em()->getConnection(),$config,$subscriptions,static::getContainer()->get(TechnicalDigest::class),$channel); }
    public function testContainerCannotUseRealTelegramTokenOrHttpClient(): void
    {
        self::assertFalse(static::getContainer()->get(TelegramConfiguration::class)->ready()); self::assertInstanceOf(MockHttpClient::class,static::getContainer()->get('telegram.http'));
    }
    public function testOneTimePrivateChatClaimRequiresWebConfirmationAndExpires(): void
    {
        [$user,$config,$subscriptions] = $this->setupTelegram(); $ws = $user->getWorkspace()->getId();
        $code = $subscriptions->begin($ws,$user->getTimezone()); $row = $subscriptions->get($ws,$user->getTimezone());
        self::assertSame(hash('sha256',$code),$row['link_hash']); self::assertStringNotContainsString($code,json_encode($row));
        $subscriptions->claim($code,'12345'); $subscriptions->claim($code,'99999'); $row = $subscriptions->get($ws,$user->getTimezone()); self::assertSame('12345',$row['pending_chat_id']); self::assertNull($row['chat_id']); self::assertFalse($subscriptions->connected($row));
        $subscriptions->confirm($ws); $row = $subscriptions->get($ws,$user->getTimezone()); self::assertTrue($subscriptions->connected($row)); self::assertTrue($row['enabled']); self::assertNull($row['pending_chat_id']);
        $code = $subscriptions->begin($ws,$user->getTimezone()); $this->em()->getConnection()->executeStatement("UPDATE telegram_subscriptions SET link_expires_at = CURRENT_TIMESTAMP - INTERVAL '1 minute'"); $subscriptions->claim($code,'99999');
        $this->expectException(\DomainException::class); $subscriptions->confirm($ws);
    }
    public function testAChatCannotBeAssignedToTwoWorkspaces(): void
    {
        [$user,,$subscriptions] = $this->setupTelegram(); $this->connect($user,$subscriptions); $other = $this->createUser('other@example.test'); $code = $subscriptions->begin($other->getWorkspace()->getId(),$other->getTimezone()); $subscriptions->claim($code,'12345');
        $this->expectException(\DomainException::class); $subscriptions->confirm($other->getWorkspace()->getId());
    }
    public function testDailyPlanningUsesLocalTimePreviousDayAndDoesNotDuplicate(): void
    {
        [$user,,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $subscriptions->settings($user->getWorkspace()->getId(),true,'09:00','Europe/Samara');
        $outbox->schedule(new \DateTimeImmutable('2026-10-25 04:59:00 UTC')); self::assertSame(0,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM notification_deliveries'));
        $outbox->schedule(new \DateTimeImmutable('2026-10-25 05:00:00 UTC')); $outbox->schedule(new \DateTimeImmutable('2026-10-25 20:00:00 UTC'));
        $row = $this->em()->getConnection()->fetchAssociative('SELECT * FROM notification_deliveries'); self::assertSame(1,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM notification_deliveries')); self::assertSame('daily:2026-10-25',$row['dedupe_key']); self::assertSame('2026-10-24',$row['report_date']); self::assertSame('2026-10-23 20:00:00',$row['period_start']); self::assertSame('2026-10-24 20:00:00',$row['period_end']);
    }
    public function testDstRepeatedHourSchedulesOnlyOnceAndSkippedHourCatchesUp(): void
    {
        [$user,,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $subscriptions->settings($user->getWorkspace()->getId(),true,'02:30','Europe/Berlin');
        $outbox->schedule(new \DateTimeImmutable('2026-10-25 00:30:00 UTC')); $outbox->schedule(new \DateTimeImmutable('2026-10-25 01:30:00 UTC')); self::assertSame(1,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM notification_deliveries'));
        $outbox->schedule(new \DateTimeImmutable('2027-03-28 01:00:00 UTC')); self::assertSame(2,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM notification_deliveries'));
    }
    public function testManualRequestIsIdempotentAndHasCooldown(): void
    {
        [$user,,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $id = $outbox->manual($user->getWorkspace()->getId(),'same-request'); self::assertSame($id,$outbox->manual($user->getWorkspace()->getId(),'same-request'));
        $this->expectException(\DomainException::class); $outbox->manual($user->getWorkspace()->getId(),'another-request');
    }
    public function testSuccessfulDeliveryUsesMessengerIdsAndCannotBeSentTwice(): void
    {
        [$user,$config,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $id = $this->delivery($user,$outbox); $outbox->dispatch();
        $envelopes = static::getContainer()->get('messenger.transport.async')->getSent(); self::assertCount(1,$envelopes); self::assertInstanceOf(SendNotification::class,$envelopes[0]->getMessage()); self::assertStringNotContainsString('12345',serialize($envelopes[0]->getMessage()));
        $channel = $this->createMock(NotificationChannelInterface::class); $channel->expects(self::once())->method('send')->with('12345',self::callback(fn ($text) => str_contains($text,'Активных источников')))->willReturn('77');
        $handler = $this->handler($config,$subscriptions,$channel); $handler(new SendNotification($id)); $handler(new SendNotification($id));
        self::assertSame('sent',$this->em()->getConnection()->fetchOne('SELECT state FROM notification_deliveries')); self::assertSame(1,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM notification_attempts'));
    }
    public function testRateLimitUsesBackoffAndOnlyKnownFailuresAreRetried(): void
    {
        [$user,$config,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $id = $this->delivery($user,$outbox); $outbox->dispatch();
        $channel = $this->createStub(NotificationChannelInterface::class); $channel->method('send')->willThrowException(new TelegramFailure('rate_limit',true,retryAfter:120));
        ($this->handler($config,$subscriptions,$channel))(new SendNotification($id)); $row = $this->em()->getConnection()->fetchAssociative('SELECT * FROM notification_deliveries'); self::assertSame('queued',$row['state']); self::assertSame(1,$row['attempts']); self::assertGreaterThanOrEqual(time()+119,strtotime($row['available_at'].' UTC'));
        $outbox->dispatch(); self::assertSame('queued',$this->em()->getConnection()->fetchOne('SELECT state FROM notification_deliveries'));
    }
    public function testAmbiguousNetworkOutcomeNeverAutomaticallyResends(): void
    {
        [$user,$config,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $id = $this->delivery($user,$outbox); $outbox->dispatch();
        $channel = $this->createMock(NotificationChannelInterface::class); $channel->expects(self::once())->method('send')->willThrowException(new TelegramFailure('network_error',uncertain:true));
        $handler = $this->handler($config,$subscriptions,$channel); $handler(new SendNotification($id)); $outbox->dispatch(); $handler(new SendNotification($id)); self::assertSame('uncertain',$this->em()->getConnection()->fetchOne('SELECT state FROM notification_deliveries')); self::assertFalse($outbox->retryFailed($id));
    }
    public function testCrashDuringSendBecomesUncertainButUnsentLeaseIsReclaimed(): void
    {
        [$user,,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $id = $this->delivery($user,$outbox); $outbox->dispatch(); $this->em()->getConnection()->executeStatement("UPDATE notification_deliveries SET state = 'sending', lease_until = CURRENT_TIMESTAMP - INTERVAL '1 minute'"); $outbox->dispatch(); self::assertSame('uncertain',$this->em()->getConnection()->fetchOne('SELECT state FROM notification_deliveries'));
        $this->em()->getConnection()->executeStatement("UPDATE notification_deliveries SET state = 'dispatched', lease_until = CURRENT_TIMESTAMP - INTERVAL '1 minute'"); $outbox->dispatch(); self::assertSame('dispatched',$this->em()->getConnection()->fetchOne('SELECT state FROM notification_deliveries'));
    }
    public function testDisconnectRevokesQueuedDeliveryAndBindingVersion(): void
    {
        [$user,$config,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $id = $this->delivery($user,$outbox); $outbox->dispatch(); $subscriptions->disconnect($user->getWorkspace()->getId());
        $channel = $this->createMock(NotificationChannelInterface::class); $channel->expects(self::never())->method('send'); ($this->handler($config,$subscriptions,$channel))(new SendNotification($id)); self::assertSame('cancelled',$this->em()->getConnection()->fetchOne('SELECT state FROM notification_deliveries'));
    }
    public function testDisabledUserOrChangedBotCannotReceiveQueuedSummary(): void
    {
        [$user,$config,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $id = $this->delivery($user,$outbox); $outbox->dispatch(); $this->em()->getConnection()->executeStatement('UPDATE users SET active = FALSE');
        $channel = $this->createMock(NotificationChannelInterface::class); $channel->expects(self::never())->method('send'); ($this->handler($config,$subscriptions,$channel))(new SendNotification($id)); self::assertSame('cancelled',$this->em()->getConnection()->fetchOne('SELECT state FROM notification_deliveries'));
        $changed = new TelegramConfiguration('123456:changed-test-secret-123456789','MonitoringTestBot','test-secret'); self::assertFalse((new TelegramSubscriptions($this->em()->getConnection(),$changed,new LockFactory(new InMemoryStore())))->connected($subscriptions->get($user->getWorkspace()->getId(),$user->getTimezone())));
    }
    public function testPrivatePollConnectsCodeButIgnoresGroupsAndDoesNotStoreMessages(): void
    {
        [$user,$config,$subscriptions,$outbox,$locks] = $this->setupTelegram(); $code = $subscriptions->begin($user->getWorkspace()->getId(),$user->getTimezone());
        $message = ['chat'=>['id'=>12345,'type'=>'private'],'from'=>['id'=>12345,'is_bot'=>false],'text'=>'/start '.$code];
        $http = new MockHttpClient(new MockResponse(json_encode(['ok'=>true,'result'=>[['update_id'=>1,'message'=>array_replace_recursive($message,['chat'=>['type'=>'group']])],['update_id'=>2,'message'=>$message]]])));
        (new TelegramPoller($this->em()->getConnection(),$config,new TelegramApiClient($http,$config),$subscriptions,$outbox,$locks))->poll();
        self::assertSame('12345',$subscriptions->get($user->getWorkspace()->getId(),$user->getTimezone())['chat_id']); self::assertTrue($subscriptions->connected($subscriptions->get($user->getWorkspace()->getId(),$user->getTimezone()))); self::assertSame(3,$this->em()->getConnection()->fetchOne('SELECT next_offset FROM telegram_bot_state')); self::assertStringNotContainsString($code,json_encode($this->em()->getConnection()->fetchAllAssociative('SELECT * FROM telegram_bot_state')));
    }
    public function testApiUsesUntracedPostAndDoesNotRetainTokenFromExceptions(): void
    {
        [, $config] = $this->setupTelegram();
        $http = new MockHttpClient(function ($method,$url,$options) {
            self::assertSame('POST',$method); self::assertStringStartsWith('https://api.telegram.org/bot',$url); parse_str($options['body'],$params); self::assertSame('12345',$params['chat_id']); self::assertArrayNotHasKey('parse_mode',$params);
            return new MockResponse('{"ok":true,"result":{"message_id":7,"chat":{"id":12345}}}');
        });
        self::assertSame('7',(new TelegramNotificationChannel(new TelegramApiClient($http,$config)))->send('12345','Техническая сводка'));
        $api = new TelegramApiClient(new MockHttpClient(fn () => throw new TransportException('token-secret request body')),$config);
        try { $api->call('sendMessage',['chat_id'=>'12345','text'=>'private']); self::fail('Expected safe error'); } catch (TelegramFailure $error) { self::assertSame('network_error',$error->kind); self::assertTrue($error->uncertain); self::assertNull($error->getPrevious()); self::assertStringNotContainsString('token-secret',$error->getMessage()); }
    }
    public function testSettingsUiRequiresCsrfAndShowsOnlyOwnDeliveryHistory(): void
    {
        [$user,$config,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $id = $this->delivery($user,$outbox);
        $this->client->disableReboot(); static::getContainer()->set(TelegramConfiguration::class,$config);
        $this->client->loginUser($user); $this->client->request('POST','/notifications/telegram/disconnect'); self::assertResponseStatusCodeSame(403);
        $crawler = $this->client->request('GET','/notifications/telegram'); self::assertResponseIsSuccessful(); self::assertStringContainsString('no-store',$this->client->getResponse()->headers->get('Cache-Control'));
        $form = $crawler->filter('form[data-autosave="telegram"]')->form(); $form['form[time]']='18:30'; $form['form[timezone]']='Europe/Berlin'; $this->client->submit($form); self::assertResponseStatusCodeSame(303);
        $row = $subscriptions->get($user->getWorkspace()->getId(),$user->getTimezone()); self::assertSame('18:30',$row['delivery_time']); self::assertSame('Europe/Berlin',$row['timezone']);
        $other = $this->createUser('other@example.test'); $this->client->loginUser($other); $this->client->request('GET','/notifications/telegram'); self::assertResponseIsSuccessful(); self::assertStringNotContainsString('…2345',$this->client->getResponse()->getContent()); $this->client->request('GET','/admin/notifications'); self::assertResponseStatusCodeSame(404);
    }
    public function testPrivateSummaryCommandIsDeduplicatedAndStopRevokesBinding(): void
    {
        [$user,$config,$subscriptions,$outbox,$locks] = $this->setupTelegram(); $this->connect($user,$subscriptions);
        $this->em()->getConnection()->executeStatement("UPDATE telegram_subscriptions SET confirmed_at = CURRENT_TIMESTAMP - INTERVAL '1 minute'");
        $message = ['chat'=>['id'=>12345,'type'=>'private'],'from'=>['id'=>12345,'is_bot'=>false],'date'=>time(),'text'=>'/summary'];
        $http = new MockHttpClient([new MockResponse(json_encode(['ok'=>true,'result'=>[['update_id'=>10,'message'=>$message]]])),new MockResponse(json_encode(['ok'=>true,'result'=>[['update_id'=>10,'message'=>$message],['update_id'=>11,'message'=>array_replace($message,['text'=>'/stop'])]]]))]);
        $poller = new TelegramPoller($this->em()->getConnection(),$config,new TelegramApiClient($http,$config),$subscriptions,$outbox,$locks); $poller->poll(); $poller->poll();
        self::assertSame(1,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM notification_deliveries')); self::assertSame('cancelled',$this->em()->getConnection()->fetchOne('SELECT state FROM notification_deliveries')); self::assertNull($subscriptions->get($user->getWorkspace()->getId(),$user->getTimezone())['chat_id']);
    }
    public function testPollerHonorsRetryAfterAndDoesNotMakeRepeatedRequests(): void
    {
        [$user,$config,$subscriptions,$outbox,$locks] = $this->setupTelegram(); $this->connect($user,$subscriptions);
        $http = new MockHttpClient(new MockResponse('{"ok":false,"error_code":429,"description":"SECRET","parameters":{"retry_after":120}}'));
        $poller = new TelegramPoller($this->em()->getConnection(),$config,new TelegramApiClient($http,$config),$subscriptions,$outbox,$locks); $poller->poll(); $poller->poll();
        self::assertSame(1,$http->getRequestsCount()); $state = $this->em()->getConnection()->fetchAssociative('SELECT * FROM telegram_bot_state'); self::assertSame('rate_limit',$state['last_error']); self::assertGreaterThanOrEqual(time()+119,strtotime($state['next_poll_at'].' UTC')); self::assertStringNotContainsString('SECRET',json_encode($state));
    }
    public function testFiveKnownFailuresStopAndAdminRetryHasFreshAttemptNumber(): void
    {
        [$user,$config,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $id = $this->delivery($user,$outbox);
        $channel = $this->createMock(NotificationChannelInterface::class); $channel->expects(self::exactly(5))->method('send')->willThrowException(new TelegramFailure('server_error',true)); $handler = $this->handler($config,$subscriptions,$channel);
        for ($i=1;$i<=5;$i++) {
            $outbox->dispatch(); try { $handler(new SendNotification($id)); } catch (UnrecoverableMessageHandlingException $error) { self::assertSame(5,$i); self::assertNull($error->getPrevious()); }
            if ($i<5) { $this->em()->getConnection()->executeStatement("UPDATE notification_deliveries SET available_at = date_trunc('second', CURRENT_TIMESTAMP AT TIME ZONE 'UTC')"); }
        }
        self::assertSame('failed',$this->em()->getConnection()->fetchOne('SELECT state FROM notification_deliveries')); self::assertTrue($outbox->retryFailed($id)); $outbox->dispatch();
        $success = $this->createStub(NotificationChannelInterface::class); $success->method('send')->willReturn('90'); ($this->handler($config,$subscriptions,$success))(new SendNotification($id)); self::assertSame('sent',$this->em()->getConnection()->fetchOne('SELECT state FROM notification_deliveries')); self::assertSame(6,$this->em()->getConnection()->fetchOne('SELECT MAX(number) FROM notification_attempts'));
    }
    public function testForbiddenChatDisablesDailyDeliveryAndDoesNotRetry(): void
    {
        [$user,$config,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $id = $this->delivery($user,$outbox); $outbox->dispatch();
        $channel = $this->createStub(NotificationChannelInterface::class); $channel->method('send')->willThrowException(new TelegramFailure('forbidden'));
        try { ($this->handler($config,$subscriptions,$channel))(new SendNotification($id)); self::fail('Expected terminal error'); } catch (UnrecoverableMessageHandlingException) {}
        self::assertFalse($subscriptions->get($user->getWorkspace()->getId(),$user->getTimezone())['enabled']); self::assertSame('failed',$this->em()->getConnection()->fetchOne('SELECT state FROM notification_deliveries'));
    }
    public function testDigestContainsOnlyOwnTechnicalCountersAndNoUserText(): void
    {
        [$user,,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $other = $this->createUser('other@example.test');

        $tester = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(static::$kernel))->find('app:seed-demo')); self::assertSame(0,$tester->execute(['email'=>$user->getEmail(),'--posts'=>12])); self::assertSame(0,$tester->execute(['email'=>$other->getEmail(),'--posts'=>24]));
        $id = $this->delivery($user,$outbox); $row = $this->em()->getConnection()->fetchAssociative('SELECT * FROM notification_deliveries WHERE id = :id',['id'=>$id]);
        $row['period_start'] = (new \DateTimeImmutable('-1 day UTC'))->format('Y-m-d H:i:s'); $row['period_end'] = (new \DateTimeImmutable('+1 day UTC'))->format('Y-m-d H:i:s');
        $text = static::getContainer()->get(TechnicalDigest::class)->render($row); self::assertStringContainsString('Новых публикаций: 11',$text); self::assertStringNotContainsString('Демонстрационная программа',$text); self::assertStringNotContainsString('Синтетический',$text); self::assertStringNotContainsString($other->getEmail(),$text); self::assertStringNotContainsString('http',$text);
        self::assertArrayNotHasKey('text',$row); self::assertArrayNotHasKey('chat_id',$row);
    }
    public function testDisableDailyKeepsExplicitManualRequestAvailable(): void
    {
        [$user,$config,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $subscriptions->settings($user->getWorkspace()->getId(),false,'09:00','Europe/Samara'); $outbox->schedule(new \DateTimeImmutable('2026-10-25 12:00 UTC')); self::assertSame(0,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM notification_deliveries'));
        $id = $this->delivery($user,$outbox); $outbox->dispatch(); $channel = $this->createMock(NotificationChannelInterface::class); $channel->expects(self::once())->method('send')->willReturn('10'); ($this->handler($config,$subscriptions,$channel))(new SendNotification($id));
    }
    public function testExpiredQueuedNotificationIsCancelledWithoutSending(): void
    {
        [$user,$config,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $id = $this->delivery($user,$outbox); $outbox->dispatch(); $this->em()->getConnection()->executeStatement("UPDATE notification_deliveries SET expires_at = CURRENT_TIMESTAMP - INTERVAL '1 minute'");
        $channel = $this->createMock(NotificationChannelInterface::class); $channel->expects(self::never())->method('send'); ($this->handler($config,$subscriptions,$channel))(new SendNotification($id)); self::assertSame('cancelled',$this->em()->getConnection()->fetchOne('SELECT state FROM notification_deliveries'));
    }
    public function testHttpConnectionFlowManualRequestAndDuplicatePost(): void
    {
        [$user,$config] = $this->setupTelegram(); $this->client->disableReboot(); static::getContainer()->set(TelegramConfiguration::class,$config); $this->client->loginUser($user);
        $crawler=$this->client->request('GET','/notifications/telegram'); self::assertResponseIsSuccessful();
        self::assertSame('no-referrer',$this->client->getResponse()->headers->get('Referrer-Policy'));
        $href=$crawler->filter('a[href^="https://t.me/"]')->attr('href');
        preg_match('/start=([a-f0-9]{48})/',$href,$matches); self::assertCount(2,$matches);
        static::getContainer()->get(TelegramSubscriptions::class)->connectFromLink($matches[1],'12345');
        static::getContainer()->get(TelegramSubscriptions::class)->connectFromLink($matches[1],'67890');
        self::assertSame('12345',$this->em()->getConnection()->fetchOne('SELECT chat_id FROM telegram_subscriptions'));
        $this->client->request('GET','/notifications/telegram/status'); self::assertResponseIsSuccessful();
        self::assertTrue(json_decode($this->client->getResponse()->getContent(),true)['connected']);
        $crawler=$this->client->request('GET','/notifications/telegram'); self::assertSelectorNotExists('form[action="/notifications/telegram/confirm"]');
        $form=$crawler->filter('#telegram-summary-form')->form(); $values=$form->getPhpValues(); $this->client->submit($form); self::assertResponseStatusCodeSame(303);
        $this->client->request('POST','/notifications/telegram/summary',$values); self::assertResponseStatusCodeSame(303);
        self::assertSame(1,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM notification_deliveries'));
    }
    public function testMissingConfigurationMakesNoRequestAndAdminStatusIsSafe(): void
    {
        $config = new TelegramConfiguration('','', 'secret'); $http = new MockHttpClient(); try { (new TelegramApiClient($http,$config))->call('getUpdates',[]); self::fail('Missing token accepted'); } catch (TelegramFailure $error) { self::assertSame('not_configured',$error->kind); } self::assertSame(0,$http->getRequestsCount());
        $admin = $this->createUser('admin@example.test',['ROLE_ADMIN']); $this->client->loginUser($admin); $this->client->request('GET','/admin/notifications'); self::assertResponseStatusCodeSame(404);
    }

    public function testFailedTransportRetryUsesOutboxAndPreservesSentNotifications(): void
    {
        [$user,,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $id = $this->delivery($user,$outbox);
        $db = $this->em()->getConnection(); $db->executeStatement("UPDATE notification_deliveries SET state = 'failed', attempts = 5");
        $transport = static::getContainer()->get('messenger.transport.failed'); $envelope = $transport->send(new Envelope(new SendNotification($id))); $transportId = (string) $envelope->last(TransportMessageIdStamp::class)->getId();
        $failed = static::getContainer()->get(FailedSearches::class); self::assertSame('Telegram',$failed->listing()[0]['kind']); self::assertTrue($failed->retry($transportId)); self::assertSame('queued',$db->fetchOne('SELECT state FROM notification_deliveries')); self::assertSame([],$failed->listing());
        $db->executeStatement("UPDATE notification_deliveries SET state = 'sent'"); $envelope = $transport->send(new Envelope(new SendNotification($id))); self::assertTrue($failed->retry((string) $envelope->last(TransportMessageIdStamp::class)->getId())); self::assertSame('sent',$db->fetchOne('SELECT state FROM notification_deliveries'));
    }
    public function testMalformedSendResponseIsAmbiguousAndWebhookConflictIsSanitized(): void
    {
        [, $config] = $this->setupTelegram();
        $api = new TelegramApiClient(new MockHttpClient(new MockResponse('not JSON')),$config);
        try { $api->call('sendMessage',['chat_id'=>'12345','text'=>'safe']); self::fail('Expected invalid response'); } catch (TelegramFailure $error) { self::assertTrue($error->uncertain); self::assertFalse($error->retryable); }
        $api = new TelegramApiClient(new MockHttpClient(new MockResponse('{"ok":false,"error_code":409,"description":"token-SECRET"}')),$config);
        try { $api->call('getUpdates',[]); self::fail('Expected conflict'); } catch (TelegramFailure $error) { self::assertSame('poll_conflict',$error->kind); self::assertStringNotContainsString('SECRET',$error->getMessage()); }
    }
    public function testSendRechecksChangedDeliveryTimeWithoutConsumingAttempt(): void
    {
        [$user,$config,$subscriptions,$outbox] = $this->setupTelegram(); $this->connect($user,$subscriptions); $ws=$user->getWorkspace()->getId();
        $subscriptions->settings($ws,true,'00:00','UTC'); $outbox->schedule(); $outbox->dispatch();
        $id = (int) $this->em()->getConnection()->fetchOne('SELECT id FROM notification_deliveries');
        $subscriptions->settings($ws,true,'23:59','UTC');
        if (gmdate('H:i') === '23:59') { self::assertTrue(true); return; }
        $channel = $this->createMock(NotificationChannelInterface::class); $channel->expects(self::never())->method('send'); ($this->handler($config,$subscriptions,$channel))(new SendNotification($id));
        $row = $this->em()->getConnection()->fetchAssociative('SELECT * FROM notification_deliveries'); self::assertSame('queued',$row['state']); self::assertSame(0,$row['attempts']);
    }

    public function testLongRetryAfterIsNotShortened(): void
    {
        [, $config] = $this->setupTelegram(); $api = new TelegramApiClient(new MockHttpClient(new MockResponse('{"ok":false,"error_code":429,"parameters":{"retry_after":7200}}')),$config);
        try { $api->call('sendMessage',['chat_id'=>'12345','text'=>'safe']); self::fail('Expected rate limit'); } catch (TelegramFailure $error) { self::assertSame(7200,$error->retryAfter); self::assertTrue($error->retryable); self::assertFalse($error->uncertain); }
    }

}
