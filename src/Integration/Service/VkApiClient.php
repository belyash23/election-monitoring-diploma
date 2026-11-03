<?php

declare(strict_types=1);

namespace App\Integration\Service;

use App\Integration\Value\VkFailure;
use App\Integration\Value\VkReply;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class VkApiClient
{
    public function __construct(
        #[Autowire(service: 'vk.http')] private HttpClientInterface $http,
        private VkConfiguration $config,
        private ApiStatistics $statistics,
        #[Autowire(service: 'limiter.vk_api')] private RateLimiterFactory $limiter,
    ) {}

    public function call(string $method, #[\SensitiveParameter] array $parameters, int $nestedCalls = 0): VkReply
    {
        if (!in_array($method, ['groups.getById', 'wall.get', 'execute'], true)) { throw new \InvalidArgumentException('Unsupported VK method.'); }
        if (!$this->config->hasToken()) { throw new VkFailure('not_configured'); }
        $limit = $this->limiter->create('shared-vk-token')->consume();
        if (!$limit->isAccepted()) { throw new VkFailure('rate_wait', true, retryAfter: max(1, $limit->getRetryAfter()->getTimestamp() - time())); }
        $started = hrtime(true); $status = null; $failure = null; $bytes = 0;
        try {
            // Dedicated untraced client: the token and queries are POST fields,
            // never part of a URL, framework profiler or HTTP request logger.
            $response = $this->http->request('POST', 'https://api.vk.com/method/'.$method, ['body' => array_merge($parameters, ['access_token' => $this->config->token(), 'v' => $this->config->version])]);
            $status = $response->getStatusCode();
            if ($status !== 200) { throw new VkFailure($status === 429 ? 'rate_limit' : 'http_error', $status === 429 || $status >= 500); }
            $body = '';
            foreach ($this->http->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (strlen($body) > 32 * 1024 * 1024) { $response->cancel(); throw new VkFailure('response_too_large'); }
            }
            $bytes = strlen($body);
            try { $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR); }
            catch (\JsonException) { throw new VkFailure('invalid_response', true); }
            if (!is_array($data)) { throw new VkFailure('invalid_response', true); }
            if (isset($data['error'])) { throw VkFailure::api(is_array($data['error']) && is_int($data['error']['error_code'] ?? null) ? $data['error']['error_code'] : 0, is_array($data['error']) && is_string($data['error']['error_msg'] ?? null) ? $data['error']['error_msg'] : null); }
            if (!array_key_exists('response', $data)) { throw new VkFailure('invalid_response', true); }
            $codes = [];
            if (isset($data['execute_errors']) && !is_array($data['execute_errors'])) { throw new VkFailure('invalid_response', true); }
            foreach (($data['execute_errors'] ?? []) as $error) { $codes[] = is_array($error) && is_int($error['error_code'] ?? null) ? $error['error_code'] : 0; }
        } catch (TransportExceptionInterface) { $failure = new VkFailure('network_error', true); }
        catch (VkFailure $error) { $failure = $error; }
        $logId = $this->statistics->record($method, (int) ((hrtime(true) - $started) / 1_000_000), $status, $failure?->kind ?? 'success', $failure?->apiCode, $nestedCalls);
        if ($failure !== null) { throw $failure; }
        return new VkReply($data['response'], $codes, $logId, $bytes);
    }
}
