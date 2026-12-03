<?php

declare(strict_types=1);

namespace App\Tests\Publication;

use App\Entity\Annee;
use App\Entity\ApcApprentissageCritique;
use App\Entity\ApcCompetence;
use App\Entity\ApcComposanteEssentielle;
use App\Entity\ApcNiveau;
use App\Entity\ApcRessource;
use App\Entity\ApcRessourceApprentissageCritique;
use App\Entity\ApcRessourceCompetence;
use App\Entity\ApcSae;
use App\Entity\ApcSaeApprentissageCritique;
use App\Entity\ApcSaeCompetence;
use App\Entity\Departement;
use App\Entity\Publication\ProgrammePublication;
use App\Entity\Publication\PublicationSnapshot;
use App\Entity\Semestre;
use App\Entity\Version;
use App\Publication\Dto\PublishedProgrammeDto;
use App\Publication\Enum\PublicationFormat;
use App\Publication\Generator\JsonPublicationGenerator;
use App\Publication\Generator\PublicationArchiveBuilder;
use App\Publication\Generator\SchemaOrgJsonLdGenerator;
use App\Publication\Normalizer\ProgrammeSnapshotNormalizer;
use App\Publication\Normalizer\SnapshotHydrator;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Normalizer\StableIdentifierFactory;
use App\Publication\Service\SafeContentRenderer;
use App\Publication\Service\TransitionPolicyResolver;
use App\Publication\Validator\JsonSchemaValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SchemaOrgJsonLdGeneratorTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/orebut_schemaorg_test_' . bin2hex(random_bytes(5));
        (new Filesystem())->mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->tempDir);
    }

    public function testProgrammeJsonLdContainsValidSchemaOrgGraphWithoutLocalAdaptationsOrPrivateData(): void
    {
        $slugResolver = new SpecialiteSlugResolver();
        $idFactory = new StableIdentifierFactory();
        $normalizer = new ProgrammeSnapshotNormalizer($slugResolver, $idFactory);
        $hydrator = new SnapshotHydrator();
        $transitionResolver = new TransitionPolicyResolver();
        $renderer = new SafeContentRenderer();
        $baseUrl = 'https://programmes.iut.fr';

        $schemaOrgGen = new SchemaOrgJsonLdGenerator($hydrator, $slugResolver, $renderer, $baseUrl);
        $pub = $this->createSamplePublication($normalizer, $slugResolver, $transitionResolver);

        $versionDir = $this->tempDir . '/mlt/2027';
        $artefact = $schemaOrgGen->generateProgramme($pub, $versionDir);

        self::assertSame('programme.schemaorg.jsonld', $artefact['path']);
        self::assertSame('application/ld+json', $artefact['media_type']);
        self::assertFileExists($versionDir . '/programme.schemaorg.jsonld');

        $raw = (string) file_get_contents($versionDir . '/programme.schemaorg.jsonld');
        self::assertStringNotContainsString('SECRET_COMMENTAIRE_PRIVE', $raw);
        self::assertStringNotContainsString('R1.99', $raw);
        self::assertStringNotContainsString('<script', $raw);
        self::assertStringNotContainsString('alert(', $raw);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('https://schema.org', $decoded['@context']);
        self::assertIsArray($decoded['@graph']);

        $byType = [];
        foreach ($decoded['@graph'] as $node) {
            if (is_array($node) && isset($node['@type']) && is_string($node['@type'])) {
                $byType[$node['@type']][] = $node;
            }
        }

        self::assertCount(1, $byType['EducationalOrganization'] ?? []);
        self::assertCount(1, $byType['EducationalOccupationalProgram'] ?? []);
        self::assertCount(1, $byType['Dataset'] ?? []);
        self::assertCount(1, $byType['DefinedTermSet'] ?? []);
        self::assertGreaterThanOrEqual(2, count($byType['DefinedTerm'] ?? []));
        self::assertCount(2, $byType['Course'] ?? []); // 1 ressource nationale + 1 SAÉ nationale

        $program = $byType['EducationalOccupationalProgram'][0];
        self::assertSame('P3Y', $program['timeToComplete']);
        self::assertSame(180, $program['numberOfCredits']['value'] ?? null);
        self::assertSame('ECTS', $program['numberOfCredits']['unitText'] ?? null);
        self::assertSame('2027/..', $program['temporalCoverage']);
        self::assertSame('Arrêté test 2027', $program['citation']);
        self::assertSame('https://www.enseignementsup-recherche.gouv.fr', $program['isBasedOn']);
        self::assertContains('MLT', $program['alternateName']);
        self::assertContains('glt', $program['alternateName']);

        $coursesByCode = [];
        foreach ($byType['Course'] as $course) {
            $coursesByCode[(string) ($course['courseCode'] ?? '')] = $course;
        }
        self::assertArrayHasKey('R1.01', $coursesByCode);
        self::assertArrayHasKey('SAÉ 1.01', $coursesByCode);
        self::assertSame('PT20H', $coursesByCode['R1.01']['timeRequired']);
        self::assertSame(['logistique', 'transport'], $coursesByCode['R1.01']['keywords']);
        self::assertNotEmpty($coursesByCode['R1.01']['teaches']);
        self::assertSame('PT25H', $coursesByCode['SAÉ 1.01']['timeRequired']);

        $dataset = $byType['Dataset'][0];
        self::assertSame('https://www.etalab.gouv.fr/licence-ouverte-open-licence/', $dataset['license']);
        $encodingFormats = array_column($dataset['distribution'], 'encodingFormat');
        self::assertContains('application/ld+json', $encodingFormats);
        self::assertContains('application/json', $encodingFormats);
        self::assertContains('application/zip', $encodingFormats);
    }

    public function testCatalogueJsonLdAndArchiveIncludeSchemaOrgExport(): void
    {
        $projectDir = dirname(__DIR__, 2);
        $slugResolver = new SpecialiteSlugResolver();
        $idFactory = new StableIdentifierFactory();
        $normalizer = new ProgrammeSnapshotNormalizer($slugResolver, $idFactory);
        $hydrator = new SnapshotHydrator();
        $transitionResolver = new TransitionPolicyResolver();
        $renderer = new SafeContentRenderer();
        $baseUrl = 'https://programmes.iut.fr';
        $validator = new JsonSchemaValidator($projectDir . '/config/publication/schemas');

        $jsonGen = new JsonPublicationGenerator($hydrator, $slugResolver, $validator, $baseUrl);
        $schemaOrgGen = new SchemaOrgJsonLdGenerator($hydrator, $slugResolver, $renderer, $baseUrl);
        $zipBuilder = new PublicationArchiveBuilder();

        $pub = $this->createSamplePublication($normalizer, $slugResolver, $transitionResolver);
        $versionDir = $this->tempDir . '/mlt/2027';

        $jsonRes = $jsonGen->generateProgrammeJsonFiles($pub, $versionDir);
        $schemaOrgArtefact = $schemaOrgGen->generateProgramme($pub, $versionDir);
        $artefacts = [...$jsonRes['artefacts'], $schemaOrgArtefact];
        $jsonGen->writeManifest($pub, $versionDir, $artefacts);

        /** @var array{artefacts?: list<array{path: string, media_type: string}>} $manifest */
        $manifest = json_decode((string) file_get_contents($versionDir . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $manifestPaths = array_column($manifest['artefacts'] ?? [], 'path');
        self::assertContains('programme.schemaorg.jsonld', $manifestPaths);

        $zipInfo = $zipBuilder->build($pub, $versionDir);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipInfo['path']) === true);
        self::assertNotFalse($zip->locateName('mlt-2027/programme.schemaorg.jsonld'));
        $zip->close();

        $catSha = $schemaOrgGen->generateCatalogue([$pub], $this->tempDir);
        self::assertNotSame('', $catSha);
        self::assertFileExists($this->tempDir . '/catalogue.schemaorg.jsonld');

        /** @var array<string, mixed> $catalogueLd */
        $catalogueLd = json_decode((string) file_get_contents($this->tempDir . '/catalogue.schemaorg.jsonld'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('https://schema.org', $catalogueLd['@context']);
        $types = array_column($catalogueLd['@graph'], '@type');
        self::assertContains('DataCatalog', $types);
        self::assertContains('Dataset', $types);
        self::assertContains('EducationalOccupationalProgram', $types);
    }

    private function createSamplePublication(
        ProgrammeSnapshotNormalizer $normalizer,
        SpecialiteSlugResolver $slugResolver,
        TransitionPolicyResolver $transitionResolver,
    ): ProgrammePublication {
        $dept = (new Departement())
            ->setSigle('MLT')
            ->setNumeroAnnexe(25)
            ->setTypeDepartement(Departement::TERTIAIRE)
            ->setTypeStructure(Departement::TYPE2);
        $dept->setLibelle('Management de la Logistique et des Transports');

        $version = (new Version($dept))
            ->setAnnee(2027)
            ->setLibelle('Programme 2027')
            ->setTextePresentation('Présentation officielle **MLT** <script>alert(1)</script>.')
            ->setAltBut1(0.0)
            ->setAltBut2(0.0)
            ->setAltBut3(0.0);

        $annee = new Annee();
        $annee->setOrdre(1);
        $annee->setLibelle('BUT1');
        $annee->setLibelleLong('LP-BUT 1');
        $version->addAnnee($annee);

        $comp = (new ApcCompetence($version))
            ->setNumero(1)
            ->setNumeroIdentifiant(1)
            ->setNomCourt('Piloter')
            ->setLibelle('Piloter la chaîne logistique')
            ->setCouleur('c1');
        $ce = (new ApcComposanteEssentielle($comp))
            ->setOrdre(1)
            ->setCode('CE1.01')
            ->setLibelle('En intégrant les contraintes économiques');
        $comp->addApcComposanteEssentielle($ce);
        $version->addApcCompetence($comp);

        $niveau = (new ApcNiveau($comp))->setOrdre(1)->setAnnee($annee)->setLibelle('Niveau 1');
        $comp->addApcNiveau($niveau);

        $ac = (new ApcApprentissageCritique($niveau))
            ->setCode('AC11.01')
            ->setOrdre(1)
            ->setLibelle('Identifier les flux');
        $niveau->addApcApprentissageCritique($ac);

        $sem = new Semestre();
        $sem->setLibelle('S1');
        $sem->setOrdreLmd(1);
        $sem->setOrdreAnnee(1);
        $sem->setNbHeuresRessourceSae(380);
        $sem->setNbHeuresProjet(80);
        $annee->addSemestre($sem);

        $res = new ApcRessource();
        $res->setSemestre($sem);
        $res->setCodeMatiere('R1.01');
        $res->setLibelle('Introduction logistique');
        $res->setOrdre(1);
        $res->setficheAdaptationLocale(false);
        $res->setDescription('Contenu public <script>alert(2)</script>');
        $res->setMotsCles('logistique, transport');
        $res->setCommentaire('SECRET_COMMENTAIRE_PRIVE');
        $res->setHeuresTotales(20);
        $res->addApcRessourceCompetence((new ApcRessourceCompetence($res, $comp))->setCoefficient(1.0));
        $res->addApcRessourceApprentissageCritique(new ApcRessourceApprentissageCritique($res, $ac));
        $sem->addApcRessource($res);

        $resLocal = new ApcRessource();
        $resLocal->setSemestre($sem);
        $resLocal->setCodeMatiere('R1.99');
        $resLocal->setLibelle('Ressource locale');
        $resLocal->setOrdre(2);
        $resLocal->setficheAdaptationLocale(true);
        $sem->addApcRessource($resLocal);

        $sae = new ApcSae();
        $sae->setSemestre($sem);
        $sae->setCodeMatiere('SAÉ 1.01');
        $sae->setLibelle('Étude de flux');
        $sae->setOrdre(1);
        $sae->setFicheAdaptationLocale(false);
        $sae->setDescription('Description SAÉ.');
        $sae->setProjetPpn(25);
        $sae->addApcSaeCompetence((new ApcSaeCompetence($sae, $comp))->setCoefficient(2.0));
        $sae->addApcSaeApprentissageCritique(new ApcSaeApprentissageCritique($sae, $ac));
        $sem->addApcSae($sae);

        $dto = $normalizer->normalize($version);
        $snapshot = new PublicationSnapshot(PublishedProgrammeDto::SCHEMA_VERSION, $dto->toCanonicalJson());
        $transition = $transitionResolver->resolveForVersion(2027);

        $pub = new ProgrammePublication(
            departement: $dept,
            version: $version,
            specialiteSlug: $slugResolver->resolveCanonicalSlug($dept, 2027),
            versionAnnee: 2027,
            revision: 1,
            firstAcademicYear: $transition['first_academic_year'],
            lastAcademicYear: $transition['last_academic_year'],
            transitionRules: $transition['regles_transitoires'],
            availableFormats: array_map(static fn (PublicationFormat $f): string => $f->value, PublicationFormat::defaultAll()),
            snapshot: $snapshot,
        );
        $pub->setRegulatoryReference('Arrêté test 2027');
        $pub->setOfficialSourceUrl('https://www.enseignementsup-recherche.gouv.fr');
        $pub->markGenerated([], null);
        $pub->markValidated(null);
        $pub->markPublished(null);

        return $pub;
    }
}
