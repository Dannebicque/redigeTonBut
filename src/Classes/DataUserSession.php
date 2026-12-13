<?php


namespace App\Classes;


use App\DTO\Secondaire;
use App\DTO\Tertiaire;
use App\Entity\Configuration;
use App\Entity\Departement;
use App\Entity\User;
use App\Entity\Version;
use App\Repository\AnneeRepository;
use App\Repository\ConfigurationRepository;
use App\Repository\DepartementRepository;
use App\Repository\VersionRepository;
use Exception;
use Stringable;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

class DataUserSession
{
    private ?Departement $departement = null;

    private AnneeRepository $anneeRepository;

    private string $dir;

    private ?int $defaultVersionPn = null;

    public function __construct(private readonly TokenStorageInterface $tokenStorage,
                                private readonly RequestStack          $requestStack,
                                KernelInterface                        $kernel,
                                private readonly DepartementRepository $departementRepository,
                                private readonly VersionRepository     $versionRepository,
                                AnneeRepository                        $anneeRepository,
                                private readonly ?ConfigurationRepository $configurationRepository = null)
    {
        $this->anneeRepository = $anneeRepository;
        $this->dir = $kernel->getProjectDir();
    }

    /**
     * @return string[]
     */
    public function getRoleNames(): array
    {
        return $this->tokenStorage->getToken()?->getRoleNames() ?? [];
    }

    public function getDepartement(): ?Departement
    {
        $roleName = $this->getRoleNames();
        if (in_array('ROLE_ADMIN', $roleName, true) || in_array('ROLE_IUT', $roleName, true) || in_array('ROLE_GT', $roleName, true) || in_array('ROLE_CPN', $roleName, true) || in_array('ROLE_EDITEUR', $roleName, true) || in_array('ROLE_CPN_LECTEUR', $roleName, true)) {
            if ($this->requestStack->getMainRequest()?->hasSession() && $this->requestStack->getSession()->has('departement')) {
                $this->departement = $this->departementRepository->find($this->requestStack->getSession()->get('departement'));
            } else {
                $this->departement = null;
            }
        } else {
            $user = $this->getUser();
            $this->departement = ($user instanceof User) ? $user->getDepartement() : null;
            if ($this->departement !== null && $this->requestStack->getMainRequest()?->hasSession()) {
                $this->requestStack->getSession()->set('departement', $this->departement->getId());
            }
        }

        return $this->departement;
    }

    public function getSpecialites()
    {
        return $this->departementRepository->findAll();
    }

    /**
     * @return Departement[]
     */
    public function getSpecialitesAccessibles(): array
    {
        return $this->getSpecialites();
    }

    public function getSpecialitesActifs() : array
    {
        return $this->departementRepository->findByActifs();
    }

    public function getVersionOfSpecialites(int $annee): array
    {
        if ($annee === 2021 || $annee === 2027) {
            return $this->versionRepository->findByVersion($annee);
        }

        throw new Exception('Annee inconnue');
    }

    public function getAnnees()
    {
        if ($this->departement instanceof Departement) {
            return $this->anneeRepository->findByVersion($this->getVersion());
        }

        return null;
    }

    public function getCaracteristiques(): Tertiaire|Secondaire|null
    {
        if ($this->getDepartement()?->isTertiaire()) {
            return new Tertiaire();
        }

        if ($this->getDepartement()?->isSecondaire()) {
            return new Secondaire();
        }

        return null;
    }

    public function versionLogiciel()
    {
        $filename = $this->dir . '/package.json';
        $composerData = json_decode(file_get_contents($filename), true);

        return $composerData['version'];
    }

    public function getUser(): UserInterface|Stringable|string|null
    {
        return $this->tokenStorage->getToken()?->getUser();
    }

    public function getVersion(): ?Version
    {
        if ($this->getDepartement() !== null) {
            return $this->versionRepository->findOneByAnneeAndDepartement($this->getDepartement(), $this->versionPn());
        }

        return null;
    }

    public function getDefaultVersionPn(): int
    {
        if ($this->defaultVersionPn === null) {
            $this->defaultVersionPn = $this->configurationRepository?->getDefaultVersionPn() ?? Configuration::DEFAULT_VERSION_PN;
        }

        return $this->defaultVersionPn;
    }

    public function resetDefaultVersionPnCache(): void
    {
        $this->defaultVersionPn = null;
    }

    public function versionPn(): int
    {
        $defaultVersion = $this->getDefaultVersionPn();

        if (!$this->requestStack->getMainRequest()?->hasSession()) {
            return $defaultVersion;
        }

        $session = $this->requestStack->getSession();
        if ($session->has('versionPn')) {
            $sessionVersion = (int) $session->get('versionPn');
            if (in_array($sessionVersion, Configuration::ALLOWED_VERSIONS_PN, true)) {
                return $sessionVersion;
            }
        }

        return $defaultVersion;
    }

    public function getOfficialPnPdfAssetPath(?Departement $departement = null, ?int $annee = null): ?string
    {
        $departement ??= $this->getDepartement();
        if (!$departement instanceof Departement) {
            return null;
        }

        $sigle = $departement->getSigle();
        if ($sigle === null || $sigle === '') {
            return null;
        }

        $annee ??= $this->versionPn();
        $yearSpecificPath = sprintf('pn/%d/PN-BUT-%s.pdf', $annee, $sigle);
        if (is_file($this->dir . '/public/' . $yearSpecificPath)) {
            return $yearSpecificPath;
        }

        if (
            $annee === 2021
            && !is_dir($this->dir . '/public/pn/2021')
            && !is_dir($this->dir . '/public/pn/2027')
        ) {
            $legacyPath = sprintf('pn/PN-BUT-%s.pdf', $sigle);
            if (is_file($this->dir . '/public/' . $legacyPath)) {
                return $legacyPath;
            }
        }

        return null;
    }
}
