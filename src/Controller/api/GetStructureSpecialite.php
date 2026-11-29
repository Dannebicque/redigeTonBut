<?php

namespace App\Controller\api;

use App\Classes\Tableau\Structure;
use App\DTO\StructureDepartement;
use App\Repository\DepartementRepository;
use App\Repository\VersionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class GetStructureSpecialite extends AbstractController
{
    public function __construct(
        private readonly DepartementRepository $departementRepository,
        private readonly VersionRepository $versionRepository,
        private readonly Structure $structure
    ) {
    }

    public function __invoke(Request $request): StructureDepartement
    {
        $departement = $this->departementRepository->findOneBy(['sigle' => $request->attributes->get('specialite')]);
        if ($departement === null) {
            throw new NotFoundHttpException('Spécialité inconnue');
        }

        $annee = $request->query->get('annee');
        $version = $annee !== null
            ? $this->versionRepository->findOneByAnneeAndDepartement($departement, (int) $annee)
            : $departement->getVersionActive();

        if ($version === null) {
            throw new NotFoundHttpException('Version inconnue');
        }

        return $this->structure
            ->setVersion($version)
            ->setSemestres($version->getSemestres())
            ->getDataTableau()
            ->getDataDepartement();
    }
}
