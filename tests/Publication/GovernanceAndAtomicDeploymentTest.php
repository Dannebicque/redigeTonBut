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
use App\Publication\Enum\PublicationStatus;
use App\Publication\Generator\CatalogueJsonGenerator;
use App\Publication\Generator\HtmlStaticGenerator;
use App\Publication\Generator\JsonPublicationGenerator;
use App\Publication\Generator\LlmsTxtGenerator;
use App\Publication\Generator\MarkdownPublicationGenerator;
use App\Publication\Generator\PublicationArchiveBuilder;
use App\Publication\Generator\RobotsTxtGenerator;
use App\Publication\Generator\SeoMetadataGenerator;
use App\Publication\Generator\SitemapXmlGenerator;
use App\Publication\Normalizer\ProgrammeSnapshotNormalizer;
use App\Publication\Normalizer\SnapshotHydrator;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Normalizer\StableIdentifierFactory;
use App\Publication\Publisher\ArchiveExportPublisher;
use App\Publication\Publisher\LocalAtomicFilesystemPublisher;
use App\Publication\Publisher\StaticBuildCoordinator;
use App\Publication\Service\PublicationWorkflowManager;
use App\Publication\Service\SafeContentRenderer;
use App\Publication\Service\TransitionPolicyResolver;
use App\Publication\Validator\JsonSchemaValidator;
use App\Publication\Validator\StaticSiteIntegrityValidator;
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

    public function testLocalAtomicFilesystemPublisherDeployAliasesAndRollback(): void
    {
        $fs = new Filesystem();
        $publisher = new LocalAtomicFilesystemPublisher();

        $staging1 = $this->tempDir . '/staging1';
        $staging2 = $this->tempDir . '/staging2';
        $targetDir = $this->tempDir . '/public_site';

        $fs->dumpFile($staging1 . '/index.html', '<html><body>Release 1</body></html>');
        $fs->dumpFile($staging2 . '/index.html', '<html><body>Release 2</body></html>');

        $aliases = [
            '/glt/' => '/mlt/',
            '/mlt/2021/' => '/glt/2021/',
        ];

        $deploy1 = $publisher->deploy($staging1, $targetDir, $aliases);
        self::assertTrue(is_link($targetDir . '/current'));
        self::assertStringContainsString('Release 1', (string) file_get_contents($targetDir . '/current/index.html'));
        self::assertFileExists($targetDir . '/_nginx_aliases.conf');

        $nginxConf = (string) file_get_contents($targetDir . '/_nginx_aliases.conf');
        self::assertStringContainsString('rewrite ^/glt/?$ /mlt/ permanent;', $nginxConf);
        self::assertStringContainsString('rewrite ^/mlt/2021/?$ /glt/2021/ permanent;', $nginxConf);

        // Pause de 1 seconde pour garantir un ordre lexicographique déterministe des horodatages de release
        sleep(1);

        $deploy2 = $publisher->deploy($staging2, $targetDir, $aliases);
        self::assertNotSame($deploy1['release_name'], $deploy2['release_name']);
        self::assertStringContainsString('Release 2', (string) file_get_contents($targetDir . '/current/index.html'));

        $restoredRelease = $publisher->rollback($targetDir);
        self::assertSame($deploy1['release_name'], $restoredRelease);
        self::assertStringContainsString('Release 1', (string) file_get_contents($targetDir . '/current/index.html'));
    }

    public function testStaticBuildCoordinatorWithWithdrawalAndNonDestructiveGuarantee(): void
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
        $seoGen = new SeoMetadataGenerator($renderer, $baseUrl);
        $sitemapGen = new SitemapXmlGenerator($baseUrl);
        $robotsGen = new RobotsTxtGenerator($baseUrl, true, true);
        $twig = new Environment(new FilesystemLoader($projectDir . '/templates'), ['strict_variables' => true]);
        $mdGen = new MarkdownPublicationGenerator($twig, $hydrator, $baseUrl);
        $llmsGen = new LlmsTxtGenerator($slugResolver, $baseUrl);
        $zipBuilder = new PublicationArchiveBuilder();
        $integrityValidator = new StaticSiteIntegrityValidator();

        $htmlGen = new HtmlStaticGenerator(
            twig: $twig,
            snapshotHydrator: $hydrator,
            slugResolver: $slugResolver,
            transitionPolicyResolver: $transitionResolver,
            contentRenderer: $renderer,
            seoGenerator: $seoGen,
            sitemapGenerator: $sitemapGen,
            robotsGenerator: $robotsGen,
            publicBaseUrl: $baseUrl,
            schemaDir: $schemaDir,
            projectDir: $projectDir,
        );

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
        $pubRepo->method('findBy')->willReturnCallback(static function (array $criteria) use ($pubActive, $pubWithdrawn): array {
            if (($criteria['status'] ?? null) === PublicationStatus::WITHDRAWN) {
                return [$pubWithdrawn];
            }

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
        );

        $coordinator = new StaticBuildCoordinator(
            publicationRepository: $pubRepo,
            workflowManager: $workflowManager,
            catalogueGenerator: $catalogueGen,
            llmsTxtGenerator: $llmsGen,
            htmlStaticGenerator: $htmlGen,
            integrityValidator: $integrityValidator,
        );

        $stagingDir = $this->tempDir . '/staging_full';
        $report = $coordinator->buildToStaging($stagingDir);

        self::assertSame(1, $report['active_count']);
        self::assertSame(1, $report['withdrawn_count']);
        self::assertGreaterThan(10, $report['html_files_count']);
        self::assertFileExists($stagingDir . '/mlt/2027/index.html');
        self::assertFileExists($stagingDir . '/mlt/2027/programme.json');
        self::assertFileExists($stagingDir . '/mlt/2027/programme.md');
        self::assertFileExists($stagingDir . '/mlt/2027/programme-mlt-2027.zip');
        self::assertFileExists($stagingDir . '/llms.txt');
        self::assertFileExists($stagingDir . '/catalogue.json');
        self::assertFileExists($stagingDir . '/tc/2021/index.html');

        $withdrawnHtml = (string) file_get_contents($stagingDir . '/tc/2021/index.html');
        self::assertStringContainsString('noindex', $withdrawnHtml);
        self::assertStringContainsString('Erratum réglementaire en attente de correction', $withdrawnHtml);

        // Déploiement atomique initial
        $publisher = new LocalAtomicFilesystemPublisher();
        $targetDir = $this->tempDir . '/prod_site';
        $deploy = $publisher->deploy($stagingDir, $targetDir, $report['alias_redirects']);
        self::assertFileExists($targetDir . '/current/mlt/2027/index.html');

        // Export ZIP global du site
        $archivePublisher = new ArchiveExportPublisher();
        $zipPath = $this->tempDir . '/exports/site-complet.zip';
        $zipInfo = $archivePublisher->exportZip($deploy['release_dir'], $zipPath);
        self::assertFileExists($zipPath);
        self::assertSame(hash_file('sha256', $zipPath), $zipInfo['sha256']);
        self::assertGreaterThan(10, $zipInfo['files_count']);

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath));
        self::assertNotFalse($zip->locateName('mlt/2027/programme.json'));
        self::assertNotFalse($zip->locateName('_nginx_aliases.conf'));
        $zip->close();

        // Garantie non-destructive : un build corrompu échoue à la validation sans toucher à `current`
        $brokenDir = $this->tempDir . '/broken_staging';
        (new Filesystem())->mirror($stagingDir, $brokenDir);
        unlink($brokenDir . '/sitemap.xml');

        $currentBefore = readlink($targetDir . '/current');
        $failed = false;
        try {
            $integrityValidator->assertValid($brokenDir, requireLlmsTxt: true);
            $publisher->deploy($brokenDir, $targetDir);
        } catch (\RuntimeException) {
            $failed = true;
        }
        self::assertTrue($failed);
        self::assertSame($currentBefore, readlink($targetDir . '/current'));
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
