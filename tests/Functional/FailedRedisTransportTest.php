<?php

declare(strict_types=1);
namespace App\Tests\Functional;

use App\Integration\Message\ExecuteVkSearchBatch;
use App\Integration\Service\FailedSearches;
use App\Integration\Transport\ListableFailedTransport;
use App\Notifications\Service\NotificationOutbox;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Messenger\Bridge\Redis\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

final class FailedRedisTransportTest extends ApplicationTestCase
{
    public function testListingDoesNotConsumeAndAcknowledgementRemovesOnlySelectedMessage(): void
    {
        $redis = static::getContainer()->get('integration.redis');
        // Production uses independent connections for Messenger and the non-consuming reader.
        // Sharing a connection hides a missing reader serializer: Messenger configures the writer.
        $writer = RedisAdapter::createConnection($_ENV['REDIS_URL'] ?? $_SERVER['REDIS_URL']);
        $stream = 'failed-test-'.bin2hex(random_bytes(8));
        $inner = new RedisTransport(new Connection(['stream' => $stream, 'group' => 'test', 'consumer' => 'test', 'delete_after_ack' => true], $writer));
        $transport = new ListableFailedTransport($inner, $redis, $stream, 'test');
        try {
            $a = $transport->send(new Envelope(new ExecuteVkSearchBatch([17]))); $b = $transport->send(new Envelope(new ExecuteVkSearchBatch([18])));
            $id = (string) $a->last(TransportMessageIdStamp::class)->getId();
            self::assertCount(2, iterator_to_array($transport->all())); self::assertCount(2, iterator_to_array($transport->all()));
            static::getContainer()->set(FailedSearches::class, new FailedSearches($transport, $this->em()->getConnection(), static::getContainer()->get(MessageBusInterface::class), static::getContainer()->get(NotificationOutbox::class)));
            $this->client->loginUser($this->createUser('admin@example.test', ['ROLE_ADMIN']));
            $this->client->request('GET', '/admin/integration');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', 'Интеграция VK');
            self::assertStringContainsString($id, $this->client->getResponse()->getContent());
            self::assertCount(2, iterator_to_array($transport->all()));
            self::assertSame([17], $transport->find($id)->getMessage()->taskIds);
            $transport->ack($transport->find($id)); self::assertNull($transport->find($id));
            $remaining = array_values(iterator_to_array($transport->all())); self::assertCount(1, $remaining); self::assertSame([18], $remaining[0]->getMessage()->taskIds);
            self::assertNull($transport->find('invalid-id'));
        } finally { $redis->del($stream); }
    }
}
