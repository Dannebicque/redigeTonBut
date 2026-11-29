<?php

namespace App\Controller\api;

use App\Repository\ApcComptenceRepository;
use App\Repository\DepartementRepository;
use App\Repository\VersionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class GetCompetenceSpecialite extends AbstractController
{
    private ApcComptenceRepository $apcComptenceRepository;
    private DepartementRepository $departementRepository;
    private VersionRepository $versionRepository;

    public function __construct(
        ApcComptenceRepository $apcComptenceRepository,
        DepartementRepository $departementRepository,
        VersionRepository $versionRepository
    ) {
        $this->apcComptenceRepository = $apcComptenceRepository;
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

            return $this->apcComptenceRepository->findByVersion($version);
        }

        $version = $this->versionRepository->findOneBy(['departement' => $departement, 'actif' => true]);
        if ($version !== null) {
            return $this->apcComptenceRepository->findByVersion($version);
        }

        return $this->apcComptenceRepository->findBySigleVersion($departement->getSigle());
    }
}
