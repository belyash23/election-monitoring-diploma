<?php

declare(strict_types=1);
namespace App\Integration\Controller;

use App\Audit\Entity\AuditLog;
use App\Identity\Entity\User;
use App\Publications\Message\ReclusterWorkspace;
use Symfony\Component\Messenger\MessageBusInterface;
use App\Integration\Service\FailedSearches;
use App\Integration\Service\IntegrationControl;
use App\Publications\Service\TextRetention;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints as Assert;

#[IsGranted('ROLE_ADMIN')]
final class IntegrationController extends AbstractController
{
    public function __construct(private Connection $db, private IntegrationControl $control, private EntityManagerInterface $em) {}

    #[Route('/admin/integration', name: 'admin_integration', methods: ['GET', 'POST'])]
    public function index(Request $request, #[CurrentUser] User $user, TextRetention $retention, FailedSearches $failed, MessageBusInterface $bus): Response
    {
        $settings = $this->control->settings();
        $form = $this->createFormBuilder(['interval' => (int) $settings['interval_seconds'], 'retention' => (int) $settings['retention_days'], 'distance' => (int) $settings['similarity_distance'], 'minChars' => (int) $settings['similarity_min_chars'], 'minTokens' => (int) $settings['similarity_min_tokens'], 'lengthRatio' => (int) $settings['similarity_length_ratio']])
            ->add('interval', IntegerType::class, ['label' => 'Интервал проверки, секунд', 'constraints' => [new Assert\NotNull(), new Assert\Range(min: 3600, max: 604800)]])
            ->add('retention', IntegerType::class, ['label' => 'Срок доступа к текстам, календарных дней', 'constraints' => [new Assert\NotNull(), new Assert\Range(min: 1, max: 30)]])
            ->add('distance', IntegerType::class, ['label' => 'Максимальное расстояние SimHash (0–7)', 'constraints' => [new Assert\NotNull(), new Assert\Range(min: 0, max: 7)]])
            ->add('minChars', IntegerType::class, ['label' => 'Минимум символов для приблизительного сходства', 'constraints' => [new Assert\NotNull(), new Assert\Range(min: 50, max: 2000)]])
            ->add('minTokens', IntegerType::class, ['label' => 'Минимум разных слов для приблизительного сходства', 'constraints' => [new Assert\NotNull(), new Assert\Range(min: 6, max: 100)]])
            ->add('lengthRatio', IntegerType::class, ['label' => 'Минимальное отношение длин, %', 'constraints' => [new Assert\NotNull(), new Assert\Range(min: 50, max: 100)]])
            ->add('save', SubmitType::class, ['label' => 'Сохранить настройки'])->getForm();
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $this->db->executeStatement('UPDATE integration_settings SET similarity_distance = :distance, similarity_min_chars = :minChars, similarity_min_tokens = :minTokens, similarity_length_ratio = :lengthRatio, interval_seconds = :interval, retention_days = :retention WHERE id = 1', $data);
            if ($data['retention'] !== (int) $settings['retention_days']) { $retention->clean(); }
            if ($data['distance'] !== (int) $settings['similarity_distance'] || $data['minChars'] !== (int) $settings['similarity_min_chars'] || $data['minTokens'] !== (int) $settings['similarity_min_tokens'] || $data['lengthRatio'] !== (int) $settings['similarity_length_ratio']) {
                foreach ($this->db->fetchFirstColumn('SELECT id FROM workspaces ORDER BY id') as $workspace) { $bus->dispatch(new ReclusterWorkspace((int) $workspace)); }
            }
            $this->audit($user, 'integration.settings', $data);
            $this->addFlash('success', 'Настройки интеграции сохранены.');
            return $this->redirectToRoute('admin_integration', status: 303);
        }
        $zone = new \DateTimeZone($user->getTimezone());
        $now = new \DateTimeImmutable('now', $zone);
        $start = $this->date($request->query->getString('from', $now->format('Y-m-01')), $zone);
        $end = $this->date($request->query->getString('to', $now->format('Y-m-d')), $zone);
        if (!$start || !$end || $start > $end || $start->diff($end)->days > 366) { throw $this->createNotFoundException('Укажите корректный период, не более 366 дней.'); }
        $params = ['start' => $start->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'end' => $end->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
        $where = ' WHERE attempted_at >= :start AND attempted_at < :end';
        $totals = $this->db->fetchAssociative("SELECT COUNT(*) AS outer_calls, COUNT(*) FILTER (WHERE method = 'execute') AS execute_calls, COALESCE(SUM(nested_calls), 0) AS nested_calls, COALESCE(SUM(nested_failures), 0) AS nested_failures, COUNT(*) FILTER (WHERE result <> 'success') AS errors FROM api_request_logs".$where, $params);
        $methods = $this->db->fetchAllAssociative('SELECT method, COUNT(*) AS calls, ROUND(AVG(duration_ms)) AS duration FROM api_request_logs'.$where.' GROUP BY method ORDER BY method', $params);
        $logs = $this->db->fetchAllAssociative('SELECT * FROM api_request_logs'.$where.' ORDER BY id DESC LIMIT 100', $params);
        $tasks = $this->db->fetchAllAssociative('SELECT id, kind, state, attempts, available_at, completed_at, error_kind, api_code, found_count FROM search_tasks ORDER BY id DESC LIMIT 50');
        return $this->render('integration/index.html.twig', ['form' => $form, 'totals' => $totals, 'methods' => $methods, 'logs' => $logs, 'tasks' => $tasks, 'failed' => $failed->listing(), 'from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d')]);
    }

    #[Route('/admin/integration/failed/{id}/retry', name: 'admin_failed_retry', requirements: ['id' => '[0-9-]+'], methods: ['POST'])]
    public function retry(string $id, Request $request, #[CurrentUser] User $user, FailedSearches $failed): Response
    {
        if (!$this->isCsrfTokenValid('failed_retry_'.$id, $request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
        if (!$failed->retry($id)) { throw $this->createNotFoundException(); }
        $this->audit($user, 'integration.retry', ['message_id' => $id]);
        $this->addFlash('success', 'Повтор разрешённых заданий запланирован. Успешные части пакета сохранены.');
        return $this->redirectToRoute('admin_integration', status: 303);
    }

    private function audit(User $user, string $action, array $data): void { $this->em->persist(new AuditLog($user, $action, null, $data)); $this->em->flush(); }
    private function date(string $input, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $input, $zone);
        return $date && $date->format('Y-m-d') === $input ? $date : null;
    }
}
