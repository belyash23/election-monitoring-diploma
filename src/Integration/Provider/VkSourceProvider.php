<?php

declare(strict_types=1);

namespace App\Integration\Provider;

use App\Integration\Service\ApiStatistics;
use App\Publications\Service\TextNormalizer;
use App\Integration\Service\IntegrationControl;
use App\Integration\Service\VkApiClient;
use App\Integration\Value\Publication;
use App\Integration\Value\PublicCommunity;
use App\Integration\Value\SearchOutcome;
use App\Integration\Value\SearchQuery;
use App\Integration\Value\VkFailure;
use App\Integration\Value\WallSnapshot;
use App\Integration\Value\SourceFetch;

final class VkSourceProvider implements SourceProviderInterface
{
    private int $executeBytes = 0;
    /** @var list<int> Diagnostic metadata only, never text. */
    private array $directPostIds = [];
    public function __construct(private VkApiClient $client, private IntegrationControl $control, private ApiStatistics $statistics, private TextNormalizer $normalizer, private \App\Search\Service\KeywordMatcher $matcher) {}

    public function community(string $identifier): PublicCommunity
    {
        $reply = $this->client->call('groups.getById', ['group_ids' => $identifier]);
        $groups = is_array($reply->data) ? ($reply->data['groups'] ?? null) : null;
        if ($groups === []) { throw new VkFailure('unavailable'); }
        if (!is_array($groups) || count($groups) !== 1 || !is_array($groups[0] ?? null)) { throw new VkFailure('invalid_response', true); }
        $group = $groups[0];
        if (ctype_digit($identifier) && ($group['id'] ?? null) !== (int) $identifier) { throw new VkFailure('invalid_response', true); }
        if (!is_int($group['id'] ?? null) || $group['id'] < 1 || $group['id'] > 2147483647 || !in_array($group['type'] ?? null, ['group', 'page', 'event'], true)) { throw new VkFailure('invalid_response', true); }
        if (($group['is_closed'] ?? null) !== 0 || isset($group['deactivated'])) { throw new VkFailure('access_denied'); }
        if (!is_string($group['name'] ?? null) || !is_string($group['screen_name'] ?? null)
            || mb_strlen($group['name']) > 200 || str_contains($group['name'], "\0") || !preg_match('/^[a-z0-9_.]{1,100}$/iD', $group['screen_name'])) { throw new VkFailure('invalid_response', true); }
        return new PublicCommunity($group['id'], $group['name'], strtolower($group['screen_name']));
    }

    public function search(array $queries): array
    {
        $sources = array_map(static fn (SearchQuery $query) => new SourceFetch($query->id, $query->communityId), $queries);
        return $this->matchQueries($queries, $this->fetch($sources));
    }

    public function fetch(array $sources): array
    {
        $representatives = [];
        foreach ($sources as $query) { $representatives[$query->communityId] ??= $query; }
        $outcomes = [];
        foreach (array_chunk(array_values($representatives), 25) as $chunk) {
            if ($this->control->executeAllowed()) {
                try {
                    foreach ($this->execute($chunk) as $outcome) {
                        if ($outcome->failure && in_array($outcome->failure->kind, ['unsupported', 'runtime_error', 'response_too_large'], true)) {
                            $this->control->disableExecute();
                            $outcome = new SearchOutcome($outcome->queryId, failure: new VkFailure('direct_retry', true, retryAfter: 1));
                        }
                        $outcomes[] = $outcome;
                    }
                    continue;
                }
                catch (VkFailure $failure) {
                    if (!in_array($failure->kind, ['unsupported', 'response_too_large', 'runtime_error'], true)) {
                        foreach ($chunk as $query) { $outcomes[] = new SearchOutcome($query->id, failure: $failure); }
                        continue;
                    }
                    $this->control->disableExecute();
                    foreach ($chunk as $query) { $outcomes[] = new SearchOutcome($query->id, failure: new VkFailure('direct_retry', true, retryAfter: 1)); }
                    continue;
                }
            }
            array_push($outcomes, ...$this->fetchDirect($chunk));
        }
        $communityById = [];
        foreach ($representatives as $query) { $communityById[$query->id] = $query->communityId; }
        $byCommunity = [];
        foreach ($outcomes as $outcome) { $byCommunity[$communityById[$outcome->queryId]] = $outcome; }
        return array_map(static function (SourceFetch $source) use ($byCommunity): SearchOutcome {
            $result = $byCommunity[$source->communityId];
            return new SearchOutcome($source->id, $result->posts, $result->failure, $result->snapshot);
        }, $sources);
    }

    /** Diagnostic direct mode; never enables execute or saves publication text. */
    public function searchDirect(array $queries): array
    {
        $representatives = [];
        foreach ($queries as $query) { $representatives[$query->communityId] ??= $query; }
        return $this->matchQueries($queries, $this->fetchDirect(array_values($representatives)));
    }

    /** Fetch each requested community once; expressions never leave the application. */
    private function fetchDirect(array $queries): array
    {
        $this->directPostIds = [];
        $outcomes = [];
        foreach ($queries as $query) {
            try {
                $reply = $this->client->call('wall.get', $query->parameters());
                try { $snapshot = $this->parse($reply->data, $query->communityId); $posts = $snapshot->posts; }
                catch (VkFailure $error) { $this->statistics->failure($reply->logId, $error); throw $error; }
                array_push($this->directPostIds, ...array_column($posts, 'postId'));
                $outcomes[] = new SearchOutcome($query->id, $posts, snapshot: $snapshot);
            }
            catch (VkFailure $failure) { $outcomes[] = new SearchOutcome($query->id, failure: $failure); }
        }
        return $outcomes;
    }

    /** Explicit diagnostic entry point; normal search uses the confirmation gate. */
    public function execute(array $queries): array
    {
        if (count($queries) < 1 || count($queries) > 25) { throw new \InvalidArgumentException('Execute accepts 1–25 queries.'); }
        $code = 'var results=[];';
        foreach (array_values($queries) as $index => $query) {
            $code .= 'results.push({"index":'.$index.',"result":API.wall.get('.json_encode($query->parameters(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).')});';
        }
        $reply = $this->client->call('execute', ['code' => $code.'return results;'], count($queries));
        $this->executeBytes = $reply->bytes;
        $rows = $reply->data;
        $codes = $reply->errorCodes;
        $byIndex = [];
        if (!is_array($rows) || count($rows) !== count($queries)) {
            $this->statistics->nested($reply->logId, [0], count($queries));
            throw new VkFailure('invalid_response', true);
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !is_int($row['index'] ?? null) || !array_key_exists('result', $row) || $row['index'] < 0 || $row['index'] >= count($queries) || array_key_exists($row['index'], $byIndex)) {
                $this->statistics->nested($reply->logId, [0], count($queries));
                throw new VkFailure('invalid_response', true);
            }
            $byIndex[$row['index']] = $row['result'];
        }
        $outcomes = []; $failures = 0;
        foreach (array_values($queries) as $index => $query) {
            try {
                if ($byIndex[$index] === false) {
                    if ($codes === []) { throw new VkFailure('invalid_response', true); }
                    throw VkFailure::api(array_shift($codes));
                }
                $snapshot = $this->parse($byIndex[$index], $query->communityId);
                $outcomes[] = new SearchOutcome($query->id, $snapshot->posts, snapshot: $snapshot);
            } catch (VkFailure $failure) { ++$failures; $outcomes[] = new SearchOutcome($query->id, failure: $failure); }
        }
        // Unmatched execute errors mean the response cannot be correlated safely.
        if ($codes !== []) { $this->statistics->nested($reply->logId, $reply->errorCodes, count($queries)); throw new VkFailure('invalid_response', true); }
        $this->statistics->nested($reply->logId, $reply->errorCodes, $failures);
        return $outcomes;
    }

    /** Fan out one community response, preserving each expression's own matches and errors. */
    private function matchQueries(array $queries, array $outcomes): array
    {
        $byId = [];
        foreach ($queries as $query) { $byId[$query->id] = $query; }
        $byCommunity = [];
        foreach ($outcomes as $outcome) {
            $byCommunity[$byId[$outcome->queryId]->communityId] = $outcome;
        }
        $results = []; $matched = [];
        foreach ($byCommunity as $community => $outcome) {
            if (!$outcome->failure) { $matched += $this->matcher->match($outcome->posts, array_values(array_filter($queries, static fn ($query) => $query->communityId === $community))); }
        }
        foreach ($queries as $query) {
            $outcome = $byCommunity[$query->communityId];
            $results[] = new SearchOutcome($query->id, $matched[$query->id] ?? [], $outcome->failure, $outcome->snapshot);
        }
        return $results;
    }

    /** IDs of own posts from the last direct fetch, for the diagnostic command. */
    public function directPostIds(): array { return $this->directPostIds; }

    public function executeBytes(): int { return $this->executeBytes; }

    private function parse(mixed $data, int $communityId): WallSnapshot
    {
        if (!is_array($data) || !is_int($data['count'] ?? null) || $data['count'] < 0 || !is_array($data['items'] ?? null) || count($data['items']) > 100) { throw new VkFailure('invalid_response', true); }
        $posts = []; $deleted = [];
        foreach ($data['items'] as $item) {
            if (!is_array($item) || !is_int($item['owner_id'] ?? null)) { throw new VkFailure('invalid_response', true); }
            if (isset($item['is_deleted']) && !is_bool($item['is_deleted'])) { throw new VkFailure('invalid_response', true); }
            if (($item['is_deleted'] ?? false) === true) {
                if ($item['owner_id'] === -$communityId && is_int($item['id'] ?? null) && $item['id'] > 0) { $deleted[] = $item['id']; }
                else { throw new VkFailure('invalid_response', true); }
                continue;
            }
            if (!is_int($item['from_id'] ?? null)) { throw new VkFailure('invalid_response', true); }
            if ($item['owner_id'] !== -$communityId || $item['from_id'] !== -$communityId) { continue; }
            if (!is_int($item['id'] ?? null) || $item['id'] < 1 || !is_int($item['date'] ?? null) || $item['date'] < 1 || $item['date'] > 253402300799 || !is_string($item['text'] ?? null)
                || !mb_check_encoding($item['text'], 'UTF-8') || strlen($item['text']) > 1024 * 1024 || str_contains($item['text'], "\0")) { throw new VkFailure('invalid_response', true); }
            if (isset($item['edited']) && (!is_int($item['edited']) || $item['edited'] < 0 || $item['edited'] > 253402300799)) { throw new VkFailure('invalid_response', true); }
            $reposts = [];
            foreach (is_array($item['copy_history'] ?? null) ? $item['copy_history'] : [] as $copy) {
                if (is_array($copy) && is_int($copy['owner_id'] ?? null) && $copy['owner_id'] !== 0 && is_int($copy['id'] ?? null) && $copy['id'] > 0) {
                    $reposts[$copy['owner_id'].':'.$copy['id']] = ['owner_id' => $copy['owner_id'], 'post_id' => $copy['id']];
                }
            }
            $posts[$item['id']] = new Publication($item['owner_id'], $item['id'], (new \DateTimeImmutable('@'.$item['date']))->setTimezone(new \DateTimeZone('UTC')), $item['text'], array_values($reposts), ($item['edited'] ?? 0) > 0 ? new \DateTimeImmutable('@'.$item['edited']) : null, in_array($item['is_pinned'] ?? 0, [1, true], true));
        }
        return new WallSnapshot($communityId, array_values($posts), array_values(array_unique($deleted)), $data['count'] <= 100 && count($data['items']) === $data['count']);
    }
}
