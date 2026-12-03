<?php

declare(strict_types=1);

namespace App\Publication\Generator;

use App\Entity\Departement;
use App\Entity\Publication\ProgrammePublication;
use App\Publication\Dto\PublishedProgrammeDto;
use App\Publication\Enum\PublicationFormat;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Normalizer\StableIdentifierFactory;
use App\Publication\Service\TransitionPolicyResolver;
use App\Publication\Validator\JsonSchemaValidator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Génère le catalogue global public `/catalogue.json` recensant toutes les spécialités et versions publiées.
 */
final class CatalogueJsonGenerator
{
    private readonly Filesystem $filesystem;

    public function __construct(
        private readonly SpecialiteSlugResolver $slugResolver,
        private readonly StableIdentifierFactory $identifierFactory,
        private readonly TransitionPolicyResolver $transitionPolicyResolver,
        private readonly JsonSchemaValidator $schemaValidator,
        #[Autowire('%publication.public_base_url%')]
        private readonly string $publicBaseUrl,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * @param list<ProgrammePublication> $activePublications
     */
    public function generate(array $activePublications, string $outputDir, ?\DateTimeImmutable $generatedAt = null): string
    {
        $json = $this->buildCatalogueJson($activePublications, $generatedAt);
        $this->schemaValidator->assertValidJsonString($json, 'catalogue.schema.json');

        $this->filesystem->mkdir($outputDir);
        $targetPath = rtrim($outputDir, '/') . '/catalogue.json';
        $this->filesystem->dumpFile($targetPath, $json);

        return hash('sha256', $json);
    }

    /**
     * @param list<ProgrammePublication> $activePublications
     */
    public function buildCatalogueJson(array $activePublications, ?\DateTimeImmutable $generatedAt = null): string
    {
        /** @var array<int, array{dept: Departement, publications: list<ProgrammePublication>}> $byDept */
        $byDept = [];
        foreach ($activePublications as $pub) {
            $dept = $pub->getDepartement();
            $deptId = $dept->getId() ?? spl_object_id($dept);
            if (!isset($byDept[$deptId])) {
                $byDept[$deptId] = ['dept' => $dept, 'publications' => []];
            }
            $byDept[$deptId]['publications'][] = $pub;
        }

        usort($byDept, static function (array $a, array $b): int {
            $annexeCmp = ($a['dept']->getNumeroAnnexe() ?? 999) <=> ($b['dept']->getNumeroAnnexe() ?? 999);

            return $annexeCmp !== 0 ? $annexeCmp : strcmp((string) $a['dept']->getSigle(), (string) $b['dept']->getSigle());
        });

        $specialites = [];
        foreach ($byDept as $entry) {
            $dept = $entry['dept'];
            $primarySlug = $this->slugResolver->resolvePrimarySlug($dept);
            $pubs = $entry['publications'];
            usort($pubs, static fn (ProgrammePublication $a, ProgrammePublication $b): int => $a->getVersionAnnee() <=> $b->getVersionAnnee());

            $has2027 = false;
            foreach ($pubs as $p) {
                if ($p->getVersionAnnee() >= 2027) {
                    $has2027 = true;
                    break;
                }
            }

            $versionsList = [];
            foreach ($pubs as $pub) {
                $annee = $pub->getVersionAnnee();
                $versionSlug = $pub->getSpecialiteSlug();
                $formats = $pub->getAvailableFormats();

                $lifecycle = 'active';
                if ($annee < 2027) {
                    $lifecycle = $has2027 ? 'archived_in_transition' : 'active';
                    if ($pub->getLastAcademicYear() !== null && (int) date('Y') > $pub->getLastAcademicYear()) {
                        $lifecycle = 'archived';
                    }
                }

                $basePath = sprintf('/%s/%d', $versionSlug, $annee);
                $urls = [
                    'manifest' => $basePath . '/manifest.json',
                    'programme_json' => $basePath . '/programme.json',
                    'programme_schemaorg' => in_array(PublicationFormat::SCHEMAORG->value, $formats, true) ? $basePath . '/programme.schemaorg.jsonld' : null,
                    'programme_markdown' => in_array(PublicationFormat::MARKDOWN->value, $formats, true) ? $basePath . '/programme.md' : null,
                    'programme_pdf' => ($pub->getPdfRelativePath() !== null && in_array(PublicationFormat::PDF->value, $formats, true))
                        ? $basePath . '/programme.pdf'
                        : null,
                    'archive_zip' => sprintf('%s/programme-%s-%d.zip', $basePath, $versionSlug, $annee),
                ];

                $versionsList[] = [
                    'id' => $this->identifierFactory->programmeUrn($versionSlug, $annee),
                    'version_annee' => $annee,
                    'slug' => $versionSlug,
                    'sigle' => $this->slugResolver->resolveVersionSigle($dept, $annee),
                    'aliases' => $this->slugResolver->getAliases($dept, $annee),
                    'libelle' => (string) ($pub->getVersion()->getLibelle() ?? 'PN ' . $annee),
                    'revision' => $pub->getRevision(),
                    'statut_cycle_vie' => $lifecycle,
                    'premiere_rentree' => $pub->getFirstAcademicYear(),
                    'derniere_rentree' => $pub->getLastAcademicYear(),
                    'published_at' => $pub->getPublishedAt()?->format(\DateTimeInterface::ATOM),
                    'formats' => $formats,
                    'urls' => $urls,
                ];
            }

            $specialites[] = [
                'id' => $this->identifierFactory->specialiteUrn($primarySlug),
                'slug' => $primarySlug,
                'aliases' => $this->slugResolver->getAliases($dept),
                'sigle' => (string) $dept->getSigle(),
                'libelle' => (string) $dept->getLibelle(),
                'numero_annexe' => (int) ($dept->getNumeroAnnexe() ?? 0),
                'type_departement' => (string) $dept->getTypeDepartement(),
                'type_structure' => (string) $dept->getTypeStructure(),
                'versions' => $versionsList,
            ];
        }

        $payload = [
            '$schema' => rtrim($this->publicBaseUrl, '/') . '/schemas/catalogue.schema.json',
            'schema_version' => PublishedProgrammeDto::SCHEMA_VERSION,
            'generated_at' => ($generatedAt ?? new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'publisher' => [
                'name' => 'ORéBUT — Assemblée des Directeurs d\'IUT / Ministère chargé de l\'Enseignement supérieur',
                'source_application' => 'ORéBUT',
                'public_base_url' => rtrim($this->publicBaseUrl, '/'),
            ],
            'urls' => [
                'catalogue_json' => '/catalogue.json',
                'catalogue_schemaorg' => '/catalogue.schemaorg.jsonld',
                'archive_zip' => '/orebut-publications-bundle.zip',
            ],
            'transition_policy' => [
                'description' => 'Déploiement progressif du programme national 2027 par cohorte',
                'matrix' => $this->transitionPolicyResolver->getMatrix(),
            ],
            'specialites' => $specialites,
        ];

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }
}
