<?php

declare(strict_types=1);
namespace App\Integration\Transport;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisReceivedStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\SetupableTransportInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Contracts\Service\ResetInterface;

/** Symfony Redis transport has no non-consuming listing API; read its dedicated failed stream. */
final class ListableFailedTransport implements TransportInterface, ListableReceiverInterface, MessageCountAwareInterface, SetupableTransportInterface, ResetInterface
{
    public function __construct(private TransportInterface $inner, #[Autowire(service: 'integration.redis')] private object $redis, private string $stream = 'failed', private string $group = 'symfony') {}
    public function get(): iterable { return $this->inner->get(); }
    public function send(Envelope $envelope): Envelope { return $this->inner->send($envelope); }
    public function ack(Envelope $envelope): void
    {
        if ($envelope->last(ListedFailedStamp::class)) { $this->removeListed($envelope); return; }
        $this->inner->ack($envelope);
    }
    public function reject(Envelope $envelope): void
    {
        if ($envelope->last(ListedFailedStamp::class)) { $this->removeListed($envelope); return; }
        $this->inner->reject($envelope);
    }
    public function setup(): void { if ($this->inner instanceof SetupableTransportInterface) { $this->inner->setup(); } }
    public function reset(): void { if ($this->inner instanceof ResetInterface) { $this->inner->reset(); } }
    public function getMessageCount(): int { return $this->inner instanceof MessageCountAwareInterface ? $this->inner->getMessageCount() : count(iterator_to_array($this->all())); }
    public function all(?int $limit = null): iterable
    {
        if ($this->inner instanceof InMemoryTransport) { yield from array_slice(iterator_to_array($this->inner->get()), 0, $limit ?? 50); return; }
        $this->setup();
        foreach ($this->redis->xRange($this->stream, '-', '+', $limit ?? 50) ?: [] as $id => $row) { yield $this->decode($id, $row); }
    }
    public function find(mixed $id): ?Envelope
    {
        if (!preg_match('/^\d+(?:-\d+)?$/D', (string) $id)) { return null; }
        if ($this->inner instanceof InMemoryTransport) {
            foreach ($this->inner->get() as $envelope) { if ((string) $envelope->last(TransportMessageIdStamp::class)?->getId() === (string) $id) { return $envelope; } }
            return null;
        }
        $this->setup();
        $rows = $this->redis->xRange($this->stream, (string) $id, (string) $id, 1) ?: [];
        return isset($rows[$id]) ? $this->decode((string) $id, $rows[$id]) : null;
    }
    private function decode(string $id, array $row): Envelope
    {
        $encoded = json_decode($row['message'], true, 512, JSON_THROW_ON_ERROR);
        return (new PhpSerializer())->decode($encoded)->withoutAll(TransportMessageIdStamp::class)->with(new TransportMessageIdStamp($id), new RedisReceivedStamp($id), new ListedFailedStamp());
    }

    private function removeListed(Envelope $envelope): void
    {
        $id = (string) $envelope->last(TransportMessageIdStamp::class)?->getId();
        if (!preg_match('/^\d+-\d+$/D', $id)) { throw new \LogicException('Invalid failed message identifier.'); }
        // Listing does not deliver to a consumer group. XACK may legitimately return 0.
        $this->redis->xAck($this->stream, $this->group, [$id]);
        $this->redis->xDel($this->stream, [$id]);
    }
}
