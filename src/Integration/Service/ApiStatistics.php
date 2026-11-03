<?php

declare(strict_types=1);

namespace App\Integration\Service;

use Doctrine\DBAL\Connection;
use App\Integration\Value\VkFailure;

final class ApiStatistics
{
    public function __construct(private Connection $db) {}
    public function record(string $method, int $duration, ?int $httpStatus, string $result, ?int $code, int $nestedCalls): int
    {
        return (int) $this->db->fetchOne('INSERT INTO api_request_logs (method, attempted_at, duration_ms, http_status, result, api_code, nested_calls, nested_failures, error_codes) VALUES (:method, CURRENT_TIMESTAMP AT TIME ZONE \'UTC\', :duration, :status, :result, :code, :nested, 0, \'[]\') RETURNING id',
            ['method' => $method, 'duration' => $duration, 'status' => $httpStatus, 'result' => $result, 'code' => $code ?: null, 'nested' => $nestedCalls]);
    }
    public function nested(int $id, array $codes, int $failures): void
    {
        $this->db->executeStatement('UPDATE api_request_logs SET nested_failures = :failures, error_codes = :codes, result = :result WHERE id = :id',
            ['id' => $id, 'failures' => $failures, 'codes' => json_encode(array_values($codes), JSON_THROW_ON_ERROR), 'result' => $failures > 0 ? 'partial' : 'success']);
    }

    public function failure(int $id, VkFailure $failure): void
    {
        $this->db->executeStatement('UPDATE api_request_logs SET result = :result, api_code = :code WHERE id = :id', ['id' => $id, 'result' => $failure->kind, 'code' => $failure->apiCode ?: null]);
    }
}
