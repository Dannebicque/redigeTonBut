<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Publication\ProgrammePublication;
use App\Publication\Generator\HtmlStaticGenerator;
use App\Publication\Service\PublicationWorkflowManager;
use App\Repository\Publication\ProgrammePublicationRepository;
use App\Security\PublicationVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Sert une prévisualisation privée d'un snapshot de publication dans l'espace d'administration
 * ORéBUT avant toute validation/mise en ligne publique.
 */
#[Route('/administration/publication')]
final class PublicationPreviewController extends AbstractController
{
    public function __construct(
        private readonly ProgrammePublicationRepository $publicationRepository,
        private readonly PublicationWorkflowManager $workflowManager,
        private readonly HtmlStaticGenerator $htmlStaticGenerator,
        #[Autowire('%publication.storage_dir%')]
        private readonly string $storageDir,
    ) {
    }

    #[Route('/{id}/preview/{path}', name: 'admin_publication_preview', requirements: ['path' => '.*'], defaults: ['path' => ''])]
    public function preview(string $id, string $path = ''): Response
    {
        if (!Uuid::isValid($id)) {
            throw new NotFoundHttpException('Identifiant de publication invalide.');
        }

        $publication = $this->publicationRepository->find(Uuid::fromString($id));
        if (!$publication instanceof ProgrammePublication) {
            throw new NotFoundHttpException('Publication introuvable.');
        }

        $this->denyAccessUnlessGranted(PublicationVoter::VIEW, $publication);

        $previewRoot = sprintf('%s/previews/%s', rtrim($this->storageDir, '/'), (string) $publication->getId());
        $versionRel = sprintf('%s/%d', $publication->getSpecialiteSlug(), $publication->getVersionAnnee());
        $versionDir = $previewRoot . '/' . $versionRel;
        $urlPrefix = sprintf('/administration/publication/%s/preview', (string) $publication->getId());

        // Reconstruction déterministe des artefacts + HTML de prévisualisation depuis le snapshot immuable
        $this->workflowManager->rebuild($publication, $versionDir);
        $this->htmlStaticGenerator->generateProgrammeHtmlPages(
            publication: $publication,
            siteDir: $previewRoot,
            options: [
                'url_prefix' => $urlPrefix,
                'has_llms_txt' => false,
                'is_preview' => true,
                'is_latest_for_specialite' => true,
            ],
        );

        $cleanPath = ltrim($path, '/');
        if ($cleanPath === '') {
            $cleanPath = $versionRel . '/index.html';
        }

        if (str_contains($cleanPath, '..')) {
            throw new NotFoundHttpException('Chemin non autorisé.');
        }

        $candidate = $previewRoot . '/' . $cleanPath;
        if (is_dir($candidate)) {
            $candidate = rtrim($candidate, '/') . '/index.html';
        }

        if (!is_file($candidate)) {
            // Fallback pour les liens de navigation vers le hub en mode aperçu isolé
            $candidate = $versionDir . '/index.html';
            if (!is_file($candidate)) {
                throw new NotFoundHttpException('Fichier de prévisualisation introuvable.');
            }
        }

        $realPreviewRoot = realpath($previewRoot);
        $realCandidate = realpath($candidate);
        if ($realPreviewRoot === false || $realCandidate === false || !str_starts_with($realCandidate, $realPreviewRoot)) {
            throw new NotFoundHttpException('Chemin hors périmètre.');
        }

        $ext = strtolower(pathinfo($realCandidate, PATHINFO_EXTENSION));
        $mimeType = match ($ext) {
            'html' => 'text/html; charset=utf-8',
            'css' => 'text/css; charset=utf-8',
            'json' => 'application/json; charset=utf-8',
            'jsonld' => 'application/ld+json; charset=utf-8',
            'md' => 'text/markdown; charset=utf-8',
            'pdf' => 'application/pdf',
            'zip' => 'application/zip',
            default => 'application/octet-stream',
        };

        $response = new BinaryFileResponse($realCandidate);
        $response->headers->set('Content-Type', $mimeType);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
