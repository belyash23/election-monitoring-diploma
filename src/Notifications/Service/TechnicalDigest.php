<?php

declare(strict_types=1);
namespace App\Notifications\Service;
use Doctrine\DBAL\Connection;

final class TechnicalDigest
{
    public function __construct(private Connection $db) {}
    public function render(array $delivery): string
    {
        $params = ['workspace' => $delivery['workspace_id'], 'start' => $delivery['period_start'], 'end' => $delivery['period_end']];
        $active = $this->db->fetchOne('SELECT COUNT(*) FROM user_sources WHERE workspace_id = :workspace AND monitoring_enabled', ['workspace' => $params['workspace']]);
        $runs = $this->db->fetchAssociative("SELECT COUNT(DISTINCT r.user_source_id) FILTER (WHERE r.state = 'done') AS successful, COUNT(DISTINCT r.user_source_id) FILTER (WHERE r.state = 'failed') AS errors FROM search_runs r JOIN user_sources us ON us.id = r.user_source_id WHERE us.workspace_id = :workspace AND r.completed_at >= :start AND r.completed_at < :end", $params);
        $posts = $this->db->fetchOne('SELECT COUNT(*) FROM user_posts WHERE workspace_id = :workspace AND first_seen_at >= :start AND first_seen_at < :end', $params);
        $clusters = $this->db->fetchOne('SELECT COUNT(*) FROM publication_clusters WHERE workspace_id = :workspace AND created_at >= :start AND created_at < :end', $params);
        $waiting = $this->db->fetchOne("SELECT (SELECT COUNT(*) FROM user_posts WHERE workspace_id = :workspace AND cluster_id IS NULL AND review_status NOT IN ('reviewed','not_relevant')) + (SELECT COUNT(*) FROM publication_clusters WHERE workspace_id = :workspace AND archived_at IS NULL AND review_status NOT IN ('reviewed','not_relevant'))", ['workspace' => $params['workspace']]);
        $sync = $this->db->fetchOne('SELECT MAX(last_successful_at) FROM user_sources WHERE workspace_id = :workspace', ['workspace' => $params['workspace']]);
        $date = (new \DateTimeImmutable($delivery['report_date']))->format('d.m.Y');
        $lastSync = $sync ? (new \DateTimeImmutable($sync, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($delivery['timezone']))->format('d.m.Y H:i') : 'ещё не было';
        return 'Мониторинг — '.$date.($delivery['kind'] === 'manual' ? ' (на текущий момент)' : '')."\n\n".
            'Активных источников сейчас: '.$active."\n".'Успешно проверено за период: '.$runs['successful']."\n".'Источников с ошибками за период: '.$runs['errors']."\n".'Новых публикаций: '.$posts."\n".'Новых кластеров: '.$clusters."\n".'Материалов ожидает проверки: '.$waiting."\n\n".'Последняя успешная проверка: '.$lastSync."\n".'Часовой пояс: '.$delivery['timezone'];
    }
}
