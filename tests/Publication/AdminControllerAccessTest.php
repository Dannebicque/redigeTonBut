<?php

declare(strict_types=1);

namespace App\Tests\Publication;

use App\Controller\Admin\DashboardController;
use App\Controller\Admin\PublicationCrudController;
use App\Controller\Admin\PublicationEventCrudController;
use App\Controller\Admin\PublicationPreviewController;
use App\Controller\Admin\PublicationTransitionPolicyCrudController;
use App\Entity\Annee;
use App\Entity\ApcCompetence;
use App\Entity\ApcNiveau;
use App\Entity\ApcRessource;
use App\Entity\Departement;
use App\Entity\Publication\ProgrammePublication;
use App\Entity\Publication\PublicationSnapshot;
use App\Entity\Semestre;
use App\Entity\Version;
use App\Publication\Dto\PublishedProgrammeDto;
use App\Publication\Enum\PublicationFormat;
use App\Publication\Generator\CatalogueJsonGenerator;
use App\Publication\Generator\HtmlStaticGenerator;
use App\Publication\Generator\JsonPublicationGenerator;
use App\Publication\Generator\LlmsTxtGenerator;
use App\Publication\Generator\PublicationArchiveBuilder;
use App\Publication\Generator\SchemaOrgJsonLdGenerator;
use App\Publication\Generator\SeoMetadataGenerator;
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
use App\Repository\VersionRepository;
use App\Security\PublicationVoter;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Provider\AdminContextProviderInterface;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Registry\AdminControllerRegistryInterface;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Router\AdminRouteGeneratorInterface;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class AdminControllerAccessTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/orebut_admin_test_' . bin2hex(random_bytes(5));
        (new Filesystem())->mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->tempDir);
    }

    public function testSecurityYamlProtectsAdministrationRoutes(): void
    {
        $projectDir = dirname(__DIR__, 2);
        /** @var array{security?: array{access_control?: list<array{path?: string, roles?: mixed}>}} $parsed */
        $parsed = Yaml::parseFile($projectDir . '/config/packages/security.yaml');
        $rules = $parsed['security']['access_control'] ?? [];

        $adminRule = null;
        foreach ($rules as $rule) {
            if (($rule['path'] ?? null) === '^/administration') {
                $adminRule = $rule;
                break;
            }
        }

        self::assertNotNull($adminRule, 'La règle ^/administration doit être présente dans security.yaml');
        self::assertContains('ROLE_GT', (array) ($adminRule['roles'] ?? []));
    }

    public function testEasyAdminCrudControllersEnforceRoleGtReadOnlyAuditAndZipActions(): void
    {
        $adminUrlGenerator = new AdminUrlGenerator(
            $this->createMock(AdminContextProviderInterface::class),
            $this->createMock(UrlGeneratorInterface::class),
            $this->createMock(AdminControllerRegistryInterface::class),
            $this->createMock(AdminRouteGeneratorInterface::class),
            $this->createMock(CacheItemPoolInterface::class),
        );

        $crudController = new PublicationCrudController(
            workflowManager: $this->createWorkflowManager(),
            bundleCoordinator: $this->createBundleCoordinator(),
            adminUrlGenerator: $adminUrlGenerator,
            versionRepository: $this->createMock(VersionRepository::class),
            exportDir: $this->tempDir . '/exports',
        );

        $pubCrud = $crudController->configureCrud(Crud::new());
        self::assertSame('ROLE_GT', $pubCrud->getAsDto()->getEntityPermission());

        $pubActions = $crudController->configureActions(Actions::new());
        $indexActions = $pubActions->getAsDto(Crud::PAGE_INDEX)->getActions();
        $actionNames = [];
        foreach ($indexActions as $actionDto) {
            $actionNames[] = $actionDto->getName();
        }
        self::assertContains('downloadZip', $actionNames);
        self::assertContains('exportAllZip', $actionNames);
        self::assertNotContains('deploySite', $actionNames);
        self::assertNotContains('rollbackSite', $actionNames);

        $eventController = new PublicationEventCrudController();
        $eventCrud = $eventController->configureCrud(Crud::new());
        self::assertSame('ROLE_GT', $eventCrud->getAsDto()->getEntityPermission());

        $eventActions = $eventController->configureActions(Actions::new());
        $disabled = $eventActions->getAsDto(Crud::PAGE_INDEX)->getDisabledActions();
        self::assertContains(Action::NEW, $disabled);
        self::assertContains(Action::EDIT, $disabled);
        self::assertContains(Action::DELETE, $disabled);

        $policyController = new PublicationTransitionPolicyCrudController();
        $policyCrud = $policyController->configureCrud(Crud::new());
        self::assertSame('ROLE_GT', $policyCrud->getAsDto()->getEntityPermission());
    }

    public function testDashboardExposesPublicationMenuOnlyToRoleGt(): void
    {
        $dashboard = new class extends DashboardController {
            public bool $grantGt = false;

            protected function isGranted(mixed $attribute, mixed $subject = null): bool
            {
                return $this->grantGt && $attribute === 'ROLE_GT';
            }
        };

        $labelsDenied = [];
        foreach ($dashboard->configureMenuItems() as $item) {
            if (is_object($item) && method_exists($item, 'getAsDto')) {
                $labelsDenied[] = (string) $item->getAsDto()->getLabel();
            }
        }
        self::assertNotContains('Publications nationales', $labelsDenied);
        self::assertNotContains("Journal d'audit", $labelsDenied);

        $dashboard->grantGt = true;
        $labelsGranted = [];
        foreach ($dashboard->configureMenuItems() as $item) {
            if (is_object($item) && method_exists($item, 'getAsDto')) {
                $labelsGranted[] = (string) $item->getAsDto()->getLabel();
            }
        }
        self::assertContains('Publications nationales', $labelsGranted);
        self::assertContains("Journal d'audit", $labelsGranted);
        self::assertContains('Transition 2021 / 2027', $labelsGranted);
    }

    public function testPreviewControllerRejectsInvalidUuidAndMissingPublication(): void
    {
        $pubRepo = $this->createMock(ProgrammePublicationRepository::class);
        $pubRepo->method('find')->willReturn(null);

        $controller = $this->createPreviewController($pubRepo, true);

        try {
            $controller->preview('not-a-uuid');
            self::fail('Une NotFoundHttpException était attendue pour un UUID invalide.');
        } catch (NotFoundHttpException $e) {
            self::assertStringContainsString('Identifiant', $e->getMessage());
        }

        $this->expectException(NotFoundHttpException::class);
        $controller->preview('019376a0-0000-7000-8000-000000000001');
    }

    public function testPreviewControllerDeniesUnauthorizedUser(): void
    {
        $pub = $this->createSamplePublication();
        $pubRepo = $this->createMock(ProgrammePublicationRepository::class);
        $pubRepo->method('find')->willReturn($pub);

        $controller = $this->createPreviewController($pubRepo, false);

        $this->expectException(AccessDeniedException::class);
        $controller->preview((string) $pub->getId());
    }

    public function testPreviewControllerBlocksPathTraversalAndServesNoIndexResponses(): void
    {
        $pub = $this->createSamplePublication();
        $pubRepo = $this->createMock(ProgrammePublicationRepository::class);
        $pubRepo->method('find')->willReturn($pub);

        $controller = $this->createPreviewController($pubRepo, true);

        $response = $controller->preview((string) $pub->getId());
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        self::assertSame('text/html; charset=utf-8', $response->headers->get('Content-Type'));
        $html = (string) file_get_contents($response->getFile()->getPathname());
        self::assertStringContainsString('Prévisualisation privée', $html);
        self::assertStringContainsString('/administration/publication/' . $pub->getId() . '/preview/', $html);

        $jsonResponse = $controller->preview((string) $pub->getId(), 'mmi/2027/programme.json');
        self::assertSame(200, $jsonResponse->getStatusCode());
        self::assertSame('noindex, nofollow', $jsonResponse->headers->get('X-Robots-Tag'));
        self::assertSame('application/json; charset=utf-8', $jsonResponse->headers->get('Content-Type'));

        $jsonLdResponse = $controller->preview((string) $pub->getId(), 'mmi/2027/programme.schemaorg.jsonld');
        self::assertSame(200, $jsonLdResponse->getStatusCode());
        self::assertSame('noindex, nofollow', $jsonLdResponse->headers->get('X-Robots-Tag'));
        self::assertSame('application/ld+json; charset=utf-8', $jsonLdResponse->headers->get('Content-Type'));

        $this->expectException(NotFoundHttpException::class);
        $controller->preview((string) $pub->getId(), '../../etc/passwd');
    }

    private function createPreviewController(ProgrammePublicationRepository $pubRepo, bool $allowView): PublicationPreviewController
    {
        $projectDir = dirname(__DIR__, 2);
        $schemaDir = $projectDir . '/config/publication/schemas';
        $baseUrl = 'https://programmes.iut.fr';
        $hydrator = new SnapshotHydrator();
        $renderer = new SafeContentRenderer();
        $twig = new Environment(new FilesystemLoader($projectDir . '/templates'), ['strict_variables' => true]);

        $htmlGen = new HtmlStaticGenerator(
            twig: $twig,
            snapshotHydrator: $hydrator,
            contentRenderer: $renderer,
            seoGenerator: new SeoMetadataGenerator($renderer, $baseUrl),
            publicBaseUrl: $baseUrl,
            schemaDir: $schemaDir,
            projectDir: $projectDir,
        );

        $controller = new PublicationPreviewController(
            publicationRepository: $pubRepo,
            workflowManager: $this->createWorkflowManager(),
            htmlStaticGenerator: $htmlGen,
            storageDir: $this->tempDir . '/storage',
        );

        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')
            ->with(PublicationVoter::VIEW, self::anything())
            ->willReturn($allowView);

        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturnCallback(
            static fn (string $id): bool => $id === 'security.authorization_checker'
        );
        $container->method('get')->willReturnMap([
            ['security.authorization_checker', $authChecker],
        ]);
        $controller->setContainer($container);

        return $controller;
    }

    private function createWorkflowManager(): PublicationWorkflowManager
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
        $schemaOrgGen = new SchemaOrgJsonLdGenerator($hydrator, $slugResolver, new SafeContentRenderer(), $baseUrl);

        $pubRepo = $this->createMock(ProgrammePublicationRepository::class);
        $pubRepo->method('findBy')->willReturn([]);

        return new PublicationWorkflowManager(
            entityManager: $this->createMock(EntityManagerInterface::class),
            publicationRepository: $pubRepo,
            normalizer: $normalizer,
            snapshotHydrator: $hydrator,
            slugResolver: $slugResolver,
            transitionPolicyResolver: $transitionResolver,
            jsonGenerator: $jsonGen,
            catalogueGenerator: $catalogueGen,
            schemaValidator: $schemaValidator,
            storageDir: $this->tempDir . '/storage',
            archiveBuilder: new PublicationArchiveBuilder(),
            schemaOrgGenerator: $schemaOrgGen,
        );
    }

    private function createBundleCoordinator(): ExportBundleCoordinator
    {
        $projectDir = dirname(__DIR__, 2);
        $schemaDir = $projectDir . '/config/publication/schemas';
        $baseUrl = 'https://programmes.iut.fr';
        $slugResolver = new SpecialiteSlugResolver();
        $idFactory = new StableIdentifierFactory();
        $hydrator = new SnapshotHydrator();
        $transitionResolver = new TransitionPolicyResolver();
        $schemaValidator = new JsonSchemaValidator($schemaDir);
        $catalogueGen = new CatalogueJsonGenerator($slugResolver, $idFactory, $transitionResolver, $schemaValidator, $baseUrl);
        $schemaOrgGen = new SchemaOrgJsonLdGenerator($hydrator, $slugResolver, new SafeContentRenderer(), $baseUrl);

        return new ExportBundleCoordinator(
            publicationRepository: $this->createMock(ProgrammePublicationRepository::class),
            workflowManager: $this->createWorkflowManager(),
            catalogueGenerator: $catalogueGen,
            schemaOrgGenerator: $schemaOrgGen,
            llmsTxtGenerator: new LlmsTxtGenerator($slugResolver, $baseUrl),
            bundleValidator: new ExportBundleValidator($schemaValidator),
            archivePublisher: new ArchiveExportPublisher(),
            schemaDir: $schemaDir,
        );
    }

    private function createSamplePublication(): ProgrammePublication
    {
        $dept = (new Departement())
            ->setSigle('MMI')
            ->setNumeroAnnexe(23)
            ->setTypeDepartement(Departement::TERTIAIRE)
            ->setTypeStructure(Departement::TYPE2);
        $dept->setLibelle('Métiers du Multimédia et de l\'Internet');

        $version = (new Version($dept))->setAnnee(2027);
        $version->setLibelle('Programme 2027');

        $annee = new Annee();
        $annee->setOrdre(1);
        $annee->setLibelle('BUT1');
        $annee->setLibelleLong('LP-BUT 1');
        $version->addAnnee($annee);

        $comp = (new ApcCompetence($version))->setNumero(1)->setNumeroIdentifiant(1)->setNomCourt('Comprendre')->setLibelle('Comprendre')->setCouleur('c1');
        $version->addApcCompetence($comp);
        $niveau = (new ApcNiveau($comp))->setOrdre(1)->setAnnee($annee)->setLibelle('Niveau 1');
        $comp->addApcNiveau($niveau);

        $sem = new Semestre();
        $sem->setLibelle('S1');
        $sem->setOrdreLmd(1);
        $sem->setOrdreAnnee(1);
        $annee->addSemestre($sem);
        $res = new ApcRessource();
        $res->setSemestre($sem);
        $res->setCodeMatiere('R1.01');
        $res->setLibelle('Culture');
        $res->setOrdre(1);
        $res->setficheAdaptationLocale(false);
        $sem->addApcRessource($res);

        $normalizer = new ProgrammeSnapshotNormalizer(new SpecialiteSlugResolver(), new StableIdentifierFactory());
        $dto = $normalizer->normalize($version);
        $snapshot = new PublicationSnapshot(PublishedProgrammeDto::SCHEMA_VERSION, $dto->toCanonicalJson());

        $pub = new ProgrammePublication(
            departement: $dept,
            version: $version,
            specialiteSlug: 'mmi',
            versionAnnee: 2027,
            revision: 1,
            firstAcademicYear: 2027,
            lastAcademicYear: null,
            transitionRules: [],
            availableFormats: [PublicationFormat::JSON->value, PublicationFormat::SCHEMAORG->value],
            snapshot: $snapshot,
        );
        $pub->markGenerated([], null);

        return $pub;
    }
}
