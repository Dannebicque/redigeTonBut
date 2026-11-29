<?php


namespace App\DTO;


use App\Entity\Departement;
use App\Entity\Version;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use App\Controller\api\GetStructureSpecialite;
use Symfony\Component\Serializer\Annotation\Groups;

#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/specialite/{specialite}/structure',
            controller: GetStructureSpecialite::class,
            read: false,
            write: false,
            defaults: ['_api_persist' => false],
            name: 'get_structure_by_specialite',
            openapi: new OpenApiOperation(
                summary: 'Structure (détail horaire et semestres) d\'une spécialité pour une version',
                parameters: [
                    new OpenApiParameter(
                        name: 'specialite',
                        in: 'path',
                        description: 'Spécialité (sigle du département)',
                        required: true,
                        schema: ['type' => 'string'],
                    ),
                    new OpenApiParameter(
                        name: 'annee',
                        in: 'query',
                        description: 'Année de la version (version active par défaut)',
                        required: false,
                        schema: ['type' => 'integer'],
                    ),
                ],
            ),
        ),
    ],
    normalizationContext: ['groups' => ['read:structure']],
)]
class StructureDepartement
{
    /** @var array<int, StructureSemestre> */
    private array $semestres = [];

    private Departement $departement;

    private Version $version;

    #[Groups(['read:structure'])]
    public float $nbHeuresRessourcesSae = 0;

    #[Groups(['read:structure'])]
    public float $pourcentageAdaptationLocale = 0;

    #[Groups(['read:structure'])]
    public float $nbHeuresEnseignementLocale = 0;

    #[Groups(['read:structure'])]
    public int $nbSemaines = 0;

    #[Groups(['read:structure'])]
    public int $nbSemainesConges = 0;

    #[Groups(['read:structure'])]
    public int $nbSemainesStageMin = 0;

    #[Groups(['read:structure'])]
    public int $nbSemainesStageMax = 0;

    #[Groups(['read:structure'])]
    public int $nbSemainesCoursProjet = 0;

    #[Groups(['read:structure'])]
    public float $nbHeuresProjet = 0;

    #[Groups(['read:structure'])]
    public float $nbHeuresCoursProjet = 0;

    #[Groups(['read:structure'])]
    public int $nbDemiJournees = 0;

    #[Groups(['read:structure'])]
    public float $dureeHebdo = 0;

    #[Groups(['read:structure'])]
    public float $nbMoyenneHeuresDemiJournee = 0;

    #[Groups(['read:structure'])]
    public float $nbHeuresCoursHebdo = 0;

    #[Groups(['read:structure'])]
    public float $nbHeuresHebdoProjet = 0;
    private float $totalAdaptationLocale = 0;

    private float $totalTp = 0;

    public function setVersion(Version $version): void
    {
        $this->version = $version;
        $this->departement = $version->getDepartement();
    }

    public function addSemestre(StructureSemestre $semestre): void
    {
        $this->nbHeuresRessourcesSae += $semestre->nbHeuresRessourcesSae;
        $this->totalAdaptationLocale += $semestre->nbHeuresEnseignementLocale;
        $this->nbHeuresEnseignementLocale += $semestre->nbHeuresEnseignementLocale;

        $this->nbSemaines += $semestre->nbSemaines;
        $this->nbSemainesConges += $semestre->nbSemainesConges;
        $this->nbSemainesStageMin += $semestre->nbSemainesStageMin;
        $this->nbSemainesStageMax += $semestre->nbSemainesStageMax;
        $this->nbSemainesCoursProjet += $semestre->nbSemainesCoursProjet;
        $this->nbHeuresProjet += $semestre->nbHeuresProjet;
        $this->nbHeuresCoursProjet += $semestre->nbHeuresCoursProjet;
        $this->nbDemiJournees += (int) round($semestre->nbDemiJournees);
        $this->dureeHebdo += $semestre->dureeHebdo;
        $this->nbMoyenneHeuresDemiJournee += $semestre->nbMoyenneHeuresDemiJournee;
        $this->nbHeuresCoursHebdo += $semestre->nbHeuresCoursHebdo;
        $this->nbHeuresHebdoProjet += $semestre->nbHeuresHebdoProjet;
        $this->totalTp += $semestre->nbHeuresTpLocale + $semestre->nbHeuresTpNational;
        $this->semestres[$semestre->getOrdreLmd()] = $semestre;
    }

    #[ApiProperty(identifier: true)]
    #[Groups(['read:structure'])]
    public function getSpecialite(): ?string
    {
        return $this->departement->getSigle();
    }

    #[Groups(['read:structure'])]
    public function getAnnee(): ?int
    {
        return $this->version->getAnnee();
    }

    #[Groups(['read:structure'])]
    public function getVersionLibelle(): ?string
    {
        return $this->version->getLibelle();
    }

    /**
     * @return StructureSemestre[]
     */
    #[Groups(['read:structure'])]
    public function getSemestres(): array
    {
        return array_values($this->semestres);
    }

    #[Groups(['read:structure'])]
    public function getMoyenneAdaptationLocale(): float
    {
        return $this->nbHeuresEnseignementLocale / $this->departement->getNbHeuresDiplome() * 100;
    }

    public function getJson(): array
    {
        $nbHeuresTp = $this->departement->isTertiaire() ? Tertiaire::NB_HEURES_TP : Secondaire::NB_HEURES_TP;


        return [
            'nbHeuresRessourcesSae' => round($this->nbHeuresRessourcesSae, 2),
            'totalPourcentageAdaptationLocale' => round($this->getMoyenneAdaptationLocale(), 2),
            'nbHeuresEnseignementLocale' => round($this->nbHeuresEnseignementLocale, 2),
            'totalAdaptationLocale' => round($this->totalAdaptationLocale, 2),

            'nbSemaines' => $this->nbSemaines,
            'totalTp' => round($this->totalTp, 2),
            'ecartTotalTp' => round($nbHeuresTp - $this->totalTp, 2),
            'nbSemainesConges' => $this->nbSemainesConges,
            'nbSemainesStageMin' => $this->nbSemainesStageMin,
            'nbSemainesStageMax' => $this->nbSemainesStageMax,
            'nbSemainesCoursProjet' => $this->nbSemainesCoursProjet,
            'nbHeuresProjet' => round($this->nbHeuresProjet, 2),
            'nbHeuresCoursProjet' => round($this->nbHeuresCoursProjet, 2),
            'nbDemiJournees' => $this->nbDemiJournees,
            'dureeHebdo' => round($this->dureeHebdo, 2),
            'nbMoyenneHeuresDemiJournee' => round($this->nbMoyenneHeuresDemiJournee, 2),
            'nbHeuresCoursHebdo' => round($this->nbHeuresCoursHebdo, 2),
            'nbHeuresHebdoProjet' => round($this->nbHeuresHebdoProjet, 2),
            'ecart' => round($this->departement->getNbHeuresDiplome() - $this->nbHeuresRessourcesSae, 2),
            'ecartProjet' => round(Caracteristique::NB_HEURES_PROJET - $this->nbHeuresProjet, 2),
        ];
    }
}
