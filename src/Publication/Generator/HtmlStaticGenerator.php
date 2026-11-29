<?php

declare(strict_types=1);

namespace App\Publication\Generator;

use App\Entity\Publication\ProgrammePublication;
use App\Publication\Dto\PublishedProgrammeDto;
use App\Publication\Enum\PublicationStatus;
use App\Publication\Normalizer\SnapshotHydrator;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Service\SafeContentRenderer;
use App\Publication\Service\TransitionPolicyResolver;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;

/**
 * Génère le site HTML5 statique, accessible (RGAA/AA), sans JavaScript requis,
 * avec maillage interne complet, données structurées JSON-LD et redirections d'alias.
 */
final class HtmlStaticGenerator
{
    private readonly Filesystem $filesystem;

    public function __construct(
        private readonly Environment $twig,
        private readonly SnapshotHydrator $snapshotHydrator,
        private readonly SpecialiteSlugResolver $slugResolver,
        private readonly TransitionPolicyResolver $transitionPolicyResolver,
        private readonly SafeContentRenderer $contentRenderer,
        private readonly SeoMetadataGenerator $seoGenerator,
        private readonly SitemapXmlGenerator $sitemapGenerator,
        private readonly RobotsTxtGenerator $robotsGenerator,
        #[Autowire('%publication.public_base_url%')]
        private readonly string $publicBaseUrl,
        #[Autowire('%publication.schema_dir%')]
        private readonly string $schemaDir,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * Génère l'arborescence HTML complète du référentiel public statique.
     *
     * @param list<ProgrammePublication>                  $activePublications
     * @param array<string, list<ProgrammePublication>>   $revisionsByVersionKey Clé "{departementId}:{annee}"
     * @param list<ProgrammePublication>                  $withdrawnOnlyPublications Publications retirées sans révision active
     *
     * @return array{
     *     html_files_count: int,
     *     sitemap_entries: list<array{path: string, lastmod?: string, changefreq?: string, priority?: string}>,
     *     alias_redirects: array<string, string>
     * }
     */
    public function generateFullSite(
        array $activePublications,
        string $siteDir,
        array $revisionsByVersionKey = [],
        array $withdrawnOnlyPublications = [],
        string $urlPrefix = '',
        bool $generateGlobalFiles = true,
        ?bool $hasLlmsTxt = null,
    ): array {
        $root = rtrim($siteDir, '/');
        $this->filesystem->mkdir($root);
        $this->copyAssetsAndSchemas($root);

        $llmsAvailable = $hasLlmsTxt ?? is_file($root . '/llms.txt');
        $sitemapEntries = [];
        $aliasRedirects = [];
        $htmlCount = 0;

        // Regroupement des spécialités par primarySlug
        $specialtiesMap = [];
        $latestVersionByPrimarySlug = [];

        foreach ($activePublications as $pub) {
            $dept = $pub->getDepartement();
            $primarySlug = $this->slugResolver->resolvePrimarySlug($dept);
            $versionAnnee = $pub->getVersionAnnee();
            $versionSlug = $pub->getSpecialiteSlug();

            if (!isset($specialtiesMap[$primarySlug])) {
                $specialtiesMap[$primarySlug] = [
                    'primary_slug' => $primarySlug,
                    'sigle' => $this->slugResolver->resolveVersionSigle($dept, 2027),
                    'libelle' => (string) $dept->getLibelle(),
                    'aliases' => $this->slugResolver->getAliases($dept),
                    'departement' => $dept,
                    'versions' => [],
                    'latest_version' => null,
                ];
            }

            $versionDir = $root . '/' . $versionSlug . '/' . $versionAnnee;
            $versionInfo = [
                'publication' => $pub,
                'slug' => $versionSlug,
                'version_annee' => $versionAnnee,
                'sigle' => $this->slugResolver->resolveVersionSigle($dept, $versionAnnee),
                'revision' => $pub->getRevision(),
                'premiere_rentree' => $pub->getFirstAcademicYear(),
                'derniere_rentree' => $pub->getLastAcademicYear(),
                'regulatory_reference' => $pub->getRegulatoryReference(),
                'has_markdown' => is_file($versionDir . '/programme.md'),
                'is_latest' => false,
            ];

            $specialtiesMap[$primarySlug]['versions'][] = $versionInfo;
            if (($latestVersionByPrimarySlug[$primarySlug]['annee'] ?? 0) < $versionAnnee) {
                $latestVersionByPrimarySlug[$primarySlug] = [
                    'annee' => $versionAnnee,
                    'slug' => $versionSlug,
                ];
            }
        }

        // Tri des spécialités et marquage de la version la plus récente
        uasort($specialtiesMap, static fn (array $a, array $b): int => strcmp($a['sigle'], $b['sigle']));
        foreach ($specialtiesMap as $pSlug => &$specData) {
            usort($specData['versions'], static fn (array $a, array $b): int => $b['version_annee'] <=> $a['version_annee']);
            $latestAnnee = $latestVersionByPrimarySlug[$pSlug]['annee'] ?? null;
            foreach ($specData['versions'] as &$ver) {
                if ($ver['version_annee'] === $latestAnnee) {
                    $ver['is_latest'] = true;
                    $specData['latest_version'] = $ver;
                }
            }
            unset($ver);
        }
        unset($specData);

        $specialtiesList = array_values($specialtiesMap);
        $transitionMatrix = array_map(
            static fn (array $row): array => [
                'rentree' => $row['academic_year'],
                'but1' => $row['but1'],
                'but2' => $row['but2'],
                'but3' => $row['but3'],
            ],
            $this->transitionPolicyResolver->getMatrix()
        );

        // 1. Page d'accueil /index.html
        $homeTitle = 'Accueil';
        $homeDesc = 'Référentiel public ouvert et versionné des programmes nationaux du Bachelor Universitaire de Technologie (B.U.T.).';
        $homeCrumbs = [['label' => 'Accueil', 'url' => '/']];
        $this->dumpHtml($root . '/index.html', $this->twig->render('publication_static/home.html.twig', [
            'page_title' => $homeTitle,
            'page_description' => $homeDesc,
            'canonical_url' => $this->canonical('/'),
            'url_prefix' => $urlPrefix,
            'active_nav' => 'home',
            'breadcrumbs' => [],
            'has_llms_txt' => $llmsAvailable,
            'specialites' => $specialtiesList,
            'programmes_count' => count($activePublications),
            'transition_matrix' => $transitionMatrix,
            'json_ld' => $this->seoGenerator->encodeJsonLd(
                $this->seoGenerator->forHubPage('/', $homeTitle, $homeDesc, $homeCrumbs, true)
            ),
        ]));
        ++$htmlCount;
        $sitemapEntries[] = ['path' => '/', 'changefreq' => 'weekly', 'priority' => '1.0'];

        // 2. Catalogue /specialites/index.html
        $specTitle = 'Spécialités du B.U.T.';
        $specDesc = 'Liste complète des spécialités et versions publiées des programmes nationaux du B.U.T.';
        $specCrumbs = [
            ['label' => 'Accueil', 'url' => '/'],
            ['label' => 'Spécialités', 'url' => '/specialites/'],
        ];
        $this->dumpHtml($root . '/specialites/index.html', $this->twig->render('publication_static/specialites.html.twig', [
            'page_title' => $specTitle,
            'page_description' => $specDesc,
            'canonical_url' => $this->canonical('/specialites/'),
            'url_prefix' => $urlPrefix,
            'active_nav' => 'specialites',
            'breadcrumbs' => $specCrumbs,
            'has_llms_txt' => $llmsAvailable,
            'specialites' => $specialtiesList,
            'json_ld' => $this->seoGenerator->encodeJsonLd(
                $this->seoGenerator->forHubPage('/specialites/', $specTitle, $specDesc, $specCrumbs, true)
            ),
        ]));
        ++$htmlCount;
        $sitemapEntries[] = ['path' => '/specialites/', 'changefreq' => 'weekly', 'priority' => '0.9'];

        // 3. Documentation /documentation/index.html
        $docTitle = 'Documentation du référentiel';
        $docDesc = 'Documentation technique, formats ouverts, identifiants URN et gestion de la transition 2021–2027.';
        $docCrumbs = [
            ['label' => 'Accueil', 'url' => '/'],
            ['label' => 'Documentation', 'url' => '/documentation/'],
        ];
        $this->dumpHtml($root . '/documentation/index.html', $this->twig->render('publication_static/documentation.html.twig', [
            'page_title' => $docTitle,
            'page_description' => $docDesc,
            'canonical_url' => $this->canonical('/documentation/'),
            'url_prefix' => $urlPrefix,
            'active_nav' => 'documentation',
            'breadcrumbs' => $docCrumbs,
            'has_llms_txt' => $llmsAvailable,
            'json_ld' => $this->seoGenerator->encodeJsonLd(
                $this->seoGenerator->forHubPage('/documentation/', $docTitle, $docDesc, $docCrumbs)
            ),
        ]));
        ++$htmlCount;
        $sitemapEntries[] = ['path' => '/documentation/', 'changefreq' => 'monthly', 'priority' => '0.7'];

        // 4. Schémas JSON /schemas/index.html
        $schemasTitle = 'Schémas JSON Schema';
        $schemasDesc = 'Schémas JSON Schema Draft-07 utilisés pour valider les exports ouverts du référentiel ORéBUT.';
        $schemasCrumbs = [
            ['label' => 'Accueil', 'url' => '/'],
            ['label' => 'Schémas JSON', 'url' => '/schemas/'],
        ];
        $schemasMeta = [
            [
                'filename' => 'programme.schema.json',
                'version' => PublishedProgrammeDto::SCHEMA_VERSION,
                'description' => 'Schéma complet d\'une version de programme national (compétences, parcours, semestres, ressources, SAÉ).',
            ],
            [
                'filename' => 'catalogue.schema.json',
                'version' => PublishedProgrammeDto::SCHEMA_VERSION,
                'description' => 'Schéma de l\'index global des spécialités et versions disponibles (/catalogue.json).',
            ],
            [
                'filename' => 'manifest.schema.json',
                'version' => PublishedProgrammeDto::SCHEMA_VERSION,
                'description' => 'Schéma du manifeste d\'intégrité SHA-256 et de traçabilité d\'une révision (/slug/annee/manifest.json).',
            ],
        ];
        $this->dumpHtml($root . '/schemas/index.html', $this->twig->render('publication_static/schemas.html.twig', [
            'page_title' => $schemasTitle,
            'page_description' => $schemasDesc,
            'canonical_url' => $this->canonical('/schemas/'),
            'url_prefix' => $urlPrefix,
            'active_nav' => 'schemas',
            'breadcrumbs' => $schemasCrumbs,
            'has_llms_txt' => $llmsAvailable,
            'schemas' => $schemasMeta,
            'json_ld' => $this->seoGenerator->encodeJsonLd(
                $this->seoGenerator->forHubPage('/schemas/', $schemasTitle, $schemasDesc, $schemasCrumbs)
            ),
        ]));
        ++$htmlCount;
        $sitemapEntries[] = ['path' => '/schemas/', 'changefreq' => 'monthly', 'priority' => '0.6'];

        // 5. Pages spécialités + alias de spécialités
        foreach ($specialtiesList as $spec) {
            $pSlug = $spec['primary_slug'];
            $hubPath = '/' . $pSlug . '/';
            $hubTitle = sprintf('B.U.T. %s — %s', $spec['sigle'], $spec['libelle']);
            $hubDesc = sprintf('Programmes nationaux du B.U.T. %s (%s) et versions disponibles.', $spec['libelle'], $spec['sigle']);
            $hubCrumbs = [
                ['label' => 'Accueil', 'url' => '/'],
                ['label' => 'Spécialités', 'url' => '/specialites/'],
                ['label' => $spec['sigle'], 'url' => $hubPath],
            ];

            $this->dumpHtml($root . '/' . $pSlug . '/index.html', $this->twig->render('publication_static/specialite_hub.html.twig', [
                'page_title' => $hubTitle,
                'page_description' => $hubDesc,
                'canonical_url' => $this->canonical($hubPath),
                'url_prefix' => $urlPrefix,
                'active_nav' => 'specialites',
                'breadcrumbs' => $hubCrumbs,
                'has_llms_txt' => $llmsAvailable,
                'specialite' => $spec,
                'json_ld' => $this->seoGenerator->encodeJsonLd(
                    $this->seoGenerator->forHubPage($hubPath, $hubTitle, $hubDesc, $hubCrumbs)
                ),
            ]));
            ++$htmlCount;
            $sitemapEntries[] = ['path' => $hubPath, 'changefreq' => 'monthly', 'priority' => '0.85'];

            foreach ($spec['aliases'] as $aliasSlug) {
                if ($aliasSlug === $pSlug) {
                    continue;
                }
                $aliasPath = '/' . $aliasSlug . '/';
                $aliasRedirects[$aliasPath] = $hubPath;
                $this->writeRedirectPage(
                    filePath: $root . '/' . $aliasSlug . '/index.html',
                    targetRelativeUrl: $hubPath,
                    title: sprintf('Redirection — B.U.T. %s', $spec['sigle']),
                    message: sprintf('Le slug « %s » correspond à la spécialité %s.', $aliasSlug, $hubTitle),
                    urlPrefix: $urlPrefix
                );
                ++$htmlCount;
            }
        }

        // 6. Pages détaillées par version active + alias par version + révisions archivées
        foreach ($activePublications as $pub) {
            $dept = $pub->getDepartement();
            $primarySlug = $this->slugResolver->resolvePrimarySlug($dept);
            $latestInfo = $latestVersionByPrimarySlug[$primarySlug] ?? ['annee' => $pub->getVersionAnnee(), 'slug' => $pub->getSpecialiteSlug()];
            $isLatest = $pub->getVersionAnnee() === $latestInfo['annee'];

            $versionKey = (int) $dept->getId() . ':' . $pub->getVersionAnnee();
            $revs = $revisionsByVersionKey[$versionKey] ?? [];

            $res = $this->generateProgrammeHtmlPages(
                publication: $pub,
                siteDir: $root,
                options: [
                    'url_prefix' => $urlPrefix,
                    'has_llms_txt' => $llmsAvailable,
                    'is_preview' => false,
                    'is_latest_for_specialite' => $isLatest,
                    'latest_version_annee' => $latestInfo['annee'],
                    'latest_version_url' => $latestInfo['slug'] . '/' . $latestInfo['annee'] . '/',
                    'previous_revisions' => $revs,
                ]
            );
            $htmlCount += $res['html_files_count'];
            $sitemapEntries = [...$sitemapEntries, ...$res['sitemap_entries']];

            // Alias de version (ex: /mlt/2021/ -> /glt/2021/ et /glt/2027/ -> /mlt/2027/)
            $canonicalVersionPath = sprintf('/%s/%d/', $pub->getSpecialiteSlug(), $pub->getVersionAnnee());
            foreach ($this->slugResolver->getAliases($dept, $pub->getVersionAnnee()) as $aliasSlug) {
                if ($aliasSlug === $pub->getSpecialiteSlug()) {
                    continue;
                }
                $aliasVersionPath = sprintf('/%s/%d/', $aliasSlug, $pub->getVersionAnnee());
                $aliasRedirects[$aliasVersionPath] = $canonicalVersionPath;
                $this->writeRedirectPage(
                    filePath: $root . '/' . $aliasSlug . '/' . $pub->getVersionAnnee() . '/index.html',
                    targetRelativeUrl: $canonicalVersionPath,
                    title: sprintf('Redirection — %s PN %d', $this->slugResolver->resolveVersionSigle($dept, $pub->getVersionAnnee()), $pub->getVersionAnnee()),
                    message: sprintf('La version %d de cette spécialité est accessible à l\'adresse canonique ci-dessous.', $pub->getVersionAnnee()),
                    urlPrefix: $urlPrefix
                );
                ++$htmlCount;
            }
        }

        // 7. Notices de retrait (pour les versions retirées sans autre révision active)
        foreach ($withdrawnOnlyPublications as $withdrawn) {
            $dept = $withdrawn->getDepartement();
            $primarySlug = $this->slugResolver->resolvePrimarySlug($dept);
            $versionSlug = $withdrawn->getSpecialiteSlug();
            $versionAnnee = $withdrawn->getVersionAnnee();
            $sigle = $this->slugResolver->resolveVersionSigle($dept, $versionAnnee);
            $pagePath = sprintf('/%s/%d/', $versionSlug, $versionAnnee);

            $this->dumpHtml($root . '/' . $versionSlug . '/' . $versionAnnee . '/index.html', $this->twig->render('publication_static/programme_withdrawn.html.twig', [
                'page_title' => sprintf('Publication retirée — %s %d', $sigle, $versionAnnee),
                'page_description' => sprintf('Notice de retrait de la publication %s %d.', $sigle, $versionAnnee),
                'canonical_url' => $this->canonical($pagePath),
                'robots_meta' => 'noindex, nofollow',
                'url_prefix' => $urlPrefix,
                'active_nav' => 'specialites',
                'breadcrumbs' => [
                    ['label' => 'Accueil', 'url' => '/'],
                    ['label' => 'Spécialités', 'url' => '/specialites/'],
                    ['label' => $sigle . ' ' . $versionAnnee, 'url' => $pagePath],
                ],
                'has_llms_txt' => $llmsAvailable,
                'specialite_sigle' => $sigle,
                'version_annee' => $versionAnnee,
                'revision' => $withdrawn->getRevision(),
                'withdrawn_at' => $withdrawn->getWithdrawnAt()?->format('d/m/Y H:i'),
                'withdrawal_reason' => $withdrawn->getWithdrawalReason(),
                'primary_slug' => isset($specialtiesMap[$primarySlug]) ? $primarySlug : 'specialites',
            ]));
            ++$htmlCount;
        }

        if ($generateGlobalFiles) {
            $this->sitemapGenerator->write($root, $sitemapEntries);
            $this->robotsGenerator->write($root);
        }

        return [
            'html_files_count' => $htmlCount,
            'sitemap_entries' => $sitemapEntries,
            'alias_redirects' => $aliasRedirects,
        ];
    }

    /**
     * Génère toutes les pages HTML d'une publication à partir de son snapshot immuable.
     *
     * @param array<string, mixed> $options
     *
     * @return array{
     *     html_files_count: int,
     *     sitemap_entries: list<array{path: string, lastmod?: string, changefreq?: string, priority?: string}>
     * }
     */
    public function generateProgrammeHtmlPages(
        ProgrammePublication $publication,
        string $siteDir,
        array $options = [],
    ): array {
        $root = rtrim($siteDir, '/');
        $urlPrefix = (string) ($options['url_prefix'] ?? '');
        $hasLlmsTxt = (bool) ($options['has_llms_txt'] ?? is_file($root . '/llms.txt'));
        $isPreview = (bool) ($options['is_preview'] ?? false);
        $isLatest = (bool) ($options['is_latest_for_specialite'] ?? true);
        $latestAnnee = (int) ($options['latest_version_annee'] ?? $publication->getVersionAnnee());
        $latestUrl = (string) ($options['latest_version_url'] ?? ($publication->getSpecialiteSlug() . '/' . $publication->getVersionAnnee() . '/'));
        /** @var list<ProgrammePublication> $previousRevisions */
        $previousRevisions = is_array($options['previous_revisions'] ?? null) ? $options['previous_revisions'] : [];

        $this->copyAssetsAndSchemas($root);

        $dto = $this->snapshotHydrator->hydrate($publication->getSnapshot());
        $meta = $this->snapshotHydrator->buildPublicationMetadata($publication);
        $meta['snapshot_sha256'] = $publication->getSnapshotSha256();
        $meta['is_preview'] = $isPreview;
        $meta['is_latest_for_specialite'] = $isLatest;
        $meta['latest_version_annee'] = $latestAnnee;
        $meta['latest_version_url'] = $latestUrl;
        $meta['pdf_avertissement'] = match ($publication->getPdfOfficialStatus()->value) {
            'generated_informative' => 'PDF généré depuis ORéBUT à titre informatif ; seul le texte publié au BOESR/Journal officiel fait foi.',
            'regulatory_validated' => 'PDF validé comme conforme au programme national officiel.',
            default => null,
        };

        $slug = (string) ($dto->specialite['slug'] ?? $publication->getSpecialiteSlug());
        $primarySlug = (string) ($dto->specialite['primary_slug'] ?? $this->slugResolver->resolvePrimarySlug($publication->getDepartement()));
        $annee = (int) ($dto->specialite['version_annee'] ?? $publication->getVersionAnnee());
        $sigle = (string) ($dto->specialite['sigle'] ?? '');
        $libelle = (string) ($dto->specialite['libelle'] ?? '');

        $versionBasePath = '/' . $slug . '/' . $annee;
        $versionDir = $root . $versionBasePath;
        $this->filesystem->mkdir($versionDir);

        $lastMod = ($publication->getPublishedAt() ?? $publication->getGeneratedAt())->format('Y-m-d');
        $robotsMeta = $isPreview ? 'noindex, nofollow' : null;
        $priorityVersion = $isLatest ? '0.9' : '0.5';
        $priorityChild = $isLatest ? '0.7' : '0.4';

        // Détection des fichiers téléchargeables réellement présents dans le répertoire de version
        $zipName = sprintf('programme-%s-%d.zip', $slug, $annee);
        $availableFiles = [
            'programme.json' => is_file($versionDir . '/programme.json'),
            'manifest.json' => is_file($versionDir . '/manifest.json'),
            'competences.json' => is_file($versionDir . '/competences.json'),
            'parcours.json' => is_file($versionDir . '/parcours.json'),
            'structure.json' => is_file($versionDir . '/structure.json'),
            'ressources.json' => is_file($versionDir . '/ressources.json'),
            'saes.json' => is_file($versionDir . '/saes.json'),
            'programme.md' => is_file($versionDir . '/programme.md'),
            'programme.pdf' => is_file($versionDir . '/programme.pdf'),
            'archive_zip' => is_file($versionDir . '/' . $zipName) ? $zipName : false,
        ];

        // Index rapides pour le maillage interne
        $parcoursById = [];
        $parcoursListAugmented = [];
        foreach ($dto->parcours as $p) {
            $parcoursById[(string) $p['id']] = $p;
            $p['presentation_excerpt'] = $this->contentRenderer->plainExcerpt(is_string($p['presentation'] ?? null) ? $p['presentation'] : null, 180);
            $parcoursListAugmented[] = $p;
        }

        $competenceById = [];
        $niveauById = [];
        $acById = [];
        $competencesAugmented = [];
        foreach ($dto->competences as $comp) {
            $niveauxAugmented = [];
            foreach ($comp['niveaux'] ?? [] as $niv) {
                $nivParcoursIds = [];
                $acsAugmented = [];
                foreach ($niv['apprentissages_critiques'] ?? [] as $ac) {
                    $ac['slug'] = strtolower(trim((string) preg_replace('/[^a-z0-9\-_]+/i', '-', (string) ($ac['code'] ?? 'ac')), '-'));
                    foreach ($ac['parcours_ids'] ?? [] as $pId) {
                        if (!in_array($pId, $nivParcoursIds, true)) {
                            $nivParcoursIds[] = $pId;
                        }
                    }
                    $acById[(string) $ac['id']] = $ac;
                    $acsAugmented[] = $ac;
                }
                $niv['parcours_ids'] = $nivParcoursIds;
                $niv['apprentissages_critiques'] = $acsAugmented;
                $niveauxAugmented[] = $niv;

                $niveauById[(string) $niv['id']] = [
                    'id' => $niv['id'],
                    'ordre' => $niv['ordre'] ?? 1,
                    'libelle' => $niv['libelle'] ?? '',
                    'competence_slug' => $comp['slug'] ?? '',
                    'competence_numero' => $comp['numero'] ?? 1,
                    'competence_nom_court' => $comp['nom_court'] ?? '',
                ];
            }
            $comp['niveaux'] = $niveauxAugmented;
            $competencesAugmented[] = $comp;
            $competenceById[(string) $comp['id']] = $comp;
        }

        $dtoAugmented = new PublishedProgrammeDto(
            schemaVersion: $dto->schemaVersion,
            id: $dto->id,
            specialite: $dto->specialite,
            parcours: $parcoursListAugmented,
            competences: $competencesAugmented,
            annees: $dto->annees,
            semestres: $dto->semestres,
            ressources: $dto->ressources,
            saes: $dto->saes,
        );

        $semestreById = [];
        foreach ($dto->semestres as $sem) {
            $semestreById[(string) $sem['id']] = $sem;
        }
        $ressourceById = [];
        foreach ($dto->ressources as $res) {
            $ressourceById[(string) $res['id']] = $res;
        }
        $saeById = [];
        foreach ($dto->saes as $sae) {
            $saeById[(string) $sae['id']] = $sae;
        }

        $prevRevSummaries = [];
        foreach ($previousRevisions as $prev) {
            if ($prev->getRevision() < $publication->getRevision()) {
                $prevRevSummaries[] = [
                    'revision' => $prev->getRevision(),
                    'statut' => $prev->getStatus()->value,
                    'generated_at' => $prev->getGeneratedAt()->format(\DateTimeInterface::ATOM),
                    'snapshot_sha256' => $prev->getSnapshotSha256(),
                ];
            }
        }

        $specHubUrl = is_file($root . '/' . $primarySlug . '/index.html') ? '/' . $primarySlug . '/' : '/specialites/';
        $baseCrumbs = [
            ['label' => 'Accueil', 'url' => '/'],
            ['label' => 'Spécialités', 'url' => '/specialites/'],
            ['label' => $sigle, 'url' => $specHubUrl],
            ['label' => 'PN ' . $annee, 'url' => $versionBasePath . '/'],
        ];

        $htmlCount = 0;
        $sitemapEntries = [];

        // 1. Vue d'ensemble /{slug}/{annee}/index.html
        $overviewTitle = sprintf('B.U.T. %s — Programme national %d', $sigle, $annee);
        $overviewDesc = $this->contentRenderer->plainExcerpt(
            is_string($dto->specialite['presentation'] ?? null) ? $dto->specialite['presentation'] : null,
            160
        );
        if ($overviewDesc === '') {
            $overviewDesc = sprintf('Programme national %d du B.U.T. %s (%s) : compétences, parcours, semestres, ressources et SAÉ.', $annee, $libelle, $sigle);
        }

        $alternance = is_array($dto->specialite['caracteristiques_diplome']['alternance_heures_entreprise'] ?? null)
            ? $dto->specialite['caracteristiques_diplome']['alternance_heures_entreprise']
            : [];
        $anneesStats = [];
        foreach ($dto->annees as $anneeItem) {
            $heuresRessSae = 0.0;
            $heuresProj = 0.0;
            $semIds = is_array($anneeItem['semestres_ids'] ?? null) ? $anneeItem['semestres_ids'] : [];
            foreach ($semIds as $semId) {
                $semData = $semestreById[(string) $semId] ?? null;
                if ($semData !== null) {
                    $vols = is_array($semData['volumes_horaires_structure'] ?? null) ? $semData['volumes_horaires_structure'] : $semData;
                    $heuresRessSae += (float) ($vols['nb_heures_ressource_sae'] ?? 0);
                    $heuresProj += (float) ($vols['nb_heures_projet'] ?? 0);
                }
            }
            $ordre = (int) ($anneeItem['ordre'] ?? 1);
            $anneesStats[] = [
                'libelle' => $anneeItem['libelle'] ?? ('BUT' . $ordre),
                'libelle_long' => $anneeItem['libelle_long'] ?? null,
                'semestres_count' => count($semIds),
                'heures_totales' => $heuresRessSae,
                'heures_projet' => $heuresProj,
                'heures_alternance' => (float) ($alternance['but' . $ordre] ?? 0),
            ];
        }

        $this->dumpHtml($versionDir . '/index.html', $this->twig->render('publication_static/programme_overview.html.twig', [
            'page_title' => $overviewTitle,
            'page_description' => $overviewDesc,
            'canonical_url' => $this->canonical($versionBasePath . '/'),
            'robots_meta' => $robotsMeta,
            'url_prefix' => $urlPrefix,
            'active_nav' => 'specialites',
            'breadcrumbs' => $baseCrumbs,
            'has_llms_txt' => $hasLlmsTxt,
            'dto' => $dtoAugmented,
            'meta' => $meta,
            'annees_stats' => $anneesStats,
            'available_files' => $availableFiles,
            'presentation_html' => $this->contentRenderer->render(is_string($dto->specialite['presentation'] ?? null) ? $dto->specialite['presentation'] : null),
            'debouches_html' => $this->contentRenderer->render(is_string($dto->specialite['debouches'] ?? null) ? $dto->specialite['debouches'] : null),
            'previous_revisions' => $prevRevSummaries,
            'json_ld' => $this->seoGenerator->encodeJsonLd(
                $this->seoGenerator->forProgrammeOverview($versionBasePath . '/', $overviewTitle, $overviewDesc, $baseCrumbs, $dto, $meta)
            ),
        ]));
        ++$htmlCount;
        $sitemapEntries[] = ['path' => $versionBasePath . '/', 'lastmod' => $lastMod, 'changefreq' => 'monthly', 'priority' => $priorityVersion];

        // 2. Compétences /{slug}/{annee}/competences/index.html
        $compPath = $versionBasePath . '/competences/';
        $compTitle = sprintf('Compétences — B.U.T. %s (PN %d)', $sigle, $annee);
        $compDesc = sprintf('Référentiel de %d compétences, niveaux et apprentissages critiques du B.U.T. %s (%d).', count($dto->competences), $sigle, $annee);
        $compCrumbs = [...$baseCrumbs, ['label' => 'Compétences', 'url' => $compPath]];
        $this->dumpHtml($versionDir . '/competences/index.html', $this->twig->render('publication_static/programme_competences.html.twig', [
            'page_title' => $compTitle,
            'page_description' => $compDesc,
            'canonical_url' => $this->canonical($compPath),
            'robots_meta' => $robotsMeta,
            'url_prefix' => $urlPrefix,
            'active_nav' => 'specialites',
            'breadcrumbs' => $compCrumbs,
            'has_llms_txt' => $hasLlmsTxt,
            'dto' => $dtoAugmented,
            'meta' => $meta,
            'parcours_by_id' => $parcoursById,
            'json_ld' => $this->seoGenerator->encodeJsonLd(
                $this->seoGenerator->forCompetencesPage($compPath, $compTitle, $compDesc, $compCrumbs, $dto, $meta)
            ),
        ]));
        ++$htmlCount;
        $sitemapEntries[] = ['path' => $compPath, 'lastmod' => $lastMod, 'changefreq' => 'monthly', 'priority' => $priorityChild];

        // 3. Parcours (liste + fiches individuelles)
        $parcoursListPath = $versionBasePath . '/parcours/';
        $parcoursListTitle = sprintf('Parcours — B.U.T. %s (PN %d)', $sigle, $annee);
        $parcoursListDesc = sprintf('Liste des %d parcours du programme national %d du B.U.T. %s.', count($dto->parcours), $annee, $sigle);
        $parcoursListCrumbs = [...$baseCrumbs, ['label' => 'Parcours', 'url' => $parcoursListPath]];
        $this->dumpHtml($versionDir . '/parcours/index.html', $this->twig->render('publication_static/programme_parcours_list.html.twig', [
            'page_title' => $parcoursListTitle,
            'page_description' => $parcoursListDesc,
            'canonical_url' => $this->canonical($parcoursListPath),
            'robots_meta' => $robotsMeta,
            'url_prefix' => $urlPrefix,
            'active_nav' => 'specialites',
            'breadcrumbs' => $parcoursListCrumbs,
            'has_llms_txt' => $hasLlmsTxt,
            'dto' => $dtoAugmented,
            'meta' => $meta,
            'json_ld' => $this->seoGenerator->encodeJsonLd(
                $this->seoGenerator->forHubPage($parcoursListPath, $parcoursListTitle, $parcoursListDesc, $parcoursListCrumbs)
            ),
        ]));
        ++$htmlCount;
        $sitemapEntries[] = ['path' => $parcoursListPath, 'lastmod' => $lastMod, 'changefreq' => 'monthly', 'priority' => $priorityChild];

        foreach ($dtoAugmented->parcours as $parcours) {
            $pSlug = (string) $parcours['slug'];
            $pPath = $parcoursListPath . $pSlug . '.html';
            $pTitle = sprintf('Parcours %s — %s (%s %d)', $parcours['code'], $parcours['libelle'], $sigle, $annee);
            $pDesc = $parcours['presentation_excerpt'] !== ''
                ? $parcours['presentation_excerpt']
                : sprintf('Fiche détaillée du parcours %s (%s) du B.U.T. %s %d.', $parcours['code'], $parcours['libelle'], $sigle, $annee);
            $pCrumbs = [...$parcoursListCrumbs, ['label' => (string) $parcours['code'], 'url' => $pPath]];

            $this->dumpHtml($versionDir . '/parcours/' . $pSlug . '.html', $this->twig->render('publication_static/programme_parcours_detail.html.twig', [
                'page_title' => $pTitle,
                'page_description' => $pDesc,
                'canonical_url' => $this->canonical($pPath),
                'robots_meta' => $robotsMeta,
                'url_prefix' => $urlPrefix,
                'active_nav' => 'specialites',
                'breadcrumbs' => $pCrumbs,
                'has_llms_txt' => $hasLlmsTxt,
                'dto' => $dtoAugmented,
                'meta' => $meta,
                'parcours' => $parcours,
                'presentation_html' => $this->contentRenderer->render(is_string($parcours['presentation'] ?? null) ? $parcours['presentation'] : null),
                'modalites_html' => $this->contentRenderer->render(is_string($parcours['modalites_particulieres'] ?? null) ? $parcours['modalites_particulieres'] : null),
                'niveau_by_id' => $niveauById,
                'json_ld' => $this->seoGenerator->encodeJsonLd(
                    $this->seoGenerator->forHubPage($pPath, $pTitle, $pDesc, $pCrumbs)
                ),
            ]));
            ++$htmlCount;
            $sitemapEntries[] = ['path' => $pPath, 'lastmod' => $lastMod, 'changefreq' => 'monthly', 'priority' => $priorityChild];
        }

        // 4. Semestres (liste + fiches individuelles)
        $semListPath = $versionBasePath . '/semestres/';
        $semListTitle = sprintf('Semestres — B.U.T. %s (PN %d)', $sigle, $annee);
        $semListDesc = sprintf('Organisation en %d semestres, ECTS et volumes horaires du B.U.T. %s (%d).', count($dto->semestres), $sigle, $annee);
        $semListCrumbs = [...$baseCrumbs, ['label' => 'Semestres', 'url' => $semListPath]];
        $this->dumpHtml($versionDir . '/semestres/index.html', $this->twig->render('publication_static/programme_semestres_list.html.twig', [
            'page_title' => $semListTitle,
            'page_description' => $semListDesc,
            'canonical_url' => $this->canonical($semListPath),
            'robots_meta' => $robotsMeta,
            'url_prefix' => $urlPrefix,
            'active_nav' => 'specialites',
            'breadcrumbs' => $semListCrumbs,
            'has_llms_txt' => $hasLlmsTxt,
            'dto' => $dtoAugmented,
            'meta' => $meta,
            'parcours_by_id' => $parcoursById,
            'json_ld' => $this->seoGenerator->encodeJsonLd(
                $this->seoGenerator->forHubPage($semListPath, $semListTitle, $semListDesc, $semListCrumbs)
            ),
        ]));
        ++$htmlCount;
        $sitemapEntries[] = ['path' => $semListPath, 'lastmod' => $lastMod, 'changefreq' => 'monthly', 'priority' => $priorityChild];

        foreach ($dto->semestres as $sem) {
            $sSlug = (string) $sem['slug'];
            $sPath = $semListPath . $sSlug . '.html';
            $sTitle = sprintf('%s — B.U.T. %s (PN %d)', $sem['libelle'], $sigle, $annee);
            $sDesc = sprintf('Crédits ECTS, ressources et SAÉ du semestre %s du B.U.T. %s (%d).', $sem['libelle'], $sigle, $annee);
            $sCrumbs = [...$semListCrumbs, ['label' => (string) $sem['libelle'], 'url' => $sPath]];

            $semRessources = [];
            foreach ($sem['ressources_ids'] ?? [] as $rId) {
                if (isset($ressourceById[(string) $rId])) {
                    $semRessources[] = $ressourceById[(string) $rId];
                }
            }
            $semSaes = [];
            foreach ($sem['saes_ids'] ?? [] as $saeId) {
                if (isset($saeById[(string) $saeId])) {
                    $semSaes[] = $saeById[(string) $saeId];
                }
            }

            $this->dumpHtml($versionDir . '/semestres/' . $sSlug . '.html', $this->twig->render('publication_static/programme_semestre_detail.html.twig', [
                'page_title' => $sTitle,
                'page_description' => $sDesc,
                'canonical_url' => $this->canonical($sPath),
                'robots_meta' => $robotsMeta,
                'url_prefix' => $urlPrefix,
                'active_nav' => 'specialites',
                'breadcrumbs' => $sCrumbs,
                'has_llms_txt' => $hasLlmsTxt,
                'dto' => $dtoAugmented,
                'meta' => $meta,
                'semestre' => $sem,
                'sem_ressources' => $semRessources,
                'sem_saes' => $semSaes,
                'competence_by_id' => $competenceById,
                'parcours_by_id' => $parcoursById,
                'json_ld' => $this->seoGenerator->encodeJsonLd(
                    $this->seoGenerator->forHubPage($sPath, $sTitle, $sDesc, $sCrumbs)
                ),
            ]));
            ++$htmlCount;
            $sitemapEntries[] = ['path' => $sPath, 'lastmod' => $lastMod, 'changefreq' => 'monthly', 'priority' => $priorityChild];
        }

        // 5. Ressources (liste + fiches individuelles)
        $resListPath = $versionBasePath . '/ressources/';
        $resListTitle = sprintf('Ressources — B.U.T. %s (PN %d)', $sigle, $annee);
        $resListDesc = sprintf('%d ressources nationales du programme %d du B.U.T. %s.', count($dto->ressources), $annee, $sigle);
        $resListCrumbs = [...$baseCrumbs, ['label' => 'Ressources', 'url' => $resListPath]];
        $this->dumpHtml($versionDir . '/ressources/index.html', $this->twig->render('publication_static/programme_ressources_list.html.twig', [
            'page_title' => $resListTitle,
            'page_description' => $resListDesc,
            'canonical_url' => $this->canonical($resListPath),
            'robots_meta' => $robotsMeta,
            'url_prefix' => $urlPrefix,
            'active_nav' => 'specialites',
            'breadcrumbs' => $resListCrumbs,
            'has_llms_txt' => $hasLlmsTxt,
            'dto' => $dtoAugmented,
            'meta' => $meta,
            'semestre_by_id' => $semestreById,
            'json_ld' => $this->seoGenerator->encodeJsonLd(
                $this->seoGenerator->forHubPage($resListPath, $resListTitle, $resListDesc, $resListCrumbs)
            ),
        ]));
        ++$htmlCount;
        $sitemapEntries[] = ['path' => $resListPath, 'lastmod' => $lastMod, 'changefreq' => 'monthly', 'priority' => $priorityChild];

        foreach ($dto->ressources as $res) {
            $rSlug = (string) $res['slug'];
            $rPath = $resListPath . $rSlug . '.html';
            $rTitle = sprintf('%s — %s (%s %d)', $res['code'], $res['libelle'], $sigle, $annee);
            $rDesc = $this->contentRenderer->plainExcerpt(is_string($res['description'] ?? null) ? $res['description'] : null, 160);
            if ($rDesc === '') {
                $rDesc = sprintf('Ressource %s (%s) du B.U.T. %s %d.', $res['code'], $res['libelle'], $sigle, $annee);
            }
            $rCrumbs = [...$resListCrumbs, ['label' => (string) $res['code'], 'url' => $rPath]];

            $this->dumpHtml($versionDir . '/ressources/' . $rSlug . '.html', $this->twig->render('publication_static/programme_ressource_detail.html.twig', [
                'page_title' => $rTitle,
                'page_description' => $rDesc,
                'canonical_url' => $this->canonical($rPath),
                'robots_meta' => $robotsMeta,
                'url_prefix' => $urlPrefix,
                'active_nav' => 'specialites',
                'breadcrumbs' => $rCrumbs,
                'has_llms_txt' => $hasLlmsTxt,
                'dto' => $dtoAugmented,
                'meta' => $meta,
                'ressource' => $res,
                'semestre' => $semestreById[(string) ($res['semestre_id'] ?? '')] ?? null,
                'description_html' => $this->contentRenderer->render(is_string($res['description'] ?? null) ? $res['description'] : null),
                'competence_by_id' => $competenceById,
                'ac_by_id' => $acById,
                'ressource_by_id' => $ressourceById,
                'sae_by_id' => $saeById,
                'json_ld' => $this->seoGenerator->encodeJsonLd(
                    $this->seoGenerator->forCourseElement($rPath, $rTitle, $rDesc, $rCrumbs, $dto, $res, $meta, false)
                ),
            ]));
            ++$htmlCount;
            $sitemapEntries[] = ['path' => $rPath, 'lastmod' => $lastMod, 'changefreq' => 'monthly', 'priority' => $isLatest ? '0.6' : '0.3'];
        }

        // 6. SAÉ (liste + fiches individuelles)
        $saeListPath = $versionBasePath . '/sae/';
        $saeListTitle = sprintf('SAÉ — B.U.T. %s (PN %d)', $sigle, $annee);
        $saeListDesc = sprintf('%d Situations d\'Apprentissage et d\'Évaluation (SAÉ) du B.U.T. %s (%d).', count($dto->saes), $sigle, $annee);
        $saeListCrumbs = [...$baseCrumbs, ['label' => 'SAÉ', 'url' => $saeListPath]];
        $this->dumpHtml($versionDir . '/sae/index.html', $this->twig->render('publication_static/programme_saes_list.html.twig', [
            'page_title' => $saeListTitle,
            'page_description' => $saeListDesc,
            'canonical_url' => $this->canonical($saeListPath),
            'robots_meta' => $robotsMeta,
            'url_prefix' => $urlPrefix,
            'active_nav' => 'specialites',
            'breadcrumbs' => $saeListCrumbs,
            'has_llms_txt' => $hasLlmsTxt,
            'dto' => $dtoAugmented,
            'meta' => $meta,
            'semestre_by_id' => $semestreById,
            'json_ld' => $this->seoGenerator->encodeJsonLd(
                $this->seoGenerator->forHubPage($saeListPath, $saeListTitle, $saeListDesc, $saeListCrumbs)
            ),
        ]));
        ++$htmlCount;
        $sitemapEntries[] = ['path' => $saeListPath, 'lastmod' => $lastMod, 'changefreq' => 'monthly', 'priority' => $priorityChild];

        foreach ($dto->saes as $sae) {
            $sSlug = (string) $sae['slug'];
            $sPath = $saeListPath . $sSlug . '.html';
            $sTitle = sprintf('%s — %s (%s %d)', $sae['code'], $sae['libelle'], $sigle, $annee);
            $sDesc = $this->contentRenderer->plainExcerpt(
                is_string($sae['description'] ?? null) ? $sae['description'] : (is_string($sae['objectifs'] ?? null) ? $sae['objectifs'] : null),
                160
            );
            if ($sDesc === '') {
                $sDesc = sprintf('SAÉ %s (%s) du B.U.T. %s %d.', $sae['code'], $sae['libelle'], $sigle, $annee);
            }
            $sCrumbs = [...$saeListCrumbs, ['label' => (string) $sae['code'], 'url' => $sPath]];

            $this->dumpHtml($versionDir . '/sae/' . $sSlug . '.html', $this->twig->render('publication_static/programme_sae_detail.html.twig', [
                'page_title' => $sTitle,
                'page_description' => $sDesc,
                'canonical_url' => $this->canonical($sPath),
                'robots_meta' => $robotsMeta,
                'url_prefix' => $urlPrefix,
                'active_nav' => 'specialites',
                'breadcrumbs' => $sCrumbs,
                'has_llms_txt' => $hasLlmsTxt,
                'dto' => $dtoAugmented,
                'meta' => $meta,
                'sae' => $sae,
                'semestre' => $semestreById[(string) ($sae['semestre_id'] ?? '')] ?? null,
                'description_html' => $this->contentRenderer->render(is_string($sae['description'] ?? null) ? $sae['description'] : null),
                'objectifs_html' => $this->contentRenderer->render(is_string($sae['objectifs'] ?? null) ? $sae['objectifs'] : null),
                'exemples_html' => $this->contentRenderer->render(is_string($sae['exemples'] ?? null) ? $sae['exemples'] : null),
                'competence_by_id' => $competenceById,
                'ac_by_id' => $acById,
                'ressource_by_id' => $ressourceById,
                'json_ld' => $this->seoGenerator->encodeJsonLd(
                    $this->seoGenerator->forCourseElement($sPath, $sTitle, $sDesc, $sCrumbs, $dto, $sae, $meta, true)
                ),
            ]));
            ++$htmlCount;
            $sitemapEntries[] = ['path' => $sPath, 'lastmod' => $lastMod, 'changefreq' => 'monthly', 'priority' => $isLatest ? '0.6' : '0.3'];
        }

        // 7. Pages de révisions archivées /{slug}/{annee}/revisions/r{N}/index.html
        foreach ($prevRevSummaries as $prevSummary) {
            $revPath = sprintf('%s/revisions/r%d/', $versionBasePath, $prevSummary['revision']);
            $revTitle = sprintf('Révision r%d — B.U.T. %s (PN %d)', $prevSummary['revision'], $sigle, $annee);
            $revDesc = sprintf('Archive de la révision r%d du programme national %d (%s).', $prevSummary['revision'], $annee, $sigle);
            $revCrumbs = [...$baseCrumbs, ['label' => 'Révision r' . $prevSummary['revision'], 'url' => $revPath]];

            $this->dumpHtml($versionDir . '/revisions/r' . $prevSummary['revision'] . '/index.html', $this->twig->render('publication_static/programme_revision.html.twig', [
                'page_title' => $revTitle,
                'page_description' => $revDesc,
                'canonical_url' => $this->canonical($revPath),
                'robots_meta' => 'noindex, follow',
                'url_prefix' => $urlPrefix,
                'active_nav' => 'specialites',
                'breadcrumbs' => $revCrumbs,
                'has_llms_txt' => $hasLlmsTxt,
                'dto' => $dtoAugmented,
                'revision_pub' => $prevSummary,
            ]));
            ++$htmlCount;
        }

        return [
            'html_files_count' => $htmlCount,
            'sitemap_entries' => $sitemapEntries,
        ];
    }

    private function copyAssetsAndSchemas(string $root): void
    {
        $cssSource = $this->projectDir . '/assets/publication_static/publication.css';
        if (is_file($cssSource)) {
            $this->filesystem->copy($cssSource, $root . '/assets/publication.css', true);
        }

        foreach (['programme.schema.json', 'catalogue.schema.json', 'manifest.schema.json'] as $schemaFile) {
            $src = rtrim($this->schemaDir, '/') . '/' . $schemaFile;
            if (is_file($src)) {
                $this->filesystem->copy($src, $root . '/schemas/' . $schemaFile, true);
            }
        }
    }

    private function writeRedirectPage(
        string $filePath,
        string $targetRelativeUrl,
        string $title,
        string $message,
        string $urlPrefix,
    ): void {
        $this->dumpHtml($filePath, $this->twig->render('publication_static/redirect.html.twig', [
            'page_title' => $title,
            'page_description' => $message,
            'canonical_url' => $this->canonical($targetRelativeUrl),
            'target_relative_url' => $targetRelativeUrl,
            'message' => $message,
            'url_prefix' => $urlPrefix,
        ]));
    }

    private function dumpHtml(string $filePath, string $content): void
    {
        $this->filesystem->dumpFile($filePath, $content);
    }

    private function canonical(string $path): string
    {
        return rtrim($this->publicBaseUrl, '/') . '/' . ltrim($path, '/');
    }
}
