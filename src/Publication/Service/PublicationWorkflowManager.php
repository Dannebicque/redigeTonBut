<?php

declare(strict_types=1);

namespace App\Publication\Service;

use App\Entity\Departement;
use App\Entity\Publication\ProgrammePublication;
use App\Entity\Publication\PublicationEvent;
use App\Entity\Publication\PublicationSnapshot;
use App\Entity\User;
use App\Entity\Version;
use App\Publication\Dto\PublishedProgrammeDto;
use App\Publication\Enum\PdfOfficialStatus;
use App\Publication\Enum\PublicationFormat;
use App\Publication\Enum\PublicationStatus;
use App\Publication\Generator\CatalogueJsonGenerator;
use App\Publication\Generator\JsonPublicationGenerator;
use App\Publication\Generator\MarkdownPublicationGenerator;
use App\Publication\Generator\PublicationArchiveBuilder;
use App\Publication\Generator\SchemaOrgJsonLdGenerator;
use App\Publication\Normalizer\ProgrammeSnapshotNormalizer;
use App\Publication\Normalizer\SnapshotHydrator;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Validator\JsonSchemaValidator;
use App\Repository\Publication\ProgrammePublicationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Orchestre le cycle de vie des publications : génération de snapshot immuable, validation,
 * reconstruction déterministe, publication, retrait et journalisation d'audit.
 */
final class PublicationWorkflowManager
{
    private readonly Filesystem $filesystem;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProgrammePublicationRepository $publicationRepository,
        private readonly ProgrammeSnapshotNormalizer $normalizer,
        private readonly SnapshotHydrator $snapshotHydrator,
        private readonly SpecialiteSlugResolver $slugResolver,
        private readonly TransitionPolicyResolver $transitionPolicyResolver,
        private readonly JsonPublicationGenerator $jsonGenerator,
        private readonly CatalogueJsonGenerator $catalogueGenerator,
        private readonly JsonSchemaValidator $schemaValidator,
        #[Autowire('%publication.storage_dir%')]
        private readonly string $storageDir,
        private readonly ?MarkdownPublicationGenerator $markdownGenerator = null,
        private readonly ?PdfPublicationAssociator $pdfAssociator = null,
        private readonly ?PublicationArchiveBuilder $archiveBuilder = null,
        private readonly ?SchemaOrgJsonLdGenerator $schemaOrgGenerator = null,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * Génère une nouvelle révision (avec snapshot immuable) pour une Version donnée.
     *
     * @param list<string> $formats
     */
    public function generate(
        Version $version,
        array $formats = [],
        ?User $actor = null,
        ?string $regulatoryReference = null,
        ?string $officialSourceUrl = null,
        bool $dryRun = false,
        ?string $customOutputDir = null,
    ): ProgrammePublication {
        $departement = $version->getDepartement();
        if (!$departement instanceof Departement) {
            throw new \InvalidArgumentException('La version sélectionnée n\'est rattachée à aucun département.');
        }

        $versionAnnee = (int) ($version->getAnnee() ?? 2021);
        $versionSlug = $this->slugResolver->resolveCanonicalSlug($departement, $versionAnnee);
        $transition = $this->transitionPolicyResolver->resolveForVersion($versionAnnee);

        $normalizedFormats = $formats !== []
            ? array_map(static fn (PublicationFormat $f): string => $f->value, PublicationFormat::fromStringList($formats))
            : array_map(static fn (PublicationFormat $f): string => $f->value, PublicationFormat::defaultAll());

        if (!in_array(PublicationFormat::JSON->value, $normalizedFormats, true)) {
            array_unshift($normalizedFormats, PublicationFormat::JSON->value);
        }

        $revision = $dryRun ? 1 : $this->publicationRepository->getNextRevision($departement, $versionAnnee);
        $previousRevision = $dryRun ? null : $this->publicationRepository->findLatestRevision($departement, $versionAnnee);

        $dto = $this->normalizer->normalize($version);
        $canonicalJson = $dto->toCanonicalJson();
        $snapshot = new PublicationSnapshot(PublishedProgrammeDto::SCHEMA_VERSION, $canonicalJson);

        $publication = new ProgrammePublication(
            departement: $departement,
            version: $version,
            specialiteSlug: $versionSlug,
            versionAnnee: $versionAnnee,
            revision: $revision,
            firstAcademicYear: $transition['first_academic_year'],
            lastAcademicYear: $transition['last_academic_year'],
            transitionRules: $transition['regles_transitoires'],
            availableFormats: $normalizedFormats,
            snapshot: $snapshot,
            generatedByUserId: $actor?->getId(),
        );
        $publication->setRegulatoryReference($regulatoryReference);
        $publication->setOfficialSourceUrl($officialSourceUrl);

        if ($previousRevision instanceof ProgrammePublication) {
            $publication->setSupersedesPublication($previousRevision);
        }

        if ($dryRun) {
            $tempDir = $customOutputDir ?? (sys_get_temp_dir() . '/orebut_pub_dryrun_' . bin2hex(random_bytes(6)));
            $versionDir = rtrim($tempDir, '/') . '/' . $versionSlug . '/' . $versionAnnee;
            try {
                $previousRevs = $previousRevision instanceof ProgrammePublication ? [$previousRevision] : [];
                $publication->markGenerated([], null);
                $result = $this->buildVersionArtifacts($publication, $versionDir, $previousRevs, false);
                $publication->setFilesChecksums($result['checksums']);
                $publication->setManifestSha256($result['manifest_sha256']);
                $this->catalogueGenerator->generate([$publication], $tempDir);
                $this->schemaOrgGenerator?->generateCatalogue([$publication], $tempDir);
            } finally {
                if ($customOutputDir === null && $this->filesystem->exists($tempDir)) {
                    $this->filesystem->remove($tempDir);
                }
            }

            return $publication;
        }

        $this->entityManager->persist($publication);
        $this->entityManager->flush();

        $vaultDir = $customOutputDir ?? $this->getSnapshotDir($publication);

        try {
            $previousRevs = $this->loadPreviousRevisions($publication);
            $publication->markGenerated([], null);
            $result = $this->buildVersionArtifacts($publication, $vaultDir, $previousRevs, true);
            $publication->setFilesChecksums($result['checksums']);
            $publication->setManifestSha256($result['manifest_sha256']);

            $event = new PublicationEvent(
                publication: $publication,
                action: 'generate',
                previousStatus: PublicationStatus::GENERATING->value,
                newStatus: PublicationStatus::GENERATED->value,
                actorUserId: $actor?->getId(),
                actorEmailSnapshot: $actor?->getEmail() ?? 'cli',
                context: [
                    'formats' => $publication->getAvailableFormats(),
                    'vault_dir' => $vaultDir,
                    'snapshot_sha256' => $publication->getSnapshotSha256(),
                    'manifest_sha256' => $result['manifest_sha256'],
                    'files_count' => count($result['checksums']),
                    'pdf_status' => $publication->getPdfOfficialStatus()->value,
                ],
            );
            $this->entityManager->persist($event);
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            $publication->markError($e->getMessage());
            $errorEvent = new PublicationEvent(
                publication: $publication,
                action: 'error',
                previousStatus: PublicationStatus::GENERATING->value,
                newStatus: PublicationStatus::ERROR->value,
                actorUserId: $actor?->getId(),
                actorEmailSnapshot: $actor?->getEmail() ?? 'cli',
                context: ['stage' => 'generate'],
                errorMessage: $e->getMessage(),
            );
            $this->entityManager->persist($errorEvent);
            $this->entityManager->flush();

            throw $e;
        }

        return $publication;
    }

    public function validate(
        ProgrammePublication $publication,
        ?User $actor = null,
        ?string $regulatoryReference = null,
        ?string $officialSourceUrl = null,
    ): ProgrammePublication {
        if ($regulatoryReference !== null) {
            $publication->setRegulatoryReference($regulatoryReference !== '' ? $regulatoryReference : null);
        }
        if ($officialSourceUrl !== null) {
            $publication->setOfficialSourceUrl($officialSourceUrl !== '' ? $officialSourceUrl : null);
        }

        if (!$publication->getSnapshot()->verifyIntegrity()) {
            throw new \RuntimeException(sprintf('Intégrité du snapshot compromise pour %s.', (string) $publication));
        }

        $vaultDir = $this->getSnapshotDir($publication);
        $programmeJsonPath = $vaultDir . '/programme.json';
        if (is_file($programmeJsonPath)) {
            $content = file_get_contents($programmeJsonPath);
            if ($content === false) {
                throw new \RuntimeException(sprintf('Impossible de lire %s.', $programmeJsonPath));
            }
            $this->schemaValidator->assertValidJsonString($content, 'programme.schema.json');
        } else {
            $this->rebuild($publication, $vaultDir, $actor);
        }

        $previousStatus = $publication->getStatus()->value;
        $publication->markValidated($actor?->getId());

        $previousRevs = $this->loadPreviousRevisions($publication);
        $result = $this->buildVersionArtifacts($publication, $vaultDir, $previousRevs, false);
        $publication->setFilesChecksums($result['checksums']);
        $publication->setManifestSha256($result['manifest_sha256']);

        $event = new PublicationEvent(
            publication: $publication,
            action: 'validate',
            previousStatus: $previousStatus,
            newStatus: PublicationStatus::VALIDATED->value,
            actorUserId: $actor?->getId(),
            actorEmailSnapshot: $actor?->getEmail() ?? 'cli',
            context: [
                'regulatory_reference' => $publication->getRegulatoryReference(),
                'official_source_url' => $publication->getOfficialSourceUrl(),
            ],
        );
        $this->entityManager->persist($event);
        $this->entityManager->flush();

        return $publication;
    }

    /**
     * Reconstruit déterministement les artefacts (JSON, Markdown, PDF archivé, manifeste, ZIP)
     * depuis le snapshot immuable stocké en base.
     *
     * @return array<string, string> Checksums [fichier => sha256]
     */
    public function rebuild(
        ProgrammePublication $publication,
        ?string $targetDir = null,
        ?User $actor = null,
    ): array {
        $snapshot = $publication->getSnapshot();
        if (!$snapshot->verifyIntegrity()) {
            throw new \RuntimeException(sprintf('Intégrité SHA-256 invalide pour le snapshot %s.', (string) $snapshot->getId()));
        }

        // Vérifie le décodage sans jamais réinterroger Version/Departement pour le contenu pédagogique
        $this->snapshotHydrator->hydrate($snapshot);

        $outputDir = $targetDir ?? $this->getSnapshotDir($publication);
        $previousRevs = $this->loadPreviousRevisions($publication);
        $result = $this->buildVersionArtifacts($publication, $outputDir, $previousRevs, false);

        if ($targetDir === null) {
            $publication->setFilesChecksums($result['checksums']);
            $publication->setManifestSha256($result['manifest_sha256']);

            $event = new PublicationEvent(
                publication: $publication,
                action: 'rebuild',
                previousStatus: $publication->getStatus()->value,
                newStatus: $publication->getStatus()->value,
                actorUserId: $actor?->getId(),
                actorEmailSnapshot: $actor?->getEmail() ?? 'cli',
                context: [
                    'output_dir' => $outputDir,
                    'manifest_sha256' => $result['manifest_sha256'],
                ],
            );
            $this->entityManager->persist($event);
            $this->entityManager->flush();
        }

        return $result['checksums'];
    }

    public function attachOfficialPdf(
        ProgrammePublication $publication,
        string $sourcePdfPath,
        PdfOfficialStatus $officialStatus = PdfOfficialStatus::REGULATORY_VALIDATED,
        ?User $actor = null,
    ): ProgrammePublication {
        if ($this->pdfAssociator === null) {
            throw new \LogicException('PdfPublicationAssociator n\'est pas disponible.');
        }

        $vaultDir = $this->getSnapshotDir($publication);
        $this->pdfAssociator->associateFromFile($publication, $sourcePdfPath, $vaultDir, $officialStatus);

        $previousRevs = $this->loadPreviousRevisions($publication);
        $result = $this->buildVersionArtifacts($publication, $vaultDir, $previousRevs, false);
        $publication->setFilesChecksums($result['checksums']);
        $publication->setManifestSha256($result['manifest_sha256']);

        $event = new PublicationEvent(
            publication: $publication,
            action: 'attach_pdf',
            previousStatus: $publication->getStatus()->value,
            newStatus: $publication->getStatus()->value,
            actorUserId: $actor?->getId(),
            actorEmailSnapshot: $actor?->getEmail() ?? 'cli',
            context: [
                'pdf_official_status' => $officialStatus->value,
                'pdf_sha256' => $publication->getPdfSha256(),
            ],
        );
        $this->entityManager->persist($event);
        $this->entityManager->flush();

        return $publication;
    }

    public function publish(ProgrammePublication $publication, ?User $actor = null): ProgrammePublication
    {
        if (!$publication->getSnapshot()->verifyIntegrity()) {
            throw new \RuntimeException(sprintf('Intégrité du snapshot compromise pour %s.', (string) $publication));
        }

        $previousStatus = $publication->getStatus()->value;

        // Marque l'éventuelle révision précédente publiée comme superseded
        $currentPublished = $this->publicationRepository->findCurrentPublished(
            $publication->getDepartement(),
            $publication->getVersionAnnee()
        );
        if ($currentPublished instanceof ProgrammePublication && !$currentPublished->getId()->equals($publication->getId())) {
            $prevStatus = $currentPublished->getStatus()->value;
            $currentPublished->markSuperseded();
            $this->entityManager->persist(new PublicationEvent(
                publication: $currentPublished,
                action: 'supersede',
                previousStatus: $prevStatus,
                newStatus: PublicationStatus::SUPERSEDED->value,
                actorUserId: $actor?->getId(),
                actorEmailSnapshot: $actor?->getEmail() ?? 'cli',
                context: ['superseded_by_revision' => $publication->getRevision()],
            ));
        }

        $publication->markPublished($actor?->getId());

        $vaultDir = $this->getSnapshotDir($publication);
        $previousRevs = $this->loadPreviousRevisions($publication);
        $result = $this->buildVersionArtifacts($publication, $vaultDir, $previousRevs, false);
        $publication->setFilesChecksums($result['checksums']);
        $publication->setManifestSha256($result['manifest_sha256']);

        $event = new PublicationEvent(
            publication: $publication,
            action: 'publish',
            previousStatus: $previousStatus,
            newStatus: PublicationStatus::PUBLISHED->value,
            actorUserId: $actor?->getId(),
            actorEmailSnapshot: $actor?->getEmail() ?? 'cli',
            context: ['revision' => $publication->getRevision()],
        );
        $this->entityManager->persist($event);
        $this->entityManager->flush();

        return $publication;
    }

    public function withdraw(ProgrammePublication $publication, string $reason, ?User $actor = null): ProgrammePublication
    {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new \InvalidArgumentException('Un motif de retrait est obligatoire.');
        }

        $previousStatus = $publication->getStatus()->value;
        $publication->markWithdrawn($trimmedReason, $actor?->getId());

        $vaultDir = $this->getSnapshotDir($publication);
        if (is_dir($vaultDir)) {
            $previousRevs = $this->loadPreviousRevisions($publication);
            $result = $this->buildVersionArtifacts($publication, $vaultDir, $previousRevs, false);
            $publication->setFilesChecksums($result['checksums']);
            $publication->setManifestSha256($result['manifest_sha256']);
        }

        $event = new PublicationEvent(
            publication: $publication,
            action: 'withdraw',
            previousStatus: $previousStatus,
            newStatus: PublicationStatus::WITHDRAWN->value,
            actorUserId: $actor?->getId(),
            actorEmailSnapshot: $actor?->getEmail() ?? 'cli',
            context: ['reason' => $trimmedReason],
        );
        $this->entityManager->persist($event);
        $this->entityManager->flush();

        return $publication;
    }

    public function restore(ProgrammePublication $publication, ?User $actor = null): ProgrammePublication
    {
        if ($publication->getStatus() !== PublicationStatus::WITHDRAWN) {
            throw new \LogicException('Seule une publication retirée peut être restaurée.');
        }

        return $this->publish($publication, $actor);
    }

    /**
     * @param list<ProgrammePublication> $previousRevs
     *
     * @return array{checksums: array<string, string>, manifest_sha256: string}
     */
    private function buildVersionArtifacts(
        ProgrammePublication $publication,
        string $outputDir,
        array $previousRevs,
        bool $associateFreshPdf,
    ): array {
        $jsonResult = $this->jsonGenerator->generateProgrammeJsonFiles($publication, $outputDir, $previousRevs);
        $artefacts = $jsonResult['artefacts'];
        $checksums = $jsonResult['checksums'];
        $formats = $publication->getAvailableFormats();

        if ($this->schemaOrgGenerator !== null && in_array(PublicationFormat::SCHEMAORG->value, $formats, true)) {
            $schemaOrgArtefact = $this->schemaOrgGenerator->generateProgramme($publication, $outputDir);
            $artefacts[] = $schemaOrgArtefact;
            $checksums[$schemaOrgArtefact['path']] = $schemaOrgArtefact['sha256'];
        }

        if ($this->markdownGenerator !== null && in_array(PublicationFormat::MARKDOWN->value, $formats, true)) {
            $mdArtefact = $this->markdownGenerator->generate($publication, $outputDir);
            $artefacts[] = $mdArtefact;
            $checksums[$mdArtefact['path']] = $mdArtefact['sha256'];
        }

        $pdfArtefact = null;
        if ($this->pdfAssociator !== null) {
            if ($associateFreshPdf && in_array(PublicationFormat::PDF->value, $formats, true)) {
                $pdfArtefact = $this->pdfAssociator->associateFromReadyPdfDocument($publication, $outputDir);
            } elseif ($publication->getPdfRelativePath() !== null) {
                $vaultDir = $this->getSnapshotDir($publication);
                if (rtrim($outputDir, '/') !== rtrim($vaultDir, '/')) {
                    $pdfArtefact = $this->pdfAssociator->copyVaultPdfToTarget($publication, $vaultDir, $outputDir);
                } else {
                    $vaultPdf = rtrim($vaultDir, '/') . '/' . ltrim($publication->getPdfRelativePath(), '/');
                    if (is_file($vaultPdf)) {
                        $sha = (string) hash_file('sha256', $vaultPdf);
                        $pdfArtefact = [
                            'path' => 'programme.pdf',
                            'media_type' => 'application/pdf',
                            'sha256' => $sha,
                            'bytes' => (int) (filesize($vaultPdf) ?: 0),
                        ];
                    }
                }
            }
        }

        if ($pdfArtefact !== null) {
            $artefacts[] = $pdfArtefact;
            $checksums[$pdfArtefact['path']] = $pdfArtefact['sha256'];
        }

        // Réécriture du manifeste avec tous les artefacts (JSON, Schema.org, MD, PDF)
        $manifestSha = $this->jsonGenerator->writeManifest($publication, $outputDir, $artefacts, $previousRevs);
        $checksums['manifest.json'] = $manifestSha;

        if ($this->archiveBuilder !== null) {
            $zipInfo = $this->archiveBuilder->build($publication, $outputDir);
            $checksums[$zipInfo['filename']] = $zipInfo['sha256'];
        }

        return [
            'checksums' => $checksums,
            'manifest_sha256' => $manifestSha,
        ];
    }

    public function getVersionArchivePath(ProgrammePublication $publication): string
    {
        $filename = $this->archiveBuilder?->getArchiveFilename($publication)
            ?? sprintf('programme-%s-%d.zip', $publication->getSpecialiteSlug(), $publication->getVersionAnnee());

        return $this->getSnapshotDir($publication) . '/' . $filename;
    }

    public function getSnapshotDir(ProgrammePublication $publication): string
    {
        return sprintf(
            '%s/snapshots/%s/%d/r%d',
            rtrim($this->storageDir, '/'),
            $publication->getSpecialiteSlug(),
            $publication->getVersionAnnee(),
            $publication->getRevision()
        );
    }

    /**
     * Vérifie si la version source ORéBUT a évolué depuis le dernier snapshot enregistré.
     */
    public function hasSourceChangedSinceSnapshot(ProgrammePublication $publication): bool
    {
        $currentCanonical = $this->normalizer->normalize($publication->getVersion())->toCanonicalJson();

        return !hash_equals($publication->getSnapshotSha256(), hash('sha256', $currentCanonical));
    }

    /**
     * @return list<ProgrammePublication>
     */
    private function loadPreviousRevisions(ProgrammePublication $publication): array
    {
        $all = $this->publicationRepository->findBy(
            [
                'departement' => $publication->getDepartement(),
                'versionAnnee' => $publication->getVersionAnnee(),
            ],
            ['revision' => 'DESC']
        );

        $previous = [];
        foreach ($all as $item) {
            if ($item instanceof ProgrammePublication && $item->getRevision() < $publication->getRevision()) {
                $previous[] = $item;
            }
        }

        return $previous;
    }
}
