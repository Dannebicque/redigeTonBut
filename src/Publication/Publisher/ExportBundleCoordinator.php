<?php

declare(strict_types=1);

namespace App\Publication\Publisher;

use App\Publication\Generator\CatalogueJsonGenerator;
use App\Publication\Generator\LlmsTxtGenerator;
use App\Publication\Generator\SchemaOrgJsonLdGenerator;
use App\Publication\Service\PublicationWorkflowManager;
use App\Publication\Validator\ExportBundleValidator;
use App\Repository\Publication\ProgrammePublicationRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Coordonne la construction complète et déterministe du bundle officiel de fichiers
 * (JSON, Schema.org JSON-LD, Markdown, PDF, schémas, archives ZIP) pour hébergement externe.
 */
final class ExportBundleCoordinator
{
    private readonly Filesystem $filesystem;

    public function __construct(
        private readonly ProgrammePublicationRepository $publicationRepository,
        private readonly PublicationWorkflowManager $workflowManager,
        private readonly CatalogueJsonGenerator $catalogueGenerator,
        private readonly SchemaOrgJsonLdGenerator $schemaOrgGenerator,
        private readonly LlmsTxtGenerator $llmsTxtGenerator,
        private readonly ExportBundleValidator $bundleValidator,
        private readonly ArchiveExportPublisher $archivePublisher,
        #[Autowire('%publication.schema_dir%')]
        private readonly string $schemaDir,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * @return array{
     *     staging_dir: string,
     *     active_count: int,
     *     catalogue_sha256: string,
     *     catalogue_schemaorg_sha256: string,
     *     archive: array{path: string, sha256: string, files_count: int, bytes: int}|null
     * }
     */
    public function buildBundle(?string $customStagingDir = null, ?string $archiveOutPath = null): array
    {
        $stagingDir = $customStagingDir ?? (sys_get_temp_dir() . '/orebut_pub_bundle_' . bin2hex(random_bytes(6)));
        if ($this->filesystem->exists($stagingDir)) {
            $this->filesystem->remove($stagingDir);
        }
        $this->filesystem->mkdir($stagingDir);

        $activePublications = $this->publicationRepository->findAllCurrentPublished();
        foreach ($activePublications as $pub) {
            $versionDir = sprintf('%s/%s/%d', $stagingDir, $pub->getSpecialiteSlug(), $pub->getVersionAnnee());
            $this->workflowManager->rebuild($pub, $versionDir);
        }

        $this->copySchemas($stagingDir);
        $catalogueSha256 = $this->catalogueGenerator->generate($activePublications, $stagingDir);
        $catalogueSchemaOrgSha256 = $this->schemaOrgGenerator->generateCatalogue($activePublications, $stagingDir);
        $this->llmsTxtGenerator->write($stagingDir, $activePublications);

        $this->bundleValidator->assertValid($stagingDir, requireLlmsTxt: true);

        $archiveReport = null;
        if ($archiveOutPath !== null && $archiveOutPath !== '') {
            $archiveReport = $this->archivePublisher->exportZip($stagingDir, $archiveOutPath);
        }

        return [
            'staging_dir' => $stagingDir,
            'active_count' => count($activePublications),
            'catalogue_sha256' => $catalogueSha256,
            'catalogue_schemaorg_sha256' => $catalogueSchemaOrgSha256,
            'archive' => $archiveReport,
        ];
    }

    private function copySchemas(string $root): void
    {
        foreach (['programme.schema.json', 'catalogue.schema.json', 'manifest.schema.json'] as $schemaFile) {
            $src = rtrim($this->schemaDir, '/') . '/' . $schemaFile;
            if (is_file($src)) {
                $this->filesystem->copy($src, rtrim($root, '/') . '/schemas/' . $schemaFile, true);
            }
        }
    }
}
