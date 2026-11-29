<?php


namespace App\Classes\Tableau;

use App\DTO\VolumesHorairesSemestre;
use App\Entity\ApcParcours;
use App\Entity\Semestre;
use App\Entity\Departement;
use App\Repository\ApcRessourceParcoursRepository;
use App\Repository\ApcRessourceRepository;

class VolumesHoraires
{
    private array $semestres;

    private ?ApcParcours $parcours = null;

    private array $donneesSemestres;

    private ApcRessourceParcoursRepository $apcRessourceParcoursRepository;

    private ApcRessourceRepository $apcRessourceRepository;

    public function __construct(
        ApcRessourceParcoursRepository $apcRessourceParcoursRepository,
        ApcRessourceRepository $apcRessourceRepository
    ) {
        $this->apcRessourceParcoursRepository = $apcRessourceParcoursRepository;
        $this->apcRessourceRepository = $apcRessourceRepository;
    }

    public function setSemestres(array $semestres, ?ApcParcours $parcours = null): static
    {
        $this->semestres = $semestres;
        $this->parcours = $parcours;

        return $this;
    }

    /**
     * @return mixed[]
     */
    public function getDataJson(): array
    {
        $this->donneesSemestres = [];
        $json = [];
        /** @var Semestre $semestre */
        foreach ($this->semestres as $semestre)
        {
            $typeStructure = $semestre->getAnnee()->getVersion()->getDepartement()->getTypeStructure();
            $isCommon = $typeStructure !== Departement::TYPE3 && $semestre->getOrdreLmd() <= 2;

            if (!$this->parcours instanceof ApcParcours || $isCommon) {
                $ressources = $this->apcRessourceRepository->findBySemestre($semestre);
            } else {
                $ressources = $this->apcRessourceParcoursRepository->findBySemestre($semestre, $this->parcours);
            }

            $sem = new VolumesHorairesSemestre($semestre, $ressources);
            $this->donneesSemestres[$semestre->getOrdreLmd()] = $sem;
            $json[$semestre->getOrdreLmd()] = $sem->getJson();
        }

        return $json;
    }

    public function semestre(int $i): ?VolumesHorairesSemestre
    {
        if (array_key_exists($i, $this->donneesSemestres)) {
            return $this->donneesSemestres[$i];
        }

        return null;
    }
}
