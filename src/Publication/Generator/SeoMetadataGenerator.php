<?php

declare(strict_types=1);

namespace App\Publication\Generator;

use App\Publication\Dto\PublishedProgrammeDto;
use App\Publication\Service\SafeContentRenderer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Construit les métadonnées structurées Schema.org JSON-LD correspondant exclusivement
 * aux informations visibles sur chaque page du référentiel statique.
 */
final class SeoMetadataGenerator
{
    public function __construct(
        private readonly SafeContentRenderer $contentRenderer,
        #[Autowire('%publication.public_base_url%')]
        private readonly string $publicBaseUrl,
    ) {
    }

    /**
     * @param list<array{label: string, url: string}> $breadcrumbs
     *
     * @return array<string, mixed>
     */
    public function forHubPage(
        string $path,
        string $title,
        string $description,
        array $breadcrumbs,
        bool $includeDataset = false,
        ?string $dateModified = null,
    ): array {
        $baseUrl = rtrim($this->publicBaseUrl, '/');
        $canonical = $baseUrl . '/' . ltrim($path, '/');

        $graph = [
            $this->buildWebPage($canonical, $title, $description, $dateModified),
            $this->buildBreadcrumbList($breadcrumbs),
        ];

        if ($includeDataset) {
            $graph[] = [
                '@type' => 'Dataset',
                '@id' => $baseUrl . '/catalogue.json#dataset',
                'name' => 'Référentiel ouvert des programmes nationaux du B.U.T.',
                'description' => $description,
                'url' => $canonical,
                'inLanguage' => 'fr',
                'license' => 'https://www.etalab.gouv.fr/licence-ouverte-open-licence/',
                'creator' => $this->buildProviderOrganization(),
                'distribution' => [
                    [
                        '@type' => 'DataDownload',
                        'encodingFormat' => 'application/json',
                        'contentUrl' => $baseUrl . '/catalogue.json',
                    ],
                ],
            ];
        }

        return [
            '@context' => 'https://schema.org',
            '@graph' => $graph,
        ];
    }

    /**
     * @param list<array{label: string, url: string}> $breadcrumbs
     * @param array<string, mixed>                    $publicationMeta
     *
     * @return array<string, mixed>
     */
    public function forProgrammeOverview(
        string $path,
        string $title,
        string $description,
        array $breadcrumbs,
        PublishedProgrammeDto $dto,
        array $publicationMeta,
    ): array {
        $baseUrl = rtrim($this->publicBaseUrl, '/');
        $canonical = $baseUrl . '/' . ltrim($path, '/');
        $versionSlug = (string) ($dto->specialite['slug'] ?? '');
        $versionAnnee = (int) ($dto->specialite['version_annee'] ?? 2021);
        $sigle = (string) ($dto->specialite['sigle'] ?? '');
        $libelle = (string) ($dto->specialite['libelle'] ?? '');
        $datePublished = isset($publicationMeta['published_at']) && is_string($publicationMeta['published_at'])
            ? $publicationMeta['published_at']
            : null;
        $dateModified = isset($publicationMeta['generated_at']) && is_string($publicationMeta['generated_at'])
            ? $publicationMeta['generated_at']
            : null;

        $program = [
            '@type' => 'EducationalOccupationalProgram',
            '@id' => $canonical . '#program',
            'name' => sprintf('B.U.T. %s (%s) — Programme national %d', $libelle, $sigle, $versionAnnee),
            'description' => $description,
            'url' => $canonical,
            'inLanguage' => 'fr',
            'programType' => 'Bachelor Universitaire de Technologie',
            'educationalCredentialAwarded' => 'Bachelor Universitaire de Technologie (B.U.T.) — Grade de licence',
            'timeToComplete' => 'P3Y',
            'provider' => $this->buildProviderOrganization(),
        ];

        $premiere = $publicationMeta['premiere_rentree'] ?? null;
        $derniere = $publicationMeta['derniere_rentree'] ?? null;
        if (is_int($premiere)) {
            $program['temporalCoverage'] = $derniere !== null
                ? sprintf('%d/%d', $premiere, (int) $derniere)
                : sprintf('%d/..', $premiere);
        }

        if ($datePublished !== null) {
            $program['datePublished'] = $datePublished;
        }
        if ($dateModified !== null) {
            $program['dateModified'] = $dateModified;
        }
        if (!empty($publicationMeta['source_officielle_url']) && is_string($publicationMeta['source_officielle_url'])) {
            $program['isBasedOn'] = $publicationMeta['source_officielle_url'];
        }
        if (!empty($publicationMeta['reference_reglementaire']) && is_string($publicationMeta['reference_reglementaire'])) {
            $program['citation'] = $publicationMeta['reference_reglementaire'];
        }

        $distributions = [
            [
                '@type' => 'DataDownload',
                'encodingFormat' => 'application/json',
                'contentUrl' => sprintf('%s/%s/%d/programme.json', $baseUrl, $versionSlug, $versionAnnee),
            ],
        ];
        $formats = is_array($publicationMeta['formats_disponibles'] ?? null) ? $publicationMeta['formats_disponibles'] : [];
        if (in_array('markdown', $formats, true)) {
            $distributions[] = [
                '@type' => 'DataDownload',
                'encodingFormat' => 'text/markdown',
                'contentUrl' => sprintf('%s/%s/%d/programme.md', $baseUrl, $versionSlug, $versionAnnee),
            ];
        }

        $dataset = [
            '@type' => 'Dataset',
            '@id' => $canonical . '#dataset',
            'name' => sprintf('Données structurées du B.U.T. %s — PN %d', $sigle, $versionAnnee),
            'description' => $description,
            'url' => $canonical,
            'inLanguage' => 'fr',
            'version' => sprintf('%d.r%d', $versionAnnee, (int) ($publicationMeta['revision'] ?? 1)),
            'creator' => $this->buildProviderOrganization(),
            'distribution' => $distributions,
        ];

        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                $this->buildWebPage($canonical, $title, $description, $dateModified ?? $datePublished),
                $this->buildBreadcrumbList($breadcrumbs),
                $program,
                $dataset,
            ],
        ];
    }

    /**
     * @param list<array{label: string, url: string}> $breadcrumbs
     * @param array<string, mixed>                    $publicationMeta
     *
     * @return array<string, mixed>
     */
    public function forCompetencesPage(
        string $path,
        string $title,
        string $description,
        array $breadcrumbs,
        PublishedProgrammeDto $dto,
        array $publicationMeta,
    ): array {
        $baseUrl = rtrim($this->publicBaseUrl, '/');
        $canonical = $baseUrl . '/' . ltrim($path, '/');

        $terms = [];
        foreach ($dto->competences as $comp) {
            $compSlug = (string) ($comp['slug'] ?? '');
            $terms[] = [
                '@type' => 'DefinedTerm',
                'termCode' => sprintf('C%d', (int) ($comp['numero'] ?? 0)),
                'name' => (string) ($comp['libelle'] ?? $comp['nom_court'] ?? ''),
                'url' => $canonical . '#comp-' . $compSlug,
            ];
        }

        $termSet = [
            '@type' => 'DefinedTermSet',
            '@id' => $canonical . '#competences',
            'name' => $title,
            'description' => $description,
            'hasDefinedTerm' => $terms,
        ];

        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                $this->buildWebPage($canonical, $title, $description, is_string($publicationMeta['generated_at'] ?? null) ? $publicationMeta['generated_at'] : null),
                $this->buildBreadcrumbList($breadcrumbs),
                $termSet,
            ],
        ];
    }

    /**
     * @param list<array{label: string, url: string}> $breadcrumbs
     * @param array<string, mixed>                    $item
     * @param array<string, mixed>                    $publicationMeta
     *
     * @return array<string, mixed>
     */
    public function forCourseElement(
        string $path,
        string $title,
        string $description,
        array $breadcrumbs,
        PublishedProgrammeDto $dto,
        array $item,
        array $publicationMeta,
        bool $isSae = false,
    ): array {
        $baseUrl = rtrim($this->publicBaseUrl, '/');
        $canonical = $baseUrl . '/' . ltrim($path, '/');
        $code = (string) ($item['code'] ?? '');
        $libelle = (string) ($item['libelle'] ?? '');
        $rawDesc = $item['description'] ?? ($item['objectifs'] ?? null);
        $courseDesc = $this->contentRenderer->plainExcerpt(is_string($rawDesc) ? $rawDesc : null, 280);
        if ($courseDesc === '') {
            $courseDesc = $description;
        }

        $course = [
            '@type' => 'Course',
            '@id' => $canonical . '#course',
            'courseCode' => $code,
            'name' => trim($code . ' — ' . $libelle),
            'description' => $courseDesc,
            'url' => $canonical,
            'inLanguage' => 'fr',
            'educationalLevel' => sprintf(
                'B.U.T. %s — Programme national %d (%s)',
                (string) ($dto->specialite['sigle'] ?? ''),
                (int) ($dto->specialite['version_annee'] ?? 2021),
                $isSae ? 'SAÉ' : 'Ressource'
            ),
            'provider' => $this->buildProviderOrganization(),
        ];

        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                $this->buildWebPage($canonical, $title, $description, is_string($publicationMeta['generated_at'] ?? null) ? $publicationMeta['generated_at'] : null),
                $this->buildBreadcrumbList($breadcrumbs),
                $course,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function encodeJsonLd(array $payload): string
    {
        return json_encode(
            $payload,
            JSON_THROW_ON_ERROR
            | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG
            | JSON_HEX_AMP
            | JSON_HEX_APOS
            | JSON_HEX_QUOT
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildWebPage(string $canonical, string $title, string $description, ?string $dateModified = null): array
    {
        $page = [
            '@type' => 'WebPage',
            '@id' => $canonical,
            'url' => $canonical,
            'name' => $title,
            'description' => $description,
            'inLanguage' => 'fr',
            'isPartOf' => [
                '@type' => 'WebSite',
                'name' => 'Programmes nationaux du B.U.T. — ORéBUT',
                'url' => rtrim($this->publicBaseUrl, '/') . '/',
            ],
        ];

        if ($dateModified !== null) {
            $page['dateModified'] = $dateModified;
        }

        return $page;
    }

    /**
     * @param list<array{label: string, url: string}> $breadcrumbs
     *
     * @return array<string, mixed>
     */
    private function buildBreadcrumbList(array $breadcrumbs): array
    {
        $baseUrl = rtrim($this->publicBaseUrl, '/');
        $items = [];
        foreach ($breadcrumbs as $index => $crumb) {
            $url = str_starts_with($crumb['url'], 'http')
                ? $crumb['url']
                : $baseUrl . '/' . ltrim($crumb['url'], '/');
            $items[] = [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $crumb['label'],
                'item' => $url,
            ];
        }

        return [
            '@type' => 'BreadcrumbList',
            'itemListElement' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildProviderOrganization(): array
    {
        return [
            '@type' => 'EducationalOrganization',
            'name' => "Ministère chargé de l'Enseignement supérieur — Réseau des IUT",
            'url' => 'https://www.iut.fr',
        ];
    }
}
