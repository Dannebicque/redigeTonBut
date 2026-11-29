<?php

declare(strict_types=1);

namespace App\Publication\Publisher;

use App\Entity\Publication\ProgrammePublication;
use App\Publication\Enum\PublicationStatus;
use App\Publication\Generator\CatalogueJsonGenerator;
use App\Publication\Generator\HtmlStaticGenerator;
use App\Publication\Generator\LlmsTxtGenerator;
use App\Publication\Service\PublicationWorkflowManager;
use App\Publication\Validator\StaticSiteIntegrityValidator;
use App\Repository\Publication\ProgrammePublicationRepository;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Coordonne la construction complète et déterministe du site public statique
 * dans un répertoire temporaire de staging, suivie d'une validation d'intégrité stricte.
 */
final class StaticBuildCoordinator
{
    private readonly Filesystem $filesystem;

    public function __construct(
        private readonly ProgrammePublicationRepository $publicationRepository,
        private readonly PublicationWorkflowManager $workflowManager,
        private readonly CatalogueJsonGenerator $catalogueGenerator,
        private readonly LlmsTxtGenerator $llmsTxtGenerator,
        private readonly HtmlStaticGenerator $htmlStaticGenerator,
        private readonly StaticSiteIntegrityValidator $integrityValidator,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * @return array{
     *     staging_dir: string,
     *     active_count: int,
     *     withdrawn_count: int,
     *     html_files_count: int,
     *     alias_redirects: array<string, string>,
     *     catalogue_sha256: string
     * }
     */
    public function buildToStaging(?string $customStagingDir = null): array
    {
        $stagingDir = $customStagingDir ?? (sys_get_temp_dir() . '/orebut_pub_staging_' . bin2hex(random_bytes(6)));
        if ($this->filesystem->exists($stagingDir)) {
            $this->filesystem->remove($stagingDir);
        }
        $this->filesystem->mkdir($stagingDir);

        $activePublications = $this->publicationRepository->findAllCurrentPublished();
        $revisionsByVersionKey = [];
        $activeVersionKeys = [];

        foreach ($activePublications as $pub) {
            $versionKey = (int) $pub->getDepartement()->getId() . ':' . $pub->getVersionAnnee();
            $activeVersionKeys[$versionKey] = true;

            $versionDir = sprintf('%s/%s/%d', $stagingDir, $pub->getSpecialiteSlug(), $pub->getVersionAnnee());
            $this->workflowManager->rebuild($pub, $versionDir);

            // Chargement des révisions archivées pour l'historique public
            $allRevs = $this->publicationRepository->findBy(
                [
                    'departement' => $pub->getDepartement(),
                    'versionAnnee' => $pub->getVersionAnnee(),
                ],
                ['revision' => 'DESC']
            );
            $revisionsByVersionKey[$versionKey] = array_values(array_filter(
                $allRevs,
                static fn (mixed $item): bool => $item instanceof ProgrammePublication
            ));
        }

        // Recherche des versions dont la dernière révision est retirée sans révision publiée active
        $withdrawnOnly = [];
        $allWithdrawn = $this->publicationRepository->findBy(['status' => PublicationStatus::WITHDRAWN], ['withdrawnAt' => 'DESC']);
        $seenWithdrawnKeys = [];
        foreach ($allWithdrawn as $w) {
            if (!$w instanceof ProgrammePublication) {
                continue;
            }
            $vKey = (int) $w->getDepartement()->getId() . ':' . $w->getVersionAnnee();
            if (isset($activeVersionKeys[$vKey]) || isset($seenWithdrawnKeys[$vKey])) {
                continue;
            }
            $seenWithdrawnKeys[$vKey] = true;
            $withdrawnOnly[] = $w;
        }

        $catalogueSha256 = $this->catalogueGenerator->generate($activePublications, $stagingDir);
        $this->llmsTxtGenerator->write($stagingDir, $activePublications);

        $htmlResult = $this->htmlStaticGenerator->generateFullSite(
            activePublications: $activePublications,
            siteDir: $stagingDir,
            revisionsByVersionKey: $revisionsByVersionKey,
            withdrawnOnlyPublications: $withdrawnOnly,
            urlPrefix: '',
            generateGlobalFiles: true,
            hasLlmsTxt: true,
        );

        $this->integrityValidator->assertValid($stagingDir, requireLlmsTxt: true);

        return [
            'staging_dir' => $stagingDir,
            'active_count' => count($activePublications),
            'withdrawn_count' => count($withdrawnOnly),
            'html_files_count' => $htmlResult['html_files_count'],
            'alias_redirects' => $htmlResult['alias_redirects'],
            'catalogue_sha256' => $catalogueSha256,
        ];
    }
}
