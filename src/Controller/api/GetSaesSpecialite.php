<?php

namespace App\Controller\api;

use App\Repository\ApcSaeRepository;
use App\Repository\DepartementRepository;
use App\Repository\VersionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class GetSaesSpecialite extends AbstractController
{
    private ApcSaeRepository $apcSaeRepository;
    private DepartementRepository $departementRepository;
    private VersionRepository $versionRepository;

    public function __construct(
        ApcSaeRepository $apcSaeRepository,
        DepartementRepository $departementRepository,
        VersionRepository $versionRepository
    ) {
        $this->apcSaeRepository = $apcSaeRepository;
        $this->departementRepository = $departementRepository;
        $this->versionRepository = $versionRepository;
    }

    public function __invoke(Request $request, $data = null): array
    {
        $idDepartement = $request->attributes->get('specialite');
        $request->attributes->set('_api_uri_variables', ['specialite' => $idDepartement]);
        $anneeParam = $request->query->get('annee');
        $annee = $anneeParam !== null ? (int)$anneeParam : null;

        $departement = $this->departementRepository->findOneBy(['sigle' => $idDepartement]);
        if ($departement === null) {
            throw new NotFoundHttpException('Spécialité inconnue');
        }

        if ($annee !== null) {
            $version = $this->versionRepository->findOneByAnneeAndDepartement($departement, $annee);
            if ($version === null) {
                return [];
            }

            return $this->apcSaeRepository->findByVersion($version);
        }

        $version = $this->versionRepository->findOneBy(['departement' => $departement, 'actif' => true]);
        if ($version !== null) {
            return $this->apcSaeRepository->findByVersion($version);
        }

        return $this->apcSaeRepository->findBySigleVersion($departement->getSigle());
    }
}
