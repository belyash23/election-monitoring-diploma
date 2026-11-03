<?php

declare(strict_types=1);
namespace App\Publications\Service;

use App\Publications\Value\TextFingerprint;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class FingerprintRegistry
{
    public function __construct(private Connection $db, private TextFingerprinter $fingerprinter, #[Autowire('%env(APP_SECRET)%')] #[\SensitiveParameter] private string $identitySecret) {}

    public function register(#[\SensitiveParameter] string $body): int
    {
        $f = $this->fingerprinter->fingerprint($body);
        $parameters = ['version' => TextFingerprint::VERSION, 'sha' => $f->sha256, 'sim' => $f->simHash, 'chars' => $f->charCount, 'tokens' => $f->tokenCount];
        foreach ($f->bands() as $index => $band) { $parameters['b'.$index] = $band; }
        return (int) $this->db->fetchOne(<<<'SQL'
            INSERT INTO fingerprints (algorithm_version, sha256, sim_hash, char_count, token_count, band0, band1, band2, band3, band4, band5, band6, band7)
            VALUES (:version, :sha, :sim, :chars, :tokens, :b0, :b1, :b2, :b3, :b4, :b5, :b6, :b7)
            ON CONFLICT (algorithm_version, sha256, sim_hash) DO UPDATE SET sha256 = EXCLUDED.sha256 RETURNING id
            SQL, $parameters);
    }

    public function archive(int $post, int $fingerprint): void
    {
        $identity = $this->db->fetchAssociative('SELECT platform, owner_id, external_id FROM posts WHERE id = :id', ['id' => $post]);
        if (!$identity) { return; }
        $key = hash_hmac('sha256', $identity['platform'].':'.$identity['owner_id'].':'.$identity['external_id'], $this->identitySecret);
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO fingerprint_archive_entries (workspace_id, fingerprint_id, identity_key, first_seen_at, last_seen_at)
            SELECT workspace_id, :fingerprint, :key, first_seen_at, CURRENT_TIMESTAMP AT TIME ZONE 'UTC' FROM user_posts WHERE post_id = :post
            ON CONFLICT (workspace_id, identity_key, fingerprint_id) DO UPDATE SET last_seen_at = EXCLUDED.last_seen_at
            SQL, ['fingerprint' => $fingerprint, 'key' => $key, 'post' => $post]);
    }
}
