<?php

namespace App\Controller\api;

use App\Repository\ApcRessourceRepository;
use App\Repository\DepartementRepository;
use App\Repository\VersionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class GetRessourcesSpecialite extends AbstractController
{
    private ApcRessourceRepository $apcRessourceRepository;
    private DepartementRepository $departementRepository;
    private VersionRepository $versionRepository;

    public function __construct(
        ApcRessourceRepository $apcRessourceRepository,
        DepartementRepository $departementRepository,
        VersionRepository $versionRepository
    ) {
        $this->apcRessourceRepository = $apcRessourceRepository;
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

            return $this->apcRessourceRepository->findByVersion($version);
        }

        $version = $this->versionRepository->findOneBy(['departement' => $departement, 'actif' => true]);
        if ($version !== null) {
            return $this->apcRessourceRepository->findByVersion($version);
        }

        return $this->apcRessourceRepository->findBySigleVersion($departement->getSigle());
    }
}
