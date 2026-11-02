<?php


namespace App\DTO;


use App\Entity\Semestre;
use App\Repository\ApcComptenceRepository;
use App\Repository\ApcRessourceRepository;
use App\Repository\ApcSaeRepository;
use Symfony\Component\Serializer\Annotation\Groups;

class StructureSemestre
{
    #[Groups(['read:structure'])]
    public float $nbHeuresRessourcesSae;

    #[Groups(['read:structure'])]
    public float $pourcentageAdaptationLocale;

    #[Groups(['read:structure'])]
    public float $nbSemaines;

    #[Groups(['read:structure'])]
    public float $nbSemainesConges;

    #[Groups(['read:structure'])]
    public int $nbSemainesStageMin;

    #[Groups(['read:structure'])]
    public int $nbSemainesStageMax;

    #[Groups(['read:structure'])]
    public int $nbSemainesCoursProjet;

    #[Groups(['read:structure'])]
    public float $nbHeuresProjet;

    #[Groups(['read:structure'])]
    public float $nbHeuresCoursProjet;

    #[Groups(['read:structure'])]
    public float $nbDemiJournees;

    #[Groups(['read:structure'])]
    public float $dureeHebdo;

    #[Groups(['read:structure'])]
    public float $nbMoyenneHeuresDemiJournee;

    #[Groups(['read:structure'])]
    public float $nbHeuresCoursHebdo;

    #[Groups(['read:structure'])]
    public float $nbHeuresHebdoProjet;

    #[Groups(['read:structure'])]
    public float $nbHeuresEnseignementLocale;

    #[Groups(['read:structure'])]
    public float $nbHeuresEnseignementSaeLocale;

    #[Groups(['read:structure'])]
    public float $nbHeuresEnseignementRessourceLocale;

    #[Groups(['read:structure'])]
    public float $nbHeuresEnseignementRessourceNational;

    #[Groups(['read:structure'])]
    public float $nbHeuresTpNational;

    #[Groups(['read:structure'])]
    public float $nbHeuresTpLocale;

    private Semestre $semestre;


    public function __construct(
        Semestre $semestre)
    {
        $this->semestre = $semestre;
        $this->nbHeuresRessourcesSae = $semestre->getNbHeuresRessourceSae();
        $this->pourcentageAdaptationLocale = ceil($semestre->getPourcentageAdaptationLocale());

        $this->nbHeuresEnseignementLocale = ceil($semestre->getNbHeuresEnseignementLocale());
        $this->nbHeuresEnseignementSaeLocale = $semestre->getNbHeuresEnseignementSaeLocale();
        $this->nbHeuresEnseignementRessourceLocale = $this->nbHeuresEnseignementLocale - $this->nbHeuresEnseignementSaeLocale;
        $this->nbHeuresEnseignementRessourceNational = $this->nbHeuresRessourcesSae - $this->nbHeuresEnseignementLocale;

        $this->nbHeuresTpLocale = $semestre->getNbHeuresTpLocale();
        $this->nbHeuresTpNational = $semestre->getNbHeuresTpNational();
        $this->nbSemaines = $semestre->getNbSemaines();
        $this->nbSemainesConges = $semestre->getNbSemainesConges();
        $this->nbSemainesStageMin = $semestre->getNbSemaineStageMin();
        $this->nbSemainesStageMax = $semestre->getNbSemainesStageMax();
        $this->nbSemainesCoursProjet = $this->nbSemaines - $this->nbSemainesConges - $this->nbSemainesStageMax;
        $this->nbHeuresProjet = $semestre->getNbHeuresProjet();
        $this->nbHeuresCoursProjet = $this->nbHeuresRessourcesSae + $this->nbHeuresProjet;
        $this->nbDemiJournees = $semestre->getNbDemiJournees();
        $this->dureeHebdo = $this->nbSemainesCoursProjet !== 0 ? $this->nbHeuresCoursProjet / $this->nbSemainesCoursProjet : 0;
        $this->nbMoyenneHeuresDemiJournee = $this->nbDemiJournees !== 0.0 ? $this->dureeHebdo / $this->nbDemiJournees : 0;
        $this->nbHeuresCoursHebdo = $this->nbSemainesCoursProjet !== 0 ? $this->nbHeuresRessourcesSae / $this->nbSemainesCoursProjet : 0;
        $this->nbHeuresHebdoProjet = $this->nbSemainesCoursProjet !== 0 ? $this->nbHeuresProjet / $this->nbSemainesCoursProjet : 0;
    }

    #[Groups(['read:structure'])]
    public function getOrdreLmd(): ?int
    {
        return $this->semestre->getOrdreLmd();
    }

    #[Groups(['read:structure'])]
    public function getLibelle(): ?string
    {
        return $this->semestre->getLibelle();
    }

    public function getJson(): array
    {
        return [
            'nbHeuresRessourcesSae' => round($this->nbHeuresRessourcesSae, 2),
            'pourcentageAdaptationLocale' => ceil($this->pourcentageAdaptationLocale),
            'nbHeuresEnseignementLocale' => ceil($this->nbHeuresEnseignementLocale),
            'nbHeuresEnseignementSaeLocale' => round($this->nbHeuresEnseignementSaeLocale, 2),
            'nbHeuresEnseignementRessourceLocale' => round($this->nbHeuresEnseignementRessourceLocale, 2),
            'nbHeuresEnseignementRessourceNational' => round($this->nbHeuresEnseignementRessourceNational, 2),
            'nbSemaines' => $this->nbSemaines,
            'nbSemainesConges' => $this->nbSemainesConges,
            'nbSemainesStageMin' => $this->nbSemainesStageMin,
            'nbSemainesStageMax' => $this->nbSemainesStageMax,
            'nbSemainesCoursProjet' => $this->nbSemainesCoursProjet,
            'nbHeuresProjet' => round($this->nbHeuresProjet, 2),
            'nbHeuresCoursProjet' => round($this->nbHeuresCoursProjet, 2),
            'nbDemiJournees' => $this->nbDemiJournees,
            'dureeHebdo' => round($this->dureeHebdo, 2),
            'nbMoyenneHeuresDemiJournee' => number_format($this->nbMoyenneHeuresDemiJournee, 2),
            'nbHeuresCoursHebdo' => round($this->nbHeuresCoursHebdo, 2),
            'nbHeuresHebdoProjet' => round($this->nbHeuresHebdoProjet, 2),
            'nbHeuresTpNational' => round($this->nbHeuresTpNational, 2),
            'nbHeuresTpLocale' => round($this->nbHeuresTpLocale, 2),

        ];
    }
}
