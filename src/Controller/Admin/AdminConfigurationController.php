<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Classes\DataUserSession;
use App\Entity\Configuration;
use App\Repository\ConfigurationRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_GT')]
class AdminConfigurationController extends AbstractController
{
    public function __construct(
        private readonly ConfigurationRepository $configurationRepository,
        private readonly DataUserSession $dataUserSession,
    ) {
    }

    #[Route('/administration/configuration/annee-par-defaut', name: 'admin_configuration_default_version', methods: ['GET', 'POST'])]
    public function defaultVersion(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_default_version', (string) $request->request->get('_token'))) {
                $this->addFlash('danger', 'Jeton CSRF invalide. Veuillez réessayer.');

                return $this->redirectToRoute('admin_configuration_default_version');
            }

            $annee = (int) $request->request->get('annee', 0);
            if (!in_array($annee, Configuration::ALLOWED_VERSIONS_PN, true)) {
                $this->addFlash('danger', 'Année PN invalide. Les valeurs autorisées sont 2021 et 2027.');

                return $this->redirectToRoute('admin_configuration_default_version');
            }

            $this->configurationRepository->setDefaultVersionPn($annee);
            $this->dataUserSession->resetDefaultVersionPnCache();

            if ($request->request->getBoolean('apply_to_session', true) && $request->hasSession()) {
                $request->getSession()->remove('versionPn');
            }

            $this->addFlash('success', sprintf("L'année PN par défaut est désormais définie sur %d.", $annee));

            if ($request->request->get('redirect_to') === 'dashboard') {
                return $this->redirectToRoute('admin');
            }

            return $this->redirectToRoute('admin_configuration_default_version');
        }

        return $this->render('Admin/configuration/default_version.html.twig', [
            'defaultVersionPn' => $this->configurationRepository->getDefaultVersionPn(),
            'allowedVersions' => Configuration::ALLOWED_VERSIONS_PN,
            'sessionVersionPn' => $this->dataUserSession->versionPn(),
        ]);
    }
}
