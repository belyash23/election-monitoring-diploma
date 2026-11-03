<?php

declare(strict_types=1);
namespace App\Notifications\Service;

use App\Notifications\Value\TelegramFailure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class TelegramApiClient
{
    public function __construct(#[Autowire(service: 'telegram.http')] private HttpClientInterface $http, private TelegramConfiguration $config) {}
    public function call(string $method, #[\SensitiveParameter] array $parameters): array
    {
        if (!in_array($method, ['sendMessage','getUpdates'], true)) { throw new \InvalidArgumentException('Unsupported Telegram method.'); }
        if (!$this->config->ready()) { throw new TelegramFailure('not_configured'); }
        if ($this->config->demo()) { return $method==='getUpdates'?[]:['message_id'=>1,'chat'=>['id'=>$parameters['chat_id']??'']]; }
        $sending = $method === 'sendMessage';
        try {
            // Telegram places the token in the path: this client must never be traced or logged.
            $response = $this->http->request('POST', 'https://api.telegram.org/bot'.$this->config->token().'/'.$method, ['body' => $parameters]);
            $status = $response->getStatusCode(); $body = '';
            foreach ($this->http->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (strlen($body) > 1024 * 1024) { $response->cancel(); throw new TelegramFailure('response_too_large', !$sending, $sending); }
            }
            try { $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR); }
            catch (\JsonException) { throw new TelegramFailure('invalid_response', !$sending, $sending); }
            if (!is_array($data) || !is_bool($data['ok'] ?? null)) { throw new TelegramFailure('invalid_response', !$sending, $sending); }
            if (!$data['ok']) {
                $code = is_int($data['error_code'] ?? null) ? $data['error_code'] : $status;
                $retryAfter = $data['parameters']['retry_after'] ?? 0;
                throw new TelegramFailure(match ($code) { 401 => 'authorization', 403 => 'forbidden', 409 => 'poll_conflict', 429 => 'rate_limit', default => $code >= 500 ? 'server_error' : 'request_rejected' }, $code === 429 || $code >= 500, false, is_int($retryAfter) ? max(0, $retryAfter) : 0);
            }
            if ($status !== 200 || !is_array($data['result'] ?? null)) { throw new TelegramFailure('invalid_response', !$sending, $sending); }
            return $data['result'];
        } catch (TransportExceptionInterface) { throw new TelegramFailure('network_error', !$sending, $sending); }
    }
}
