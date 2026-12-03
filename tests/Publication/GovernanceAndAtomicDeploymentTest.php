<?php

declare(strict_types=1);

namespace App\Tests\Publication;

use App\Entity\Annee;
use App\Entity\ApcCompetence;
use App\Entity\ApcNiveau;
use App\Entity\ApcRessource;
use App\Entity\Departement;
use App\Entity\Publication\ProgrammePublication;
use App\Entity\Publication\PublicationSnapshot;
use App\Entity\Semestre;
use App\Entity\User;
use App\Entity\Version;
use App\Publication\Dto\PublishedProgrammeDto;
use App\Publication\Enum\PublicationFormat;
use App\Publication\Generator\CatalogueJsonGenerator;
use App\Publication\Generator\JsonPublicationGenerator;
use App\Publication\Generator\LlmsTxtGenerator;
use App\Publication\Generator\MarkdownPublicationGenerator;
use App\Publication\Generator\PublicationArchiveBuilder;
use App\Publication\Generator\SchemaOrgJsonLdGenerator;
use App\Publication\Normalizer\ProgrammeSnapshotNormalizer;
use App\Publication\Normalizer\SnapshotHydrator;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Normalizer\StableIdentifierFactory;
use App\Publication\Publisher\ArchiveExportPublisher;
use App\Publication\Publisher\ExportBundleCoordinator;
use App\Publication\Service\PublicationWorkflowManager;
use App\Publication\Service\SafeContentRenderer;
use App\Publication\Service\TransitionPolicyResolver;
use App\Publication\Validator\ExportBundleValidator;
use App\Publication\Validator\JsonSchemaValidator;
use App\Repository\Publication\ProgrammePublicationRepository;
use App\Security\PublicationVoter;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class GovernanceAndAtomicDeploymentTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/orebut_lot4_test_' . bin2hex(random_bytes(5));
        (new Filesystem())->mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->tempDir);
    }

    public function testPublicationVoterAllowsOnlyGtAndAdmin(): void
    {
        $voter = new PublicationVoter();
        $attributes = [
            PublicationVoter::VIEW,
            PublicationVoter::GENERATE,
            PublicationVoter::VALIDATE,
            PublicationVoter::PUBLISH,
            PublicationVoter::WITHDRAW,
        ];

        $admin = (new User())->setRoles(['ROLE_ADMIN']);
        $gt = (new User())->setRoles(['ROLE_GT']);
        $cpn = (new User())->setRoles(['ROLE_CPN']);
        $pacd = (new User())->setRoles(['ROLE_PACD']);
        $iut = (new User())->setRoles(['ROLE_IUT']);
        $labset = (new User())->setRoles(['ROLE_LABSET']);

        foreach ([$admin, $gt] as $allowedUser) {
            $token = new UsernamePasswordToken($allowedUser, 'main', $allowedUser->getRoles());
            foreach ($attributes as $attr) {
                self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, null, [$attr]));
            }
        }

        foreach ([$cpn, $pacd, $iut, $labset] as $deniedUser) {
            $token = new UsernamePasswordToken($deniedUser, 'main', $deniedUser->getRoles());
            foreach ($attributes as $attr) {
                self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, null, [$attr]));
            }
        }

        $anonToken = new NullToken();
        foreach ($attributes as $attr) {
            self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($anonToken, null, [$attr]));
        }

        // Sujet non supporté => abstention
        $gtToken = new UsernamePasswordToken($gt, 'main', $gt->getRoles());
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($gtToken, new \stdClass(), [PublicationVoter::VIEW]));
    }

    public function testExportBundleCoordinatorBuildsValidatedFilesAndGlobalZipExcludingWithdrawn(): void
    {
        $projectDir = dirname(__DIR__, 2);
        $schemaDir = $projectDir . '/config/publication/schemas';
        $baseUrl = 'https://programmes.iut.fr';

        $slugResolver = new SpecialiteSlugResolver();
        $idFactory = new StableIdentifierFactory();
        $normalizer = new ProgrammeSnapshotNormalizer($slugResolver, $idFactory);
        $hydrator = new SnapshotHydrator();
        $transitionResolver = new TransitionPolicyResolver();
        $schemaValidator = new JsonSchemaValidator($schemaDir);
        $jsonGen = new JsonPublicationGenerator($hydrator, $slugResolver, $schemaValidator, $baseUrl);
        $catalogueGen = new CatalogueJsonGenerator($slugResolver, $idFactory, $transitionResolver, $schemaValidator, $baseUrl);
        $renderer = new SafeContentRenderer();
        $schemaOrgGen = new SchemaOrgJsonLdGenerator($hydrator, $slugResolver, $renderer, $baseUrl);
        $twig = new Environment(new FilesystemLoader($projectDir . '/templates'), ['strict_variables' => true]);
        $mdGen = new MarkdownPublicationGenerator($twig, $hydrator, $baseUrl);
        $llmsGen = new LlmsTxtGenerator($slugResolver, $baseUrl);
        $zipBuilder = new PublicationArchiveBuilder();
        $bundleValidator = new ExportBundleValidator($schemaValidator);
        $archivePublisher = new ArchiveExportPublisher();

        $pubActive = $this->createSamplePublication('MLT', 'Management de la Logistique et des Transports', 2027, $normalizer, $slugResolver, $transitionResolver);
        $pubActive->markGenerated([], null);
        $pubActive->markValidated(1);
        $pubActive->markPublished(1);

        $pubWithdrawn = $this->createSamplePublication('TC', 'Techniques de Commercialisation', 2021, $normalizer, $slugResolver, $transitionResolver);
        $pubWithdrawn->markGenerated([], null);
        $pubWithdrawn->markValidated(1);
        $pubWithdrawn->markPublished(1);
        $pubWithdrawn->markWithdrawn('Erratum réglementaire en attente de correction', 1);

        $pubRepo = $this->createMock(ProgrammePublicationRepository::class);
        $pubRepo->method('findAllCurrentPublished')->willReturn([$pubActive]);
        $pubRepo->method('findBy')->willReturnCallback(static function (array $criteria) use ($pubActive): array {
            if (($criteria['versionAnnee'] ?? null) === 2027) {
                return [$pubActive];
            }

            return [];
        });

        $em = $this->createMock(EntityManagerInterface::class);
        $workflowManager = new PublicationWorkflowManager(
            entityManager: $em,
            publicationRepository: $pubRepo,
            normalizer: $normalizer,
            snapshotHydrator: $hydrator,
            slugResolver: $slugResolver,
            transitionPolicyResolver: $transitionResolver,
            jsonGenerator: $jsonGen,
            catalogueGenerator: $catalogueGen,
            schemaValidator: $schemaValidator,
            storageDir: $this->tempDir . '/vault',
            markdownGenerator: $mdGen,
            pdfAssociator: null,
            archiveBuilder: $zipBuilder,
            schemaOrgGenerator: $schemaOrgGen,
        );

        $coordinator = new ExportBundleCoordinator(
            publicationRepository: $pubRepo,
            workflowManager: $workflowManager,
            catalogueGenerator: $catalogueGen,
            schemaOrgGenerator: $schemaOrgGen,
            llmsTxtGenerator: $llmsGen,
            bundleValidator: $bundleValidator,
            archivePublisher: $archivePublisher,
            schemaDir: $schemaDir,
        );

        $stagingDir = $this->tempDir . '/export_latest';
        $zipPath = $this->tempDir . '/orebut-publications-bundle.zip';
        $report = $coordinator->buildBundle($stagingDir, $zipPath);

        self::assertSame(1, $report['active_count']);
        self::assertNotSame('', $report['catalogue_sha256']);
        self::assertNotSame('', $report['catalogue_schemaorg_sha256']);
        self::assertNotNull($report['archive']);
        self::assertFileExists($zipPath);
        self::assertSame(hash_file('sha256', $zipPath), $report['archive']['sha256']);

        // Fichiers attendus présents, aucune page HTML publique, aucune publication retirée
        self::assertFileExists($stagingDir . '/catalogue.json');
        self::assertFileExists($stagingDir . '/catalogue.schemaorg.jsonld');
        self::assertFileExists($stagingDir . '/llms.txt');
        self::assertFileExists($stagingDir . '/schemas/programme.schema.json');
        self::assertFileExists($stagingDir . '/mlt/2027/programme.json');
        self::assertFileExists($stagingDir . '/mlt/2027/programme.schemaorg.jsonld');
        self::assertFileExists($stagingDir . '/mlt/2027/programme.md');
        self::assertFileExists($stagingDir . '/mlt/2027/manifest.json');
        self::assertFileExists($stagingDir . '/mlt/2027/programme-mlt-2027.zip');
        self::assertFileDoesNotExist($stagingDir . '/index.html');
        self::assertFileDoesNotExist($stagingDir . '/robots.txt');
        self::assertFileDoesNotExist($stagingDir . '/sitemap.xml');
        self::assertDirectoryDoesNotExist($stagingDir . '/tc');

        // Contenu de l'archive ZIP globale
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath) === true);
        self::assertNotFalse($zip->locateName('catalogue.json'));
        self::assertNotFalse($zip->locateName('catalogue.schemaorg.jsonld'));
        self::assertNotFalse($zip->locateName('llms.txt'));
        self::assertNotFalse($zip->locateName('schemas/programme.schema.json'));
        self::assertNotFalse($zip->locateName('mlt/2027/programme.json'));
        self::assertNotFalse($zip->locateName('mlt/2027/programme.schemaorg.jsonld'));
        self::assertNotFalse($zip->locateName('mlt/2027/programme.md'));
        self::assertNotFalse($zip->locateName('mlt/2027/programme-mlt-2027.zip'));
        self::assertFalse($zip->locateName('tc/2021/programme.json'));
        $zip->close();

        // Garantie de détection : un bundle amputé de catalogue.schemaorg.jsonld échoue à la validation
        $brokenDir = $this->tempDir . '/broken_bundle';
        (new Filesystem())->mirror($stagingDir, $brokenDir);
        unlink($brokenDir . '/catalogue.schemaorg.jsonld');

        $this->expectException(\RuntimeException::class);
        $bundleValidator->assertValid($brokenDir, requireLlmsTxt: true);
    }

    private function createSamplePublication(
        string $sigle,
        string $libelle,
        int $versionAnnee,
        ProgrammeSnapshotNormalizer $normalizer,
        SpecialiteSlugResolver $slugResolver,
        TransitionPolicyResolver $transitionResolver,
    ): ProgrammePublication {
        $dept = new Departement();
        $dept->setSigle($sigle);
        $dept->setLibelle($libelle);
        $dept->setNumeroAnnexe(10);
        $dept->setTypeDepartement(Departement::TERTIAIRE);
        $dept->setTypeStructure(Departement::TYPE1);

        $version = (new Version($dept))
            ->setAnnee($versionAnnee)
            ->setLibelle('PN ' . $versionAnnee)
            ->setTextePresentation('Présentation officielle ' . $sigle)
            ->setAltBut1(0.0)
            ->setAltBut2(0.0)
            ->setAltBut3(0.0);

        $annee = new Annee();
        $annee->setOrdre(1);
        $annee->setLibelle('BUT 1');
        $annee->setLibelleLong('LP-BUT 1');
        $version->addAnnee($annee);

        $comp = (new ApcCompetence($version))
            ->setNomCourt('Compétence 1')
            ->setLibelle('Piloter')
            ->setNumero(1)
            ->setNumeroIdentifiant(1)
            ->setCouleur('c1');
        $version->addApcCompetence($comp);

        $niveau = (new ApcNiveau($comp))
            ->setLibelle('Niveau 1')
            ->setAnnee($annee)
            ->setOrdre(1);
        $comp->addApcNiveau($niveau);

        $semestre = new Semestre();
        $semestre->setLibelle('Semestre 1');
        $semestre->setOrdreLmd(1);
        $semestre->setOrdreAnnee(1);
        $semestre->setNbHeuresRessourceSae(300);
        $semestre->setNbHeuresProjet(80);
        $annee->addSemestre($semestre);

        $res = new ApcRessource();
        $res->setSemestre($semestre);
        $res->setCodeMatiere('R1.01');
        $res->setLibelle('Fondamentaux');
        $res->setOrdre(1);
        $res->setFicheAdaptationLocale(false);
        $res->setHeuresTotales(30.0);
        $semestre->addApcRessource($res);

        $dto = $normalizer->normalize($version);
        $snapshot = new PublicationSnapshot(PublishedProgrammeDto::SCHEMA_VERSION, $dto->toCanonicalJson());
        $transition = $transitionResolver->resolveForVersion($versionAnnee);

        $pub = new ProgrammePublication(
            departement: $dept,
            version: $version,
            specialiteSlug: $slugResolver->resolveCanonicalSlug($dept, $versionAnnee),
            versionAnnee: $versionAnnee,
            revision: 1,
            firstAcademicYear: $transition['first_academic_year'],
            lastAcademicYear: $transition['last_academic_year'],
            transitionRules: $transition['regles_transitoires'],
            availableFormats: array_map(static fn (PublicationFormat $f): string => $f->value, PublicationFormat::defaultAll()),
            snapshot: $snapshot,
            generatedByUserId: 1,
        );
        $pub->setRegulatoryReference('Arrêté du 15 avril 2022');
        $pub->setOfficialSourceUrl('https://www.enseignementsup-recherche.gouv.fr');

        return $pub;
    }
}
