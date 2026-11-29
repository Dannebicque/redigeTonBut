<?php

declare(strict_types=1);

namespace App\Publication\Generator;

use App\Entity\Publication\ProgrammePublication;
use App\Publication\Dto\PublishedProgrammeDto;
use App\Publication\Enum\PdfOfficialStatus;
use App\Publication\Enum\PublicationFormat;
use App\Publication\Normalizer\SnapshotHydrator;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Validator\JsonSchemaValidator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Génère les fichiers JSON d'une publication (`programme.json`, JSON thématiques et `manifest.json`)
 * exclusivement à partir du snapshot normalisé immuable.
 */
final class JsonPublicationGenerator
{
    private readonly Filesystem $filesystem;

    public function __construct(
        private readonly SnapshotHydrator $snapshotHydrator,
        private readonly SpecialiteSlugResolver $slugResolver,
        private readonly JsonSchemaValidator $schemaValidator,
        #[Autowire('%publication.public_base_url%')]
        private readonly string $publicBaseUrl,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * Génère les fichiers JSON de la publication dans `$targetDir` (qui correspond au répertoire
     * de version canonique `{slug}/{annee}/`).
     *
     * @param list<ProgrammePublication> $previousRevisions
     *
     * @return array{
     *     artefacts: list<array{path: string, media_type: string, sha256: string, bytes: int}>,
     *     checksums: array<string, string>,
     *     manifest_sha256: string
     * }
     */
    public function generateProgrammeJsonFiles(
        ProgrammePublication $publication,
        string $targetDir,
        array $previousRevisions = [],
    ): array {
        $this->filesystem->mkdir($targetDir);

        $dto = $this->snapshotHydrator->hydrate($publication->getSnapshot());
        $publicationMeta = $this->snapshotHydrator->buildPublicationMetadata($publication);

        $filesToWrite = [
            'programme.json' => PublishedProgrammeDto::encodeJson(
                $dto->toPublicProgrammeArray($this->publicBaseUrl, $publicationMeta),
                true
            ),
            'competences.json' => PublishedProgrammeDto::encodeJson($dto->toCompetencesPayload($publicationMeta), true),
            'parcours.json' => PublishedProgrammeDto::encodeJson($dto->toParcoursPayload($publicationMeta), true),
            'structure.json' => PublishedProgrammeDto::encodeJson($dto->toStructurePayload($publicationMeta), true),
            'ressources.json' => PublishedProgrammeDto::encodeJson($dto->toRessourcesPayload($publicationMeta), true),
            'saes.json' => PublishedProgrammeDto::encodeJson($dto->toSaesPayload($publicationMeta), true),
        ];

        // Validation stricte du programme complet avant écriture
        $this->schemaValidator->assertValidJsonString($filesToWrite['programme.json'], 'programme.schema.json');

        $artefacts = [];
        $checksums = [];
        foreach ($filesToWrite as $relativePath => $content) {
            $fullPath = rtrim($targetDir, '/') . '/' . $relativePath;
            $this->filesystem->dumpFile($fullPath, $content);
            $sha = hash('sha256', $content);
            $checksums[$relativePath] = $sha;
            $artefacts[] = [
                'path' => $relativePath,
                'media_type' => 'application/json',
                'sha256' => $sha,
                'bytes' => strlen($content),
            ];
        }

        // Le manifeste est généré et validé en dernier (ou complété après génération des autres formats).
        $manifestJson = $this->buildManifestJson($publication, $dto, $artefacts, $previousRevisions);
        $this->schemaValidator->assertValidJsonString($manifestJson, 'manifest.schema.json');

        $manifestPath = rtrim($targetDir, '/') . '/manifest.json';
        $this->filesystem->dumpFile($manifestPath, $manifestJson);
        $manifestSha = hash('sha256', $manifestJson);
        $checksums['manifest.json'] = $manifestSha;

        return [
            'artefacts' => $artefacts,
            'checksums' => $checksums,
            'manifest_sha256' => $manifestSha,
        ];
    }

    /**
     * Régénère uniquement `manifest.json` en incluant tous les artefacts générés (JSON, MD, PDF, ZIP...).
     *
     * @param list<array{path: string, media_type: string, sha256: string, bytes: int}> $artefacts
     * @param list<ProgrammePublication>                                                 $previousRevisions
     */
    public function writeManifest(
        ProgrammePublication $publication,
        string $targetDir,
        array $artefacts,
        array $previousRevisions = [],
    ): string {
        $dto = $this->snapshotHydrator->hydrate($publication->getSnapshot());
        $manifestJson = $this->buildManifestJson($publication, $dto, $artefacts, $previousRevisions);
        $this->schemaValidator->assertValidJsonString($manifestJson, 'manifest.schema.json');
        $this->filesystem->dumpFile(rtrim($targetDir, '/') . '/manifest.json', $manifestJson);

        return hash('sha256', $manifestJson);
    }

    /**
     * @param list<array{path: string, media_type: string, sha256: string, bytes: int}> $artefacts
     * @param list<ProgrammePublication>                                                 $previousRevisions
     */
    private function buildManifestJson(
        ProgrammePublication $publication,
        PublishedProgrammeDto $dto,
        array $artefacts,
        array $previousRevisions,
    ): string {
        $departement = $publication->getDepartement();
        $versionAnnee = $publication->getVersionAnnee();
        $versionSlug = $publication->getSpecialiteSlug();
        $primarySlug = $this->slugResolver->resolvePrimarySlug($departement);
        $versionSigle = $this->slugResolver->resolveVersionSigle($departement, $versionAnnee);
        $aliases = $this->slugResolver->getAliases($departement, $versionAnnee);

        $pdfStatus = $publication->getPdfOfficialStatus();
        $pdfWarning = match ($pdfStatus) {
            PdfOfficialStatus::GENERATED_INFORMATIVE => 'Document généré depuis ORéBUT à titre informatif ; seul le texte publié au BOESR/Journal officiel fait foi.',
            PdfOfficialStatus::REGULATORY_VALIDATED => 'Document validé comme conforme au programme national officiel.',
            PdfOfficialStatus::NONE => null,
        };

        $revisionsPrecedentes = [];
        foreach ($previousRevisions as $prev) {
            if ($prev->getRevision() >= $publication->getRevision()) {
                continue;
            }
            $revisionsPrecedentes[] = [
                'revision' => $prev->getRevision(),
                'statut' => $prev->getStatus()->value,
                'snapshot_sha256' => $prev->getSnapshotSha256(),
                'url_html' => sprintf('/%s/%d/revisions/r%d/', $versionSlug, $versionAnnee, $prev->getRevision()),
            ];
        }

        $formats = $publication->getAvailableFormats();
        if (!in_array(PublicationFormat::JSON->value, $formats, true)) {
            array_unshift($formats, PublicationFormat::JSON->value);
        }

        $manifest = [
            '$schema' => rtrim($this->publicBaseUrl, '/') . '/schemas/manifest.schema.json',
            'schema_version' => PublishedProgrammeDto::SCHEMA_VERSION,
            'publication_id' => (string) $publication->getId(),
            'programme_id' => $dto->id,
            'specialite' => [
                'slug' => $versionSlug,
                'primary_slug' => $primarySlug,
                'aliases' => $aliases,
                'sigle' => $versionSigle,
                'libelle' => (string) $departement->getLibelle(),
            ],
            'version_annee' => $versionAnnee,
            'revision' => $publication->getRevision(),
            'statut' => $publication->getStatus()->value,
            'is_current_for_version' => $publication->isCurrentForVersion(),
            'dates' => [
                'generated_at' => $publication->getGeneratedAt()->format(\DateTimeInterface::ATOM),
                'validated_at' => $publication->getValidatedAt()?->format(\DateTimeInterface::ATOM),
                'published_at' => $publication->getPublishedAt()?->format(\DateTimeInterface::ATOM),
                'withdrawn_at' => $publication->getWithdrawnAt()?->format(\DateTimeInterface::ATOM),
            ],
            'application' => [
                'premiere_rentree' => $publication->getFirstAcademicYear(),
                'derniere_rentree' => $publication->getLastAcademicYear(),
                'regles_transitoires' => $publication->getTransitionRules(),
            ],
            'reglementaire' => [
                'reference' => $publication->getRegulatoryReference(),
                'source_officielle_url' => $publication->getOfficialSourceUrl(),
                'pdf_statut' => $pdfStatus->value,
                'pdf_avertissement' => $pdfWarning,
            ],
            'snapshot_sha256' => $publication->getSnapshotSha256(),
            'formats_disponibles' => array_values($formats),
            'artefacts' => $artefacts,
            'revisions_precedentes' => $revisionsPrecedentes,
        ];

        return json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }
}
