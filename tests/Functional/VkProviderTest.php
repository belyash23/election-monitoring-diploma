<?php

declare(strict_types=1);
namespace App\Tests\Functional;

use App\Integration\Provider\VkSourceProvider;
use App\Integration\Service\ApiStatistics;
use App\Integration\Service\IntegrationControl;
use App\Integration\Service\VkApiClient;
use App\Integration\Service\VkConfiguration;
use App\Integration\Value\SearchQuery;
use App\Integration\Value\VkFailure;
use App\Publications\Service\TextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class VkProviderTest extends ApplicationTestCase
{
    private function provider(mixed $responses, string $token = 'test-secret-token', int $limit = 100): array
    {
        $config = new VkConfiguration($token, '5.199', 'test-app-secret');
        $control = new IntegrationControl($this->em()->getConnection(), $config);
        $http = new MockHttpClient($responses);
        $client = new VkApiClient($http, $config, static::getContainer()->get(ApiStatistics::class), new RateLimiterFactory(['id' => 'vk-test', 'policy' => 'fixed_window', 'limit' => $limit, 'interval' => '1 second'], new InMemoryStorage()));
        return [new VkSourceProvider($client, $control, static::getContainer()->get(ApiStatistics::class), new TextNormalizer(), static::getContainer()->get(\App\Search\Service\KeywordMatcher::class)), $client, $config, $http];
    }
    private function reply(mixed $data): MockResponse { return new MockResponse(json_encode(['response' => $data], JSON_THROW_ON_ERROR)); }
    private function item(array $overrides = []): array { return array_replace(['owner_id' => -123, 'from_id' => -123, 'id' => 1, 'date' => 1700000000, 'text' => 'Собственный текст'], $overrides); }

    public function testDirectSearchUsesDocumentedParametersAndDoesNotCopyNestedText(): void
    {
        $item = $this->item(['copy_history' => [['owner_id' => 777, 'id' => 17, 'text' => 'ЗАПРЕЩЁННЫЙ ВЛОЖЕННЫЙ ТЕКСТ', 'attachments' => [['private' => true]]]]]);
        [$provider] = $this->provider(function (string $method, string $url, array $options) use ($item) {
            self::assertSame('POST', $method); self::assertSame('https://api.vk.com/method/wall.get', $url);
            parse_str($options['body'], $params);
            self::assertSame(['owner_id' => '-123', 'filter' => 'owner', 'count' => '100', 'offset' => '0', 'extended' => '0', 'access_token' => 'test-secret-token', 'v' => '5.199'], $params);
            return $this->reply(['count' => 3, 'items' => [$item, $item, $this->item(['id' => 2, 'from_id' => 55])]]);
        });
        $result = $provider->search([new SearchQuery(9, 123, 'собственный')])[0];
        self::assertNull($result->failure); self::assertCount(1, $result->posts); self::assertSame('Собственный текст', $result->posts[0]->text);
        self::assertSame([['owner_id' => 777, 'post_id' => 17]], $result->posts[0]->reposts);
        self::assertSame('https://vk.com/wall-123_1', $result->posts[0]->url());
        $logs = $this->em()->getConnection()->fetchAllAssociative('SELECT * FROM api_request_logs');
        self::assertCount(1, $logs); self::assertStringNotContainsString('test-secret-token', json_encode($logs)); self::assertStringNotContainsString('фраза', json_encode($logs, JSON_UNESCAPED_UNICODE));
    }

    public function testPublicCommunityResolvesOnlyPublicGroupObject(): void
    {
        [$provider] = $this->provider($this->reply(['groups' => [['id' => 123, 'type' => 'page', 'is_closed' => 0, 'name' => 'Школа', 'screen_name' => 'School']]]));
        $community = $provider->community('school');
        self::assertSame(123, $community->id); self::assertSame('school', $community->screenName);
    }

    public function testClosedCommunityIsRejected(): void
    {
        [$provider] = $this->provider($this->reply(['groups' => [['id' => 123, 'type' => 'group', 'is_closed' => 1]]]));
        $this->expectException(VkFailure::class); $this->expectExceptionMessage('access_denied'); $provider->community('123');
    }

    public function testExecuteCorrelatesOutOfOrderRowsAndNestedErrors(): void
    {
        [$provider] = $this->provider(new MockResponse(json_encode(['response' => [['index' => 1, 'result' => false], ['index' => 0, 'result' => ['count' => 1, 'items' => [$this->item()]]]], 'execute_errors' => [['error_code' => 6, 'error_msg' => 'unsafe text']]], JSON_THROW_ON_ERROR)));
        $results = $provider->execute([new SearchQuery(7, 123, 'one'), new SearchQuery(8, 123, 'two')]);
        self::assertNull($results[0]->failure); self::assertCount(1, $results[0]->posts); self::assertSame(8, $results[1]->queryId); self::assertSame('rate_limit', $results[1]->failure->kind); self::assertTrue($results[1]->failure->retryable);
        $log = $this->em()->getConnection()->fetchAssociative('SELECT * FROM api_request_logs');
        self::assertSame(2, $log['nested_calls']); self::assertSame(1, $log['nested_failures']); self::assertSame('partial', $log['result']); self::assertSame('[6]', $log['error_codes']);
    }

    public function testExecuteCodeEscapesQueries(): void
    {
        $expression = '"});return "injection"; //';
        [$provider] = $this->provider(function ($method, $url, $options) use ($expression) {
            parse_str($options['body'], $params);
            self::assertStringContainsString(json_encode((new SearchQuery(1, 123, $expression))->parameters(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $params['code']);
            return $this->reply([['index' => 0, 'result' => ['count' => 0, 'items' => []]]]);
        });
        self::assertNull($provider->execute([new SearchQuery(1, 123, $expression)])[0]->failure);
    }

    public function testMalformedExecuteCannotCountAsSuccess(): void
    {
        [$provider] = $this->provider($this->reply([['index' => 0, 'result' => ['count' => 0, 'items' => []]], ['index' => 0, 'result' => false]]));
        try { $provider->execute([new SearchQuery(1, 123, 'one'), new SearchQuery(2, 123, 'two')]); self::fail('Malformed indexes were accepted.'); }
        catch (VkFailure $error) { self::assertSame('invalid_response', $error->kind); }
        self::assertSame(2, $this->em()->getConnection()->fetchOne('SELECT nested_failures FROM api_request_logs'));
    }

    public function testExecuteRequiresConfirmationAndSplitsAt25(): void
    {
        [$provider, , $config, $http] = $this->provider(function ($method, $url, $options) {
            self::assertStringEndsWith('/execute', $url); parse_str($options['body'], $params);
            $count = substr_count($params['code'], 'API.wall.get('); self::assertLessThanOrEqual(25, $count);
            return $this->reply(array_map(fn ($i) => ['index' => $i, 'result' => ['count' => 0, 'items' => []]], range(0, $count - 1)));
        });
        $this->em()->getConnection()->executeStatement("UPDATE integration_settings SET execute_enabled = TRUE, execute_verified_at = CURRENT_TIMESTAMP, execute_signature = :signature, observed_quota_units = 25 WHERE id = 1", ['signature' => $config->signature()]);
        $queries = array_map(fn ($i) => new SearchQuery($i, 100 + $i, 'query '.$i), range(1, 26));
        self::assertCount(26, $provider->search($queries)); self::assertSame(2, $http->getRequestsCount());
        self::assertSame('26', (string) $this->em()->getConnection()->fetchOne('SELECT SUM(nested_calls) FROM api_request_logs'));
    }

    public function testUnsupportedExecuteDisablesItAndDefersDirectFallback(): void
    {
        [$provider, , $config] = $this->provider(new MockResponse('{"error":{"error_code":3,"error_msg":"secret-token"}}'));
        $this->em()->getConnection()->executeStatement("UPDATE integration_settings SET execute_enabled = TRUE, execute_verified_at = CURRENT_TIMESTAMP, execute_signature = :signature, observed_quota_units = 25 WHERE id = 1", ['signature' => $config->signature()]);
        $result = $provider->search([new SearchQuery(1, 123, 'one')])[0];
        self::assertSame('direct_retry', $result->failure->kind); self::assertTrue($result->failure->retryable);
        self::assertFalse($this->em()->getConnection()->fetchOne('SELECT execute_enabled FROM integration_settings'));
    }

    public function testChangedTokenDisablesConfirmedExecute(): void
    {
        [$provider, , , $http] = $this->provider(function ($method, $url) { self::assertStringEndsWith('/wall.get', $url); return $this->reply(['count' => 0, 'items' => []]); });
        $this->em()->getConnection()->executeStatement("UPDATE integration_settings SET execute_enabled = TRUE, execute_verified_at = CURRENT_TIMESTAMP, execute_signature = :signature, observed_quota_units = 25 WHERE id = 1", ['signature' => str_repeat('0', 64)]);
        self::assertNull($provider->search([new SearchQuery(1, 123, 'one')])[0]->failure); self::assertSame(1, $http->getRequestsCount());
    }

    public function testMissingTokenMakesNoRequestAndNoStatistics(): void
    {
        [$provider, , , $http] = $this->provider(null, '');
        self::assertSame('not_configured', $provider->search([new SearchQuery(1, 123, 'one')])[0]->failure->kind);
        self::assertSame(0, $http->getRequestsCount()); self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM api_request_logs'));
    }

    public function testLocalRateWaitIsNotAnExternalCall(): void
    {
        [$provider, , , $http] = $this->provider([$this->reply(['count' => 0, 'items' => []]), $this->reply(['count' => 0, 'items' => []])], limit: 1);
        $results = $provider->search([new SearchQuery(1, 123, 'one'), new SearchQuery(2, 124, 'two')]);
        self::assertNull($results[0]->failure); self::assertSame('rate_wait', $results[1]->failure->kind); self::assertSame(1, $http->getRequestsCount());
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM api_request_logs'));
    }

    public static function failures(): iterable
    {
        yield 'invalid JSON' => ['not JSON', 200, 'invalid_response', true];
        yield 'wrong shape' => ['{"response":"bad"}', 200, 'invalid_response', true];
        yield 'nested errors malformed' => ['{"response":[],"execute_errors":"bad"}', 200, 'invalid_response', true];
        yield 'authentication' => ['{"error":{"error_code":5,"error_msg":"SECRET"}}', 200, 'authorization', false];
        yield 'captcha' => ['{"error":{"error_code":14}}', 200, 'action_required', false];
        yield 'forbidden' => ['{"error":{"error_code":15}}', 200, 'access_denied', false];
        yield 'unavailable' => ['{"error":{"error_code":18}}', 200, 'unavailable', false];
        yield 'flood' => ['{"error":{"error_code":6}}', 200, 'rate_limit', true];
        yield 'quota limit' => ['{"error":{"error_code":29}}', 200, 'rate_limit', true];
        yield 'server' => ['secret body', 503, 'http_error', true];
        yield 'restricted method' => ['{"error":{"error_code":1051,"error_msg":"Method unavailable SECRET"}}', 200, 'method_restricted', false];
        yield 'paid method' => ['{"error":{"error_code":1051,"error_msg":"Paid access required SECRET"}}', 200, 'paid_access_required', false];
        yield 'throttle HTTP' => ['secret body', 429, 'rate_limit', true];
    }

    #[DataProvider('failures')]
    public function testSafeFailures(string $body, int $status, string $kind, bool $retry): void
    {
        [$provider] = $this->provider(new MockResponse($body, ['http_code' => $status]));
        $error = $provider->search([new SearchQuery(1, 123, 'query')])[0]->failure;
        self::assertNotNull($error); self::assertSame($kind, $error->kind); self::assertSame($retry, $error->retryable); self::assertNull($error->getPrevious());
        self::assertStringNotContainsString('SECRET', $error->getMessage());
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM api_request_logs'));
    }

    public function testTransportExceptionDoesNotRetainUpstreamSecrets(): void
    {
        [$provider] = $this->provider(fn () => throw new TransportException('URL with secret-token and post text'));
        $error = $provider->search([new SearchQuery(1, 123, 'query')])[0]->failure;
        self::assertSame('network_error', $error->kind); self::assertNull($error->getPrevious()); self::assertSame('VK: network_error', $error->getMessage());
    }
    public function testOversizedResponseIsRejectedBeforeJsonDecoding(): void
    {
        $body = (static function (): \Generator { for ($i = 0; $i < 33; ++$i) { yield str_repeat('x', 1024 * 1024); } })();
        [$provider] = $this->provider(new MockResponse($body));
        $result = $provider->search([new SearchQuery(1, 123, 'test')])[0];
        self::assertSame('response_too_large', $result->failure->kind);
        self::assertSame('response_too_large', $this->em()->getConnection()->fetchOne('SELECT result FROM api_request_logs'));
    }

    public function testOneWallPageMatchesEachExpressionLocallyAndIgnoresRepostBody(): void
    {
        [$provider, , , $http] = $this->provider($this->reply(['count' => 1000, 'items' => [
            $this->item(['id' => 1, 'text' => 'БРЕЧАЛОВ: народная — программа']),
            $this->item(['id' => 2, 'text' => 'Единая Россия']),
            $this->item(['id' => 3, 'text' => '', 'copy_history' => [['owner_id' => -777, 'id' => 1, 'text' => 'Бречалов, народная программа, единая россия']]]),
            $this->item(['id' => 4, 'from_id' => 777, 'text' => 'Бречалов']),
        ]]));
        $queries = [new SearchQuery(1, 123, 'Бречалов'), new SearchQuery(2, 123, 'народная программа'), new SearchQuery(3, 123, 'единая россия'), new SearchQuery(4, 123, '...')];
        $results = $provider->search($queries);
        self::assertSame([[1], [1], [2], []], array_map(fn ($result) => array_column($result->posts, 'postId'), $results));
        self::assertSame([1, 2, 3, 4], array_column($results, 'queryId'));
        self::assertSame([1, 2, 3], $provider->directPostIds());
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame('wall.get', $this->em()->getConnection()->fetchOne('SELECT method FROM api_request_logs'));
    }

    public function testSharedWallFailureIsDeliveredToEveryExpressionOnce(): void
    {
        [$provider, , , $http] = $this->provider(new MockResponse('{"error":{"error_code":6}}'));
        $results = $provider->searchDirect([new SearchQuery(1, 123, 'one'), new SearchQuery(2, 123, 'two')]);
        self::assertSame(['rate_limit', 'rate_limit'], array_map(fn ($result) => $result->failure?->kind, $results));
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testConfirmedExecuteSharesCommunityPageAcrossExpressions(): void
    {
        [$provider, , $config, $http] = $this->provider(function ($method, $url, $options) {
            parse_str($options['body'], $params);
            self::assertSame(1, substr_count($params['code'], 'API.wall.get('));
            self::assertStringNotContainsString('Бречалов', $params['code']);
            return $this->reply([['index' => 0, 'result' => ['count' => 1, 'items' => [$this->item(['text' => 'Бречалов'])]]]]);
        });
        $this->em()->getConnection()->executeStatement("UPDATE integration_settings SET execute_enabled = TRUE, execute_verified_at = CURRENT_TIMESTAMP, execute_signature = :signature, observed_quota_units = 25 WHERE id = 1", ['signature' => $config->signature()]);
        $results = $provider->search([new SearchQuery(1, 123, 'Бречалов'), new SearchQuery(2, 123, 'Россия')]);
        self::assertCount(1, $results[0]->posts); self::assertSame([], $results[1]->posts);
        self::assertSame(1, $http->getRequestsCount()); self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT nested_calls FROM api_request_logs'));
    }

    public function testOldWallSearchConfirmationCannotEnableWallGetExecute(): void
    {
        [$provider, , , $http] = $this->provider(function ($method, $url) {
            self::assertStringEndsWith('/wall.get', $url);
            return $this->reply(['count' => 0, 'items' => []]);
        });
        $oldSignature = hash_hmac('sha256', "5.199\0test-secret-token", 'test-app-secret');
        $this->em()->getConnection()->executeStatement("UPDATE integration_settings SET execute_enabled = TRUE, execute_verified_at = CURRENT_TIMESTAMP, execute_signature = :signature, observed_quota_units = 25 WHERE id = 1", ['signature' => $oldSignature]);
        self::assertNull($provider->search([new SearchQuery(1, 123, 'one')])[0]->failure);
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testSnapshotRetainsNonmatchesEditMetadataAndExplicitDeletion(): void
    {
        [$provider] = $this->provider($this->reply(['count' => 3, 'items' => [
            $this->item(['id' => 1, 'text' => 'Не совпадает', 'edited' => 1700000300, 'is_pinned' => 1]),
            $this->item(['id' => 2, 'text' => 'Ключевое слово']),
            ['id' => 3, 'owner_id' => -123, 'is_deleted' => true],
        ]]));
        $result = $provider->search([new SearchQuery(1, 123, 'Ключевое слово')])[0];
        self::assertSame([2], array_column($result->posts, 'postId'));
        self::assertSame([1,2], array_column($result->snapshot->posts, 'postId'));
        self::assertSame([3], $result->snapshot->deletedIds); self::assertTrue($result->snapshot->complete);
        self::assertSame(1700000300,$result->snapshot->posts[0]->editedAt->getTimestamp()); self::assertTrue($result->snapshot->posts[0]->pinned);
    }

}
