<?php

declare(strict_types=1);

namespace App\Publication\Generator;

use App\Entity\Departement;
use App\Entity\Publication\ProgrammePublication;
use App\Publication\Enum\PublicationFormat;
use App\Publication\Normalizer\SnapshotHydrator;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Service\SafeContentRenderer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Génère les exports structurés autonomes conformes à Schema.org (JSON-LD) :
 * - `{slug}/{annee}/programme.schemaorg.jsonld` pour chaque version de programme national
 * - `catalogue.schemaorg.jsonld` pour l'index global des programmes publiés.
 */
final class SchemaOrgJsonLdGenerator
{
    private const string ETALAB_LICENSE_URL = 'https://www.etalab.gouv.fr/licence-ouverte-open-licence/';

    private readonly Filesystem $filesystem;

    public function __construct(
        private readonly SnapshotHydrator $snapshotHydrator,
        private readonly SpecialiteSlugResolver $slugResolver,
        private readonly SafeContentRenderer $contentRenderer,
        #[Autowire('%publication.public_base_url%')]
        private readonly string $publicBaseUrl,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * Écrit `{targetDir}/programme.schemaorg.jsonld` et retourne ses métadonnées d'artefact.
     *
     * @return array{path: string, media_type: string, sha256: string, bytes: int}
     */
    public function generateProgramme(ProgrammePublication $publication, string $targetDir): array
    {
        $payload = $this->buildProgrammePayload($publication);
        $jsonLd = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        $this->filesystem->mkdir($targetDir);
        $fullPath = rtrim($targetDir, '/') . '/programme.schemaorg.jsonld';
        $this->filesystem->dumpFile($fullPath, $jsonLd);

        return [
            'path' => 'programme.schemaorg.jsonld',
            'media_type' => 'application/ld+json',
            'sha256' => hash('sha256', $jsonLd),
            'bytes' => strlen($jsonLd),
        ];
    }

    /**
     * Écrit `{outputDir}/catalogue.schemaorg.jsonld` et retourne son empreinte SHA-256.
     *
     * @param list<ProgrammePublication> $activePublications
     */
    public function generateCatalogue(
        array $activePublications,
        string $outputDir,
        ?\DateTimeImmutable $generatedAt = null,
    ): string {
        $payload = $this->buildCataloguePayload($activePublications, $generatedAt);
        $jsonLd = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        $this->filesystem->mkdir($outputDir);
        $targetPath = rtrim($outputDir, '/') . '/catalogue.schemaorg.jsonld';
        $this->filesystem->dumpFile($targetPath, $jsonLd);

        return hash('sha256', $jsonLd);
    }

    /**
     * @return array<string, mixed>
     */
    public function buildProgrammePayload(ProgrammePublication $publication): array
    {
        $dto = $this->snapshotHydrator->hydrate($publication->getSnapshot());
        $meta = $this->snapshotHydrator->buildPublicationMetadata($publication);

        $baseUrl = rtrim($this->publicBaseUrl, '/');
        $versionSlug = (string) ($dto->specialite['slug'] ?? $publication->getSpecialiteSlug());
        $versionAnnee = (int) ($dto->specialite['version_annee'] ?? $publication->getVersionAnnee());
        $sigle = (string) ($dto->specialite['sigle'] ?? '');
        $libelle = (string) ($dto->specialite['libelle'] ?? '');
        $aliases = array_values(array_filter(
            is_array($dto->specialite['aliases'] ?? null) ? $dto->specialite['aliases'] : [],
            static fn (mixed $v): bool => is_string($v) && $v !== ''
        ));

        $docBase = sprintf('%s/%s/%d/programme.schemaorg.jsonld', $baseUrl, $versionSlug, $versionAnnee);
        $programId = $docBase . '#program';
        $termSetId = $docBase . '#competences';
        $datasetId = $docBase . '#dataset';
        $providerId = $baseUrl . '/#provider';

        $presentationDesc = $this->contentRenderer->plainExcerpt(
            is_string($dto->specialite['presentation'] ?? null) ? $dto->specialite['presentation'] : null,
            600
        );
        if ($presentationDesc === '') {
            $presentationDesc = sprintf(
                'Programme national %d du Bachelor Universitaire de Technologie %s (%s).',
                $versionAnnee,
                $libelle,
                $sigle
            );
        }

        $semestreLabelById = [];
        foreach ($dto->semestres as $sem) {
            $semestreLabelById[(string) ($sem['id'] ?? '')] = (string) ($sem['libelle'] ?? ('S' . (int) ($sem['ordre_lmd'] ?? 1)));
        }

        // 1. DefinedTerm (compétences & apprentissages critiques)
        $definedTermNodes = [];
        $termRefs = [];
        $acIdMap = [];
        $compIdMap = [];

        foreach ($dto->competences as $comp) {
            $compNum = (int) ($comp['numero'] ?? 0);
            $compSlug = (string) ($comp['slug'] ?? ('c' . $compNum));
            $compNodeId = $docBase . '#comp-' . $compSlug;
            $compUrn = (string) ($comp['id'] ?? '');
            if ($compUrn !== '') {
                $compIdMap[$compUrn] = $compNodeId;
            }

            $compTitle = trim((string) ($comp['libelle'] ?? $comp['nom_court'] ?? ''));
            $ceTexts = [];
            foreach ($comp['composantes_essentielles'] ?? [] as $ce) {
                $ceLib = trim((string) ($ce['libelle'] ?? ''));
                if ($ceLib !== '') {
                    $ceTexts[] = trim((string) ($ce['code'] ?? '')) . ': ' . $ceLib;
                }
            }

            $compTerm = [
                '@type' => 'DefinedTerm',
                '@id' => $compNodeId,
                'identifier' => $compUrn !== '' ? $compUrn : $compNodeId,
                'termCode' => sprintf('C%d', $compNum),
                'name' => $compTitle,
                'inDefinedTermSet' => ['@id' => $termSetId],
            ];
            if ($ceTexts !== []) {
                $compTerm['description'] = implode(' | ', $ceTexts);
            }

            $definedTermNodes[] = $compTerm;
            $termRefs[] = ['@id' => $compNodeId];

            foreach ($comp['niveaux'] ?? [] as $niveau) {
                foreach ($niveau['apprentissages_critiques'] ?? [] as $ac) {
                    $acUrn = (string) ($ac['id'] ?? '');
                    $acCode = trim((string) ($ac['code'] ?? ''));
                    $acSlug = strtolower(trim((string) preg_replace('/[^a-z0-9\-_]+/i', '-', $acCode !== '' ? $acCode : 'ac'), '-'));
                    $acNodeId = $docBase . '#ac-' . $acSlug;
                    if ($acUrn !== '') {
                        $acIdMap[$acUrn] = $acNodeId;
                    }

                    $acTerm = [
                        '@type' => 'DefinedTerm',
                        '@id' => $acNodeId,
                        'identifier' => $acUrn !== '' ? $acUrn : $acNodeId,
                        'termCode' => $acCode,
                        'name' => trim((string) ($ac['libelle'] ?? '')),
                        'inDefinedTermSet' => ['@id' => $termSetId],
                        'broader' => ['@id' => $compNodeId],
                    ];

                    $definedTermNodes[] = $acTerm;
                    $termRefs[] = ['@id' => $acNodeId];
                }
            }
        }

        $termSetNode = [
            '@type' => 'DefinedTermSet',
            '@id' => $termSetId,
            'name' => sprintf('Référentiel de compétences — B.U.T. %s (PN %d)', $sigle, $versionAnnee),
            'description' => sprintf(
                '%d compétence(s) terminale(s) et apprentissages critiques du B.U.T. %s.',
                count($dto->competences),
                $sigle
            ),
            'inLanguage' => 'fr',
            'hasDefinedTerm' => $termRefs,
        ];

        // 2. Course (ressources & SAÉ nationales)
        $courseNodes = [];
        $courseRefs = [];

        foreach ($dto->ressources as $res) {
            $rSlug = (string) ($res['slug'] ?? '');
            $rCode = trim((string) ($res['code'] ?? ''));
            $rLib = trim((string) ($res['libelle'] ?? ''));
            $rNodeId = $docBase . '#course-' . ($rSlug !== '' ? $rSlug : md5($rCode . $rLib));
            $semLabel = $semestreLabelById[(string) ($res['semestre_id'] ?? '')] ?? '';

            $desc = $this->contentRenderer->plainExcerpt(is_string($res['description'] ?? null) ? $res['description'] : null, 500);
            if ($desc === '') {
                $desc = sprintf('Ressource %s (%s) — B.U.T. %s PN %d.', $rCode, $rLib, $sigle, $versionAnnee);
            }

            $course = [
                '@type' => 'Course',
                '@id' => $rNodeId,
                'identifier' => (string) ($res['id'] ?? $rNodeId),
                'courseCode' => $rCode,
                'name' => trim($rCode . ' — ' . $rLib),
                'description' => $desc,
                'inLanguage' => 'fr',
                'educationalLevel' => trim(sprintf(
                    'B.U.T. %s — PN %d %s (Ressource)',
                    $sigle,
                    $versionAnnee,
                    $semLabel !== '' ? '— ' . $semLabel : ''
                )),
                'isPartOf' => ['@id' => $programId],
                'provider' => ['@id' => $providerId],
            ];

            $keywords = array_values(array_filter(
                is_array($res['mots_cles'] ?? null) ? $res['mots_cles'] : [],
                static fn (mixed $v): bool => is_string($v) && $v !== ''
            ));
            if ($keywords !== []) {
                $course['keywords'] = $keywords;
            }

            $heuresTotales = (float) ($res['volumes']['heures_totales'] ?? 0.0);
            if ($heuresTotales > 0.0) {
                $course['timeRequired'] = $this->formatHoursDuration($heuresTotales);
            }

            $teaches = $this->collectCourseTeaches($res, $acIdMap, $compIdMap);
            if ($teaches !== []) {
                $course['teaches'] = $teaches;
            }

            $courseNodes[] = $course;
            $courseRefs[] = ['@id' => $rNodeId];
        }

        foreach ($dto->saes as $sae) {
            $sSlug = (string) ($sae['slug'] ?? '');
            $sCode = trim((string) ($sae['code'] ?? ''));
            $sLib = trim((string) ($sae['libelle'] ?? ''));
            $sNodeId = $docBase . '#course-' . ($sSlug !== '' ? $sSlug : md5($sCode . $sLib));
            $semLabel = $semestreLabelById[(string) ($sae['semestre_id'] ?? '')] ?? '';

            $rawSaeDesc = is_string($sae['description'] ?? null)
                ? $sae['description']
                : (is_string($sae['objectifs'] ?? null) ? $sae['objectifs'] : null);
            $desc = $this->contentRenderer->plainExcerpt($rawSaeDesc, 500);
            if ($desc === '') {
                $desc = sprintf('Situation d\'apprentissage et d\'évaluation %s (%s) — B.U.T. %s PN %d.', $sCode, $sLib, $sigle, $versionAnnee);
            }

            $flags = ['SAÉ'];
            if (!empty($sae['portfolio'])) {
                $flags[] = 'Portfolio';
            }
            if (!empty($sae['stage'])) {
                $flags[] = 'Stage';
            }

            $course = [
                '@type' => 'Course',
                '@id' => $sNodeId,
                'identifier' => (string) ($sae['id'] ?? $sNodeId),
                'courseCode' => $sCode,
                'name' => trim($sCode . ' — ' . $sLib),
                'description' => $desc,
                'inLanguage' => 'fr',
                'educationalLevel' => trim(sprintf(
                    'B.U.T. %s — PN %d %s (%s)',
                    $sigle,
                    $versionAnnee,
                    $semLabel !== '' ? '— ' . $semLabel : '',
                    implode(', ', $flags)
                )),
                'isPartOf' => ['@id' => $programId],
                'provider' => ['@id' => $providerId],
            ];

            $projetPpn = (float) ($sae['projet_ppn'] ?? 0.0);
            if ($projetPpn > 0.0) {
                $course['timeRequired'] = $this->formatHoursDuration($projetPpn);
            }

            $teaches = $this->collectCourseTeaches($sae, $acIdMap, $compIdMap);
            if ($teaches !== []) {
                $course['teaches'] = $teaches;
            }

            $courseNodes[] = $course;
            $courseRefs[] = ['@id' => $sNodeId];
        }

        // 3. EducationalOccupationalProgram
        $program = [
            '@type' => 'EducationalOccupationalProgram',
            '@id' => $programId,
            'identifier' => $dto->id,
            'name' => sprintf('B.U.T. %s — %s (Programme national %d)', $sigle, $libelle, $versionAnnee),
            'alternateName' => array_values(array_unique(array_filter([$sigle, ...$aliases]))),
            'description' => $presentationDesc,
            'url' => sprintf('%s/%s/%d/programme.json', $baseUrl, $versionSlug, $versionAnnee),
            'inLanguage' => 'fr',
            'programType' => 'Bachelor Universitaire de Technologie',
            'educationalCredentialAwarded' => 'Bachelor Universitaire de Technologie (B.U.T.) — Grade de licence',
            'timeToComplete' => 'P3Y',
            'numberOfCredits' => [
                '@type' => 'StructuredValue',
                'value' => 180,
                'unitText' => 'ECTS',
            ],
            'version' => sprintf('%d.r%d', $versionAnnee, $publication->getRevision()),
            'provider' => ['@id' => $providerId],
        ];

        $premiere = $publication->getFirstAcademicYear();
        $derniere = $publication->getLastAcademicYear();
        $program['temporalCoverage'] = $derniere !== null
            ? sprintf('%d/%d', $premiere, $derniere)
            : sprintf('%d/..', $premiere);

        if ($meta['published_at'] !== null) {
            $program['datePublished'] = $meta['published_at'];
        }
        $program['dateModified'] = $meta['generated_at'];

        if (!empty($meta['source_officielle_url']) && is_string($meta['source_officielle_url'])) {
            $program['isBasedOn'] = $meta['source_officielle_url'];
        }
        if (!empty($meta['reference_reglementaire']) && is_string($meta['reference_reglementaire'])) {
            $program['citation'] = $meta['reference_reglementaire'];
        }
        if ($termRefs !== []) {
            $program['teaches'] = $termRefs;
        }
        if ($courseRefs !== []) {
            $program['hasCourse'] = $courseRefs;
        }

        // 4. Dataset & Distributions
        $versionBaseUrl = sprintf('%s/%s/%d', $baseUrl, $versionSlug, $versionAnnee);
        $formats = $publication->getAvailableFormats();

        $distributions = [
            [
                '@type' => 'DataDownload',
                'name' => 'Schema.org JSON-LD',
                'encodingFormat' => 'application/ld+json',
                'contentUrl' => $versionBaseUrl . '/programme.schemaorg.jsonld',
            ],
            [
                '@type' => 'DataDownload',
                'name' => 'Programme complet JSON',
                'encodingFormat' => 'application/json',
                'contentUrl' => $versionBaseUrl . '/programme.json',
            ],
            [
                '@type' => 'DataDownload',
                'name' => 'Manifeste SHA-256',
                'encodingFormat' => 'application/json',
                'contentUrl' => $versionBaseUrl . '/manifest.json',
            ],
        ];

        if (in_array(PublicationFormat::MARKDOWN->value, $formats, true)) {
            $distributions[] = [
                '@type' => 'DataDownload',
                'name' => 'Programme Markdown',
                'encodingFormat' => 'text/markdown',
                'contentUrl' => $versionBaseUrl . '/programme.md',
            ];
        }
        if ($publication->getPdfRelativePath() !== null && in_array(PublicationFormat::PDF->value, $formats, true)) {
            $distributions[] = [
                '@type' => 'DataDownload',
                'name' => 'Référentiel PDF',
                'encodingFormat' => 'application/pdf',
                'contentUrl' => $versionBaseUrl . '/programme.pdf',
            ];
        }
        $distributions[] = [
            '@type' => 'DataDownload',
            'name' => 'Bundle ZIP complet de la version',
            'encodingFormat' => 'application/zip',
            'contentUrl' => sprintf('%s/programme-%s-%d.zip', $versionBaseUrl, $versionSlug, $versionAnnee),
        ];

        $dataset = [
            '@type' => 'Dataset',
            '@id' => $datasetId,
            'identifier' => $dto->id . ':dataset',
            'name' => sprintf('Export officiel B.U.T. %s — PN %d', $sigle, $versionAnnee),
            'description' => $presentationDesc,
            'url' => $versionBaseUrl . '/programme.schemaorg.jsonld',
            'inLanguage' => 'fr',
            'version' => sprintf('%d.r%d', $versionAnnee, $publication->getRevision()),
            'license' => self::ETALAB_LICENSE_URL,
            'creator' => ['@id' => $providerId],
            'about' => ['@id' => $programId],
            'distribution' => $distributions,
        ];

        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                $this->buildProviderOrganization($providerId),
                $program,
                $dataset,
                $termSetNode,
                ...$definedTermNodes,
                ...$courseNodes,
            ],
        ];
    }

    /**
     * @param list<ProgrammePublication> $activePublications
     *
     * @return array<string, mixed>
     */
    public function buildCataloguePayload(
        array $activePublications,
        ?\DateTimeImmutable $generatedAt = null,
    ): array {
        $baseUrl = rtrim($this->publicBaseUrl, '/');
        $providerId = $baseUrl . '/#provider';
        $catalogId = $baseUrl . '/catalogue.schemaorg.jsonld#catalog';
        $datasetId = $baseUrl . '/catalogue.schemaorg.jsonld#dataset';
        $generatedIso = ($generatedAt ?? new \DateTimeImmutable())->format(\DateTimeInterface::ATOM);

        $sorted = $activePublications;
        usort($sorted, static function (ProgrammePublication $a, ProgrammePublication $b): int {
            $annexeCmp = ($a->getDepartement()->getNumeroAnnexe() ?? 999) <=> ($b->getDepartement()->getNumeroAnnexe() ?? 999);
            if ($annexeCmp !== 0) {
                return $annexeCmp;
            }
            $sigleCmp = strcmp((string) $a->getDepartement()->getSigle(), (string) $b->getDepartement()->getSigle());

            return $sigleCmp !== 0 ? $sigleCmp : ($a->getVersionAnnee() <=> $b->getVersionAnnee());
        });

        $programNodes = [];
        $programRefs = [];
        foreach ($sorted as $pub) {
            $dept = $pub->getDepartement();
            $versionAnnee = $pub->getVersionAnnee();
            $versionSlug = $pub->getSpecialiteSlug();
            $sigle = $this->slugResolver->resolveVersionSigle($dept, $versionAnnee);
            $libelle = (string) $dept->getLibelle();
            $versionBaseUrl = sprintf('%s/%s/%d', $baseUrl, $versionSlug, $versionAnnee);
            $progNodeId = $versionBaseUrl . '/programme.schemaorg.jsonld#program';

            $entry = [
                '@type' => 'EducationalOccupationalProgram',
                '@id' => $progNodeId,
                'identifier' => sprintf('urn:orebut:programme:%s:%d', $versionSlug, $versionAnnee),
                'name' => sprintf('B.U.T. %s — %s (Programme national %d)', $sigle, $libelle, $versionAnnee),
                'alternateName' => array_values(array_unique(array_filter([
                    $sigle,
                    ...$this->slugResolver->getAliases($dept, $versionAnnee),
                ]))),
                'inLanguage' => 'fr',
                'programType' => 'Bachelor Universitaire de Technologie',
                'timeToComplete' => 'P3Y',
                'version' => sprintf('%d.r%d', $versionAnnee, $pub->getRevision()),
                'temporalCoverage' => $pub->getLastAcademicYear() !== null
                    ? sprintf('%d/%d', $pub->getFirstAcademicYear(), $pub->getLastAcademicYear())
                    : sprintf('%d/..', $pub->getFirstAcademicYear()),
                'url' => $versionBaseUrl . '/programme.json',
                'provider' => ['@id' => $providerId],
            ];

            if (in_array(PublicationFormat::SCHEMAORG->value, $pub->getAvailableFormats(), true)) {
                $entry['subjectOf'] = [
                    '@type' => 'DataDownload',
                    'encodingFormat' => 'application/ld+json',
                    'contentUrl' => $versionBaseUrl . '/programme.schemaorg.jsonld',
                ];
            }

            if ($pub->getPublishedAt() !== null) {
                $entry['datePublished'] = $pub->getPublishedAt()->format(\DateTimeInterface::ATOM);
            }
            if ($pub->getOfficialSourceUrl() !== null) {
                $entry['isBasedOn'] = $pub->getOfficialSourceUrl();
            }
            if ($pub->getRegulatoryReference() !== null) {
                $entry['citation'] = $pub->getRegulatoryReference();
            }

            $programNodes[] = $entry;
            $programRefs[] = ['@id' => $progNodeId];
        }

        $dataset = [
            '@type' => 'Dataset',
            '@id' => $datasetId,
            'name' => 'Référentiel ouvert des programmes nationaux du B.U.T. — ORéBUT',
            'description' => 'Index officiel des programmes nationaux des spécialités du Bachelor Universitaire de Technologie (JSON, Schema.org JSON-LD, Markdown, PDF, ZIP), hors adaptations locales.',
            'url' => $baseUrl . '/catalogue.json',
            'inLanguage' => 'fr',
            'dateModified' => $generatedIso,
            'license' => self::ETALAB_LICENSE_URL,
            'creator' => ['@id' => $providerId],
            'hasPart' => $programRefs,
            'distribution' => [
                [
                    '@type' => 'DataDownload',
                    'name' => 'Catalogue JSON',
                    'encodingFormat' => 'application/json',
                    'contentUrl' => $baseUrl . '/catalogue.json',
                ],
                [
                    '@type' => 'DataDownload',
                    'name' => 'Catalogue Schema.org JSON-LD',
                    'encodingFormat' => 'application/ld+json',
                    'contentUrl' => $baseUrl . '/catalogue.schemaorg.jsonld',
                ],
                [
                    '@type' => 'DataDownload',
                    'name' => 'Archive ZIP complète',
                    'encodingFormat' => 'application/zip',
                    'contentUrl' => $baseUrl . '/orebut-publications-bundle.zip',
                ],
            ],
        ];

        $catalog = [
            '@type' => 'DataCatalog',
            '@id' => $catalogId,
            'name' => 'Catalogue officiel des programmes nationaux du B.U.T. (ORéBUT)',
            'inLanguage' => 'fr',
            'dateModified' => $generatedIso,
            'license' => self::ETALAB_LICENSE_URL,
            'publisher' => ['@id' => $providerId],
            'dataset' => [['@id' => $datasetId]],
        ];

        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                $this->buildProviderOrganization($providerId),
                $catalog,
                $dataset,
                ...$programNodes,
            ],
        ];
    }

    /**
     * @param array<string, mixed>  $item
     * @param array<string, string> $acIdMap
     * @param array<string, string> $compIdMap
     *
     * @return list<array{'@id': string}>
     */
    private function collectCourseTeaches(array $item, array $acIdMap, array $compIdMap): array
    {
        $refs = [];
        $seen = [];

        foreach ($item['apprentissages_critiques_ids'] ?? [] as $acUrn) {
            if (is_string($acUrn) && isset($acIdMap[$acUrn]) && !isset($seen[$acIdMap[$acUrn]])) {
                $seen[$acIdMap[$acUrn]] = true;
                $refs[] = ['@id' => $acIdMap[$acUrn]];
            }
        }

        foreach ($item['competences'] ?? [] as $compCoef) {
            $compUrn = is_array($compCoef) ? ($compCoef['competence_id'] ?? null) : null;
            if (is_string($compUrn) && isset($compIdMap[$compUrn]) && !isset($seen[$compIdMap[$compUrn]])) {
                $seen[$compIdMap[$compUrn]] = true;
                $refs[] = ['@id' => $compIdMap[$compUrn]];
            }
        }

        return $refs;
    }

    private function formatHoursDuration(float $hours): string
    {
        $rounded = round($hours, 2);
        if (abs($rounded - round($rounded)) < 0.001) {
            return sprintf('PT%dH', (int) round($rounded));
        }

        $wholeHours = (int) floor($rounded);
        $minutes = (int) round(($rounded - $wholeHours) * 60);
        if ($minutes === 0) {
            return sprintf('PT%dH', $wholeHours);
        }

        return $wholeHours > 0 ? sprintf('PT%dH%dM', $wholeHours, $minutes) : sprintf('PT%dM', $minutes);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildProviderOrganization(string $providerId): array
    {
        return [
            '@type' => 'EducationalOrganization',
            '@id' => $providerId,
            'name' => "Ministère chargé de l'Enseignement supérieur — Réseau des IUT",
            'url' => 'https://www.iut.fr',
        ];
    }
}
