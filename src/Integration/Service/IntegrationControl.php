<?php

declare(strict_types=1);

namespace App\Integration\Service;

use Doctrine\DBAL\Connection;

final class IntegrationControl
{
    public function __construct(private Connection $db, private VkConfiguration $config) {}
    public function settings(): array { return $this->db->fetchAssociative('SELECT * FROM integration_settings WHERE id = 1') ?: throw new \LogicException('Integration settings migration is missing.'); }
    public function ready(): bool { $s = $this->settings(); return $this->config->hasToken() && $s['enabled'] && $s['blocked_reason'] === null; }
    public function executeAllowed(): bool { $s = $this->settings(); return $s['execute_enabled'] && $s['execute_verified_at'] !== null && $s['observed_quota_units'] > 0 && hash_equals($this->config->signature(), $s['execute_signature'] ?? ''); }
    public function interval(): int { return (int) $this->settings()['interval_seconds']; }
    public function retentionDays(): int { return (int) $this->settings()['retention_days']; }
    public function block(string $reason): void { $this->db->executeStatement('UPDATE integration_settings SET blocked_reason = :reason WHERE id = 1', ['reason' => $reason]); }
    public function disableExecute(): void { $this->db->executeStatement('UPDATE integration_settings SET execute_enabled = FALSE, execute_signature = NULL WHERE id = 1'); }
}
