<?php

declare(strict_types=1);

namespace App\Tests\Classes;

use App\Classes\DataUserSession;
use App\Controller\Admin\AdminConfigurationController;
use App\Controller\Admin\DashboardController;
use App\Entity\Configuration;
use App\Entity\Departement;
use App\Repository\AnneeRepository;
use App\Repository\ConfigurationRepository;
use App\Repository\DepartementRepository;
use App\Repository\VersionRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class DefaultVersionPnConfigurationTest extends TestCase
{
    public function testConfigurationEntityConstantsAndAccessors(): void
    {
        self::assertSame('default_version_pn', Configuration::KEY_DEFAULT_VERSION_PN);
        self::assertSame(2021, Configuration::DEFAULT_VERSION_PN);
        self::assertSame([2021, 2027], Configuration::ALLOWED_VERSIONS_PN);

        $config = new Configuration(Configuration::KEY_DEFAULT_VERSION_PN, '2027');
        $config->setLibelle('Année PN par défaut');
        $config->setDescription('Description test');

        self::assertSame(Configuration::KEY_DEFAULT_VERSION_PN, $config->getCle());
        self::assertSame('2027', $config->getValeur());
        self::assertSame('Année PN par défaut', $config->getLibelle());
        self::assertSame('Description test', $config->getDescription());
        self::assertNotNull($config->getUpdatedAt());
    }

    public function testDataUserSessionUsesConfiguredDefaultAndSessionOverride(): void
    {
        $requestStack = new RequestStack();
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);
        $requestStack->push($request);

        $configRepo = $this->createMock(ConfigurationRepository::class);
        $configRepo->expects(self::exactly(2))
            ->method('getDefaultVersionPn')
            ->willReturnOnConsecutiveCalls(2027, 2021);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn(dirname(__DIR__, 2));

        $dataUserSession = new DataUserSession(
            $this->createMock(TokenStorageInterface::class),
            $requestStack,
            $kernel,
            $this->createMock(DepartementRepository::class),
            $this->createMock(VersionRepository::class),
            $this->createMock(AnneeRepository::class),
            $configRepo,
        );

        // Sans version en session, la valeur globale configurée (2027) s'applique
        self::assertSame(2027, $dataUserSession->getDefaultVersionPn());
        self::assertSame(2027, $dataUserSession->versionPn());

        // Avec une surcharge valide en session, versionPn() retourne la valeur de session
        $session->set('versionPn', 2021);
        self::assertSame(2021, $dataUserSession->versionPn());

        // Avec une valeur invalide en session, versionPn() retombe sur la valeur par défaut
        $session->set('versionPn', 2099);
        self::assertSame(2027, $dataUserSession->versionPn());

        // Après reset du cache interne, la nouvelle valeur en base (2021) est lue
        $session->remove('versionPn');
        $dataUserSession->resetDefaultVersionPnCache();
        self::assertSame(2021, $dataUserSession->getDefaultVersionPn());
        self::assertSame(2021, $dataUserSession->versionPn());
    }

    public function testDataUserSessionFallsBackTo2021WithoutConfigurationRepository(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn(dirname(__DIR__, 2));

        $dataUserSession = new DataUserSession(
            $this->createMock(TokenStorageInterface::class),
            new RequestStack(),
            $kernel,
            $this->createMock(DepartementRepository::class),
            $this->createMock(VersionRepository::class),
            $this->createMock(AnneeRepository::class),
        );

        self::assertSame(2021, $dataUserSession->getDefaultVersionPn());
        self::assertSame(2021, $dataUserSession->versionPn());
    }

    public function testDashboardExposesDefaultVersionMenuOnlyToRoleGt(): void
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
        self::assertNotContains('Année PN par défaut', $labelsDenied);

        $dashboard->grantGt = true;
        $labelsGranted = [];
        foreach ($dashboard->configureMenuItems() as $item) {
            if (is_object($item) && method_exists($item, 'getAsDto')) {
                $labelsGranted[] = (string) $item->getAsDto()->getLabel();
            }
        }
        self::assertContains('Année PN par défaut', $labelsGranted);
    }

    public function testAdminConfigurationControllerUpdatesDefaultVersionAndClearsSession(): void
    {
        $configRepo = $this->createMock(ConfigurationRepository::class);
        $configRepo->expects(self::once())->method('setDefaultVersionPn')->with(2027);
        $configRepo->method('getDefaultVersionPn')->willReturn(2027);

        $requestStack = new RequestStack();
        $session = new Session(new MockArraySessionStorage());
        $session->set('versionPn', 2021);
        $request = Request::create('/administration/configuration/annee-par-defaut', 'POST', [
            '_token' => 'valid',
            'annee' => '2027',
            'apply_to_session' => '1',
            'redirect_to' => 'dashboard',
        ]);
        $request->setSession($session);
        $requestStack->push($request);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn(dirname(__DIR__, 2));

        $dataUserSession = new DataUserSession(
            $this->createMock(TokenStorageInterface::class),
            $requestStack,
            $kernel,
            $this->createMock(DepartementRepository::class),
            $this->createMock(VersionRepository::class),
            $this->createMock(AnneeRepository::class),
            $configRepo,
        );

        $controller = new class($configRepo, $dataUserSession) extends AdminConfigurationController {
            public array $flashes = [];
            public bool $csrfValid = true;

            protected function isCsrfTokenValid(string $id, ?string $token): bool
            {
                return $this->csrfValid && $id === 'admin_default_version';
            }

            protected function addFlash(string $type, mixed $message): void
            {
                $this->flashes[] = [$type, $message];
            }

            protected function redirectToRoute(string $route, array $parameters = [], int $status = 302): RedirectResponse
            {
                return new RedirectResponse('/redirect/' . $route, $status);
            }

            protected function render(string $view, array $parameters = [], ?Response $response = null): Response
            {
                return new Response($view);
            }
        };

        $response = $controller->defaultVersion($request);
        self::assertSame('/redirect/admin', $response->getTargetUrl());
        self::assertFalse($session->has('versionPn'));
        self::assertSame('success', $controller->flashes[0][0]);
    }

    public function testOfficialPnPdfAssetPathResolvesByYearAndFallsBackCleanly(): void
    {
        $fs = new Filesystem();
        $tmpDir = sys_get_temp_dir() . '/orebut_pn_pdf_test_' . bin2hex(random_bytes(5));
        $fs->mkdir([$tmpDir . '/public/pn/2021', $tmpDir . '/public/pn/2027']);
        file_put_contents($tmpDir . '/public/pn/2021/PN-BUT-MMI.pdf', '%PDF-1.4 2021');

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('getProjectDir')->willReturn($tmpDir);

            $dataUserSession = new DataUserSession(
                $this->createMock(TokenStorageInterface::class),
                new RequestStack(),
                $kernel,
                $this->createMock(DepartementRepository::class),
                $this->createMock(VersionRepository::class),
                $this->createMock(AnneeRepository::class),
            );

            $dept = (new Departement())->setSigle('MMI');

            self::assertSame('pn/2021/PN-BUT-MMI.pdf', $dataUserSession->getOfficialPnPdfAssetPath($dept, 2021));
            self::assertNull($dataUserSession->getOfficialPnPdfAssetPath($dept, 2027));

            file_put_contents($tmpDir . '/public/pn/2027/PN-BUT-MMI.pdf', '%PDF-1.4 2027');
            self::assertSame('pn/2027/PN-BUT-MMI.pdf', $dataUserSession->getOfficialPnPdfAssetPath($dept, 2027));
        } finally {
            $fs->remove($tmpDir);
        }
    }
}
