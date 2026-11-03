<?php

declare(strict_types=1);

namespace App\Sources\Controller;

use App\Identity\Entity\User;
use App\Shared\Pagination\Page;
use App\Sources\Entity\ImportRun;
use App\Sources\Service\SourceCsvImporter;
use App\Workspace\Repository\WorkspaceResources;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotNull;

final class ImportController extends AbstractController
{
    #[Route('/sources/import', name: 'app_sources_import', methods: ['GET', 'POST'])]
    public function upload(Request $request, #[CurrentUser] User $user, SourceCsvImporter $importer, WorkspaceResources $resources, EntityManagerInterface $em): Response
    {
        $form = $this->createFormBuilder()->add('file', FileType::class, ['label' => 'CSV-файл', 'constraints' => [new NotNull(message: 'Выберите CSV-файл.'), new File(maxSize: SourceCsvImporter::MAX_BYTES)], 'attr' => ['accept' => '.csv,text/csv']])->getForm();
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var UploadedFile $file */
            $file = $form->get('file')->getData();
            try {
                $run = $importer->import($user->getWorkspace(), $file->getPathname());
                return $this->redirectToRoute('app_sources_import_show', ['id' => $run->getId()], Response::HTTP_SEE_OTHER);
            } catch (\InvalidArgumentException $exception) { $form->addError(new FormError($exception->getMessage())); }
        }
        $history = new Page($resources->query(ImportRun::class, $user->getWorkspace())->orderBy('r.id', 'DESC'), $request->query->getInt('page', 1), Page::requestedSize($request));
        return $this->render('sources/import.html.twig', ['form' => $form, 'page' => $history]);
    }

    #[Route('/sources/import/template.csv', name: 'app_sources_import_template', methods: ['GET'])]
    public function template(): Response
    {
        return new Response("\xEF\xBB\xBFurl,type,tags,name\nhttps://vk.com/your_community,Газета,город|новости,Название сообщества\n", 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="sources.csv"']);
    }

    #[Route('/sources/imports/{id}', name: 'app_sources_import_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id, #[CurrentUser] User $user, WorkspaceResources $resources): Response
    {
        return $this->render('sources/import_show.html.twig', ['run' => $resources->get(ImportRun::class, $id, $user->getWorkspace())]);
    }
}
