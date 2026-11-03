<?php

declare(strict_types=1);
namespace App\Notifications\Controller;

use App\Identity\Entity\User;
use App\Notifications\Service\NotificationOutbox;
use App\Notifications\Service\TelegramConfiguration;
use App\Notifications\Service\TelegramSubscriptions;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use App\Shared\Form\TimezoneChoiceType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class TelegramController extends AbstractController
{
    public function __construct(private Connection $db, private TelegramConfiguration $config, private TelegramSubscriptions $subscriptions, private NotificationOutbox $outbox) {}
    #[Route('/notifications/telegram', name: 'app_telegram', methods: ['GET','POST'])]
    public function settings(Request $request, #[CurrentUser] User $user): Response
    {
        return $this->view($request, $user);
    }
    #[Route('/notifications/telegram/link', name: 'app_telegram_link', methods: ['POST'])]
    public function link(Request $request, #[CurrentUser] User $user): Response
    {
        $this->csrf($request, 'telegram_link');
        try { $code = $this->subscriptions->begin($user->getWorkspace()->getId(), $user->getTimezone()); }
        catch (\DomainException $error) { $this->addFlash('danger', $error->getMessage()); return $this->redirectToRoute('app_telegram', status: 303); }
        return $this->view($request, $user, $code);
    }
    #[Route('/notifications/telegram/demo-claim',name:'app_telegram_demo_claim',methods:['POST'])]
    public function demoClaim(Request $request,#[CurrentUser] User $user): Response
    {
        if (!$this->config->demo()) { throw $this->createNotFoundException(); }
        $this->csrf($request,'telegram_demo_claim');
        $this->subscriptions->connectFromLink($request->request->getString('code'),'900000000'.$user->getWorkspace()->getId());
        return $this->redirectToRoute('app_telegram',status:303);
    }
    #[Route('/notifications/telegram/status',name:'app_telegram_status',methods:['GET'])]
    public function status(#[CurrentUser] User $user): Response
    {
        $subscription=$this->subscriptions->get($user->getWorkspace()->getId(),$user->getTimezone());
        return $this->json(['connected'=>$this->subscriptions->connected($subscription),'suffix'=>$subscription['chat_id']?substr($subscription['chat_id'],-4):null,'enabled'=>$subscription['enabled']],headers:['Cache-Control'=>'no-store, private']);
    }
    #[Route('/notifications/telegram/disconnect', name: 'app_telegram_disconnect', methods: ['POST'])]
    public function disconnect(Request $request, #[CurrentUser] User $user): Response
    {
        $this->csrf($request, 'telegram_disconnect'); $this->subscriptions->disconnect($user->getWorkspace()->getId());
        $this->addFlash('success', 'Telegram отключён, ожидающие отправки отменены.');
        return $this->redirectToRoute('app_telegram', status: 303);
    }
    #[Route('/notifications/telegram/summary', name: 'app_telegram_summary', methods: ['POST'])]
    public function summary(Request $request, #[CurrentUser] User $user): Response
    {
        $nonce = $request->request->getString('nonce');
        if (!preg_match('/^[a-f0-9]{32}$/D', $nonce)) { throw $this->createAccessDeniedException(); }
        $this->csrf($request, 'telegram_summary_'.$nonce);
        try { $this->outbox->manual($user->getWorkspace()->getId(), $nonce); $this->addFlash('success', 'Техническая сводка поставлена в очередь отправки.'); }
        catch (\DomainException $error) { $this->addFlash('danger', $error->getMessage()); }
        return $this->redirectToRoute('app_telegram', status: 303);
    }
    private function view(Request $request, User $user, ?string $code = null): Response
    {
        $workspace = $user->getWorkspace()->getId(); $subscription = $this->subscriptions->get($workspace, $user->getTimezone());
        $form = $this->createFormBuilder(['enabled' => $subscription['enabled'], 'time' => $subscription['delivery_time'], 'timezone' => $subscription['timezone']], ['action' => $this->generateUrl('app_telegram'), 'attr'=>['data-autosave'=>'telegram','data-json-autosave'=>'true']])
            ->add('enabled', CheckboxType::class, ['label' => 'Ежедневная сводка', 'required' => false])
            ->add('time', TimeType::class, ['label' => 'Время отправки', 'widget' => 'single_text', 'input' => 'string', 'input_format' => 'H:i'])
            ->add('timezone', TimezoneChoiceType::class, ['label' => 'Часовой пояс уведомлений'])->getForm();
        if ($code === null) {
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                $data = $form->getData();
                try {
                    $this->subscriptions->settings($workspace, $data['enabled'], $data['time'], $data['timezone']);
                    if ($request->isXmlHttpRequest()) { return $this->json(['saved'=>true]); }
                    $this->addFlash('success', 'Настройки уведомлений сохранены.');
                    return $this->redirectToRoute('app_telegram', status: 303);
                } catch (\DomainException $error) { $form->addError(new FormError($error->getMessage())); }
            }
        }
        if ($request->isXmlHttpRequest() && $form->isSubmitted() && !$form->isValid()) { $errors=[]; foreach ($form->getErrors(true) as $error) { $errors[]=$error->getMessage(); } return $this->json(['error'=>implode(' ',array_unique($errors))],422); }
        if ($this->config->ready() && !$this->subscriptions->connected($subscription) && $code===null) { $code=$this->subscriptions->begin($workspace,$user->getTimezone()); }
        $response = $this->render('notifications/telegram.html.twig', ['form' => $form, 'configured' => $this->config->ready(), 'connected' => $this->subscriptions->connected($subscription), 'subscription' => $subscription, 'pending' => $subscription['pending_chat_id'] !== null && $subscription['link_expires_at'] > gmdate('Y-m-d H:i:s'), 'code' => $code, 'bot' => $this->config->username(), 'nonce' => bin2hex(random_bytes(16)), 'demo' => $this->config->demo()]);
        $response->headers->set('Cache-Control', 'no-store, private'); $response->headers->set('Referrer-Policy', 'no-referrer');
        return $response;
    }
    private function csrf(Request $request, string $id): void { if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) { throw $this->createAccessDeniedException(); } }
}
