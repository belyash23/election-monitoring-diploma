<?php

declare(strict_types=1);
namespace App\Admin\Controller;

use App\Audit\Entity\AuditLog;
use App\Identity\Entity\User;
use App\Identity\Service\UserManager;
use App\Shared\Form\TimezoneChoiceType;
use App\Shared\Pagination\Page;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\{FormType, TextType, EmailType, PasswordType, CheckboxType, ChoiceType};
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\{CurrentUser, IsGranted};

#[IsGranted('ROLE_ADMIN')]
final class AdminController extends AbstractController
{
    public function __construct(private EntityManagerInterface $em, private UserManager $users) {}

    #[Route('/admin', name: 'admin', methods: ['GET'])]
    public function index(): Response { return $this->render('admin/dashboard.html.twig'); }

    #[Route('/admin/user', name: 'admin_users', methods: ['GET'])]
    public function users(Request $request): Response
    {
        $query = $this->em->getRepository(User::class)->createQueryBuilder('u')->orderBy('u.id', 'DESC');
        return $this->render('admin/users.html.twig', ['page' => new Page($query, $request->query->getInt('page', 1), Page::requestedSize($request))]);
    }

    #[Route('/admin/user/new', name: 'admin_user_new', methods: ['GET', 'POST'])]
    #[Route('/admin/user/{id}/edit', name: 'admin_user_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, FormFactoryInterface $forms, TokenStorageInterface $tokens, #[CurrentUser] User $actor, ?int $id = null): Response
    {
        $user = $id === null ? new User() : ($this->em->find(User::class, $id) ?? throw $this->createNotFoundException());
        $builder = $forms->createNamedBuilder('User', FormType::class, $user)
            ->add('email', EmailType::class, ['label' => 'Email'])
            ->add('displayName', TextType::class, ['label' => 'Имя'])
            ->add('roles', ChoiceType::class, ['label' => 'Роли', 'choices' => ['Пользователь' => 'ROLE_USER', 'Администратор' => 'ROLE_ADMIN'], 'multiple' => true, 'expanded' => true])
            ->add('active', CheckboxType::class, ['label' => 'Активен', 'required' => false])
            ->add('timezone', TimezoneChoiceType::class, ['label' => 'Часовой пояс']);
        if ($id === null) { $builder->add('plainPassword', PasswordType::class, ['label' => 'Пароль', 'help' => 'Минимум 12 символов.', 'attr' => ['autocomplete' => 'new-password']]); }
        $form = $builder->getForm(); $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $editingSelf = $id !== null && $id === $actor->getId();
                $this->users->save($user, $actor);
                if ($editingSelf) { $tokens->setToken(null); $request->getSession()->invalidate(); return $this->redirectToRoute('app_login', status: 303); }
                $this->addFlash('success', 'Пользователь сохранён.');
                return $this->redirectToRoute('admin_users', status: 303);
            } catch (\DomainException $exception) {
                $this->addFlash('danger', $exception->getMessage());
                return $this->redirectToRoute('admin_user_edit', ['id' => $id], 303);
            }
        }
        return $this->render('admin/user_form.html.twig', ['form' => $form, 'editing' => $id !== null]);
    }

    #[Route('/admin/user/{id}/delete', name: 'admin_user_delete', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function delete(int $id, Request $request, #[CurrentUser] User $actor): Response
    {
        $user = $this->em->find(User::class, $id) ?? throw $this->createNotFoundException();
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('user_delete_'.$id, $request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
            try { $this->users->delete($user, $actor); $this->addFlash('success', 'Пользователь удалён.'); }
            catch (\DomainException $exception) { $this->addFlash('danger', $exception->getMessage()); }
            return $this->redirectToRoute('admin_users', status: 303);
        }
        return $this->render('admin/user_delete.html.twig', ['account' => $user]);
    }

    #[Route('/admin/audit-log', name: 'admin_audit', methods: ['GET'])]
    public function audit(Request $request): Response
    {
        $query = $this->em->getRepository(AuditLog::class)->createQueryBuilder('a')->orderBy('a.id', 'DESC');
        return $this->render('admin/audit.html.twig', ['page' => new Page($query, $request->query->getInt('page', 1), Page::requestedSize($request,50))]);
    }

    #[Route('/admin/audit-log/new', methods: ['GET', 'POST'])]
    #[Route('/admin/audit-log/{id}/{action}', requirements: ['id' => '\d+', 'action' => 'edit|delete'], methods: ['GET', 'POST'])]
    public function auditReadOnly(): Response { throw $this->createAccessDeniedException('Журнал доступен только для чтения.'); }
}
