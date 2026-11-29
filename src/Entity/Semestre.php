<?php
/*
 * Copyright (c) 2021. | David Annebicque | IUT de Troyes  - All Rights Reserved
 * @file /Users/davidannebicque/htdocs/intranetV3/src/Entity/Semestre.php
 * @author davidannebicque
 * @project intranetV3
 * @lastUpdate 09/05/2021 14:41
 */

namespace App\Entity;

use App\Entity\Traits\LifeCycleTrait;
use App\Repository\SemestreRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Annotation\Groups;

#[ORM\Entity(repositoryClass: SemestreRepository::class)]
#[ORM\HasLifecycleCallbacks]
class Semestre extends BaseEntity
{
    use LifeCycleTrait;

    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Groups(['read:ressource', 'read:sae'])]
    private ?string $libelle;

    #[ORM\Column(type: Types::INTEGER)]
    #[Groups(['read:ressource', 'read:sae'])]
    private int $ordreAnnee;
     //dans l'année
    #[ORM\Column(type: Types::INTEGER)]
    #[Groups(['read:ressource', 'read:sae'])]
    private int $ordreLmd;
     //dans le LMD
    #[ORM\ManyToOne(targetEntity: Semestre::class)]
    private ?Semestre $precedent;

    #[ORM\ManyToOne(targetEntity: Semestre::class)]
    private ?Semestre $suivant;

    #[ORM\ManyToOne(targetEntity: Annee::class, inversedBy: 'semestres')]
    #[Groups(['semestre'])]
    private ?Annee $annee;

    /**
     * @var Collection<int, ApcRessource>
     */
    #[ORM\OneToMany(mappedBy: 'semestre', targetEntity: ApcRessource::class)]
    #[ORM\OrderBy(['ordre' => 'ASC'])]
    private Collection $apcRessources;

    /**
     * @var Collection<int, ApcSae>
     */
    #[ORM\OneToMany(mappedBy: 'semestre', targetEntity: ApcSae::class)]
    private Collection $apcSaes;

    #[ORM\Column(type: Types::FLOAT)]
    private float $nbHeuresRessourceSae = 0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $pourcentageAdaptationLocale = 0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $nbHeuresProjet = 0;

    #[ORM\Column(type: Types::INTEGER)]
    private int $nbSemaineStageMin = 0;

    #[ORM\Column(type: Types::INTEGER)]
    private int $nbSemainesStageMax = 0;

    /**
     * @var Collection<int, ApcCompetenceSemestre>
     */
    #[ORM\OneToMany(mappedBy: 'semestre', targetEntity: ApcCompetenceSemestre::class)]
    private Collection $apcCompetenceSemestres;

    #[ORM\Column(type: Types::FLOAT)]
    private float $nbHeuresEnseignementSaeLocale = 0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $nbHeuresEnseignementLocale = 0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $nbHeuresEnseignementRessourceLocale = 0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $nbHeuresEnseignementRessourceNational = 0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $nbSemaines = 20;

    #[ORM\Column(type: Types::FLOAT)]
    private float $nbSemainesConges = 3;

    #[ORM\Column(type: Types::FLOAT)]
    private float $nbDemiJournees = 9;

    #[ORM\Column(type: Types::FLOAT)]
    private float $vhNbHeuresEnseignementSae = 0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $vhNbHeuresEnseignementSaeRessource = 0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $vhNbHeuresDontTpSaeRessource = 0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $vhNbHeuresProjetTutore = 0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $nbHeuresTpNational = 0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $nbHeuresTpLocale = 0;

    #[ORM\ManyToOne(targetEntity: ApcParcours::class, inversedBy: 'semestres')]
    private ?ApcParcours $apcParcours = null;

    public function __construct()
    {
        $this->apcRessources = new ArrayCollection();
        $this->apcSaes = new ArrayCollection();
        $this->apcCompetenceSemestres = new ArrayCollection();
    }

    public function getLibelle(): ?string
    {
        return $this->libelle;
    }

    public function setLibelle(?string $libelle): void
    {
        $this->libelle = $libelle;
    }

    public function getOrdreAnnee(): ?int
    {
        return $this->ordreAnnee;
    }

    public function setOrdreAnnee(int $ordreAnnee = 1): void
    {
        $this->ordreAnnee = $ordreAnnee;
    }

    public function getOrdreLmd(): ?int
    {
        return $this->ordreLmd;
    }

    public function setOrdreLmd(int $ordreLmd): void
    {
        $this->ordreLmd = $ordreLmd;
    }


    public function getPrecedent(): ?self
    {
        return $this->precedent;
    }

    public function setPrecedent(?self $precedent): void
    {
        $this->precedent = $precedent;
    }

    public function getSuivant(): ?self
    {
        return $this->suivant;
    }

    public function setSuivant(?self $suivant): void
    {
        $this->suivant = $suivant;
    }

    public function __toString(): string
    {
        return $this->display();
    }

    public function display(): string
    {
        if ($this->getAnnee() instanceof Annee) {
            return $this->libelle . ' | ' . $this->getAnnee()->getLibelle();
        }

        return $this->libelle;
    }

    public function getAnnee(): ?Annee
    {
        return $this->annee;
    }

    public function setAnnee(Annee $annee): void
    {
        $this->annee = $annee;
    }

    /**
     * @return Collection
     */
    public function getApcRessources(): Collection
    {
        return $this->apcRessources;
    }

    public function addApcRessource(ApcRessource $apcRessource): self
    {
        if (!$this->apcRessources->contains($apcRessource)) {
            $this->apcRessources[] = $apcRessource;
            $apcRessource->setSemestre($this);
        }

        return $this;
    }

    public function removeApcRessource(ApcRessource $apcRessource): self
    {
        // set the owning side to null (unless already changed)
        if ($this->apcRessources->removeElement($apcRessource) && $apcRessource->getSemestre() === $this) {
            $apcRessource->setSemestre(null);
        }

        return $this;
    }

    /**
     * @return Collection
     */
    public function getApcSaes(): Collection
    {
        return $this->apcSaes;
    }

    public function addApcSae(ApcSae $apcSae): self
    {
        if (!$this->apcSaes->contains($apcSae)) {
            $this->apcSaes[] = $apcSae;
            $apcSae->setSemestre($this);
        }

        return $this;
    }

    public function removeApcSae(ApcSae $apcSae): self
    {
        // set the owning side to null (unless already changed)
        if ($this->apcSaes->removeElement($apcSae) && $apcSae->getSemestre() === $this) {
            $apcSae->setSemestre(null);
        }

        return $this;
    }

    public function getNbHeuresRessourceSae(): float
    {
        return $this->nbHeuresRessourceSae;
    }

    public function setNbHeuresRessourceSae(float $nbHeuresRessourceSae): self
    {
        $this->nbHeuresRessourceSae = $nbHeuresRessourceSae;

        return $this;
    }

    public function getPourcentageAdaptationLocale(): float
    {
        return $this->pourcentageAdaptationLocale;
    }

    public function setPourcentageAdaptationLocale(float $pourcentageAdaptationLocale): self
    {
        $this->pourcentageAdaptationLocale = $pourcentageAdaptationLocale;

        return $this;
    }

    public function getNbHeuresProjet(): float
    {
        return $this->nbHeuresProjet;
    }

    public function setNbHeuresProjet(float $nbHeuresProjet): self
    {
        $this->nbHeuresProjet = $nbHeuresProjet;

        return $this;
    }

    public function getNbSemaineStageMin(): int
    {
        return $this->nbSemaineStageMin;
    }

    public function setNbSemaineStageMin(int $nbSemaineStageMin): self
    {
        $this->nbSemaineStageMin = $nbSemaineStageMin;

        return $this;
    }

    public function getNbSemainesStageMax(): int
    {
        return $this->nbSemainesStageMax;
    }

    public function setNbSemainesStageMax(int $nbSemainesStageMax): self
    {
        $this->nbSemainesStageMax = $nbSemainesStageMax;

        return $this;
    }

    /**
     * @return Collection
     */
    public function getApcCompetenceSemestres(): Collection
    {
        return $this->apcCompetenceSemestres;
    }

    public function addApcCompetenceSemestre(ApcCompetenceSemestre $apcCompetenceSemestre): self
    {
        if (!$this->apcCompetenceSemestres->contains($apcCompetenceSemestre)) {
            $this->apcCompetenceSemestres[] = $apcCompetenceSemestre;
            $apcCompetenceSemestre->setSemestre($this);
        }

        return $this;
    }

    public function removeApcCompetenceSemestre(ApcCompetenceSemestre $apcCompetenceSemestre): self
    {
        // set the owning side to null (unless already changed)
        if ($this->apcCompetenceSemestres->removeElement($apcCompetenceSemestre) && $apcCompetenceSemestre->getSemestre() === $this) {
            $apcCompetenceSemestre->setSemestre(null);
        }

        return $this;
    }

    public function getVersion(): ?Version
    {
        return $this->getAnnee()?->getVersion();
    }

    public function getNbHeuresEnseignementSaeLocale(): float
    {
        return $this->nbHeuresEnseignementSaeLocale;
    }

    public function setNbHeuresEnseignementSaeLocale(float $nbHeuresEnseignementSaeLocale): self
    {
        $this->nbHeuresEnseignementSaeLocale = $nbHeuresEnseignementSaeLocale;

        return $this;
    }

    public function getNbHeuresEnseignementLocale(): float
    {
        return $this->nbHeuresEnseignementLocale;
    }

    public function setNbHeuresEnseignementLocale(float $nbHeuresEnseignementLocale): self
    {
        $this->nbHeuresEnseignementLocale = $nbHeuresEnseignementLocale;

        return $this;
    }

    public function getNbHeuresEnseignementRessourceLocale(): float
    {
        return $this->nbHeuresEnseignementRessourceLocale;
    }

    public function setNbHeuresEnseignementRessourceLocale(float $nbHeuresEnseignementRessourceLocale): self
    {
        $this->nbHeuresEnseignementRessourceLocale = $nbHeuresEnseignementRessourceLocale;

        return $this;
    }

    public function getNbHeuresEnseignementRessourceNational(): float
    {
        return $this->nbHeuresEnseignementRessourceNational;
    }

    public function setNbHeuresEnseignementRessourceNational(float $nbHeuresEnseignementRessourceNational): self
    {
        $this->nbHeuresEnseignementRessourceNational = $nbHeuresEnseignementRessourceNational;

        return $this;
    }

    public function getNbSemaines(): float
    {
        return $this->nbSemaines;
    }

    public function setNbSemaines(float $nbSemaines): self
    {
        $this->nbSemaines = $nbSemaines;

        return $this;
    }

    public function getNbSemainesConges(): float
    {
        return $this->nbSemainesConges;
    }

    public function setNbSemainesConges(float $nbSemainesConges): self
    {
        $this->nbSemainesConges = $nbSemainesConges;

        return $this;
    }

    public function getNbDemiJournees(): float
    {
        return $this->nbDemiJournees;
    }

    public function setNbDemiJournees(float $nbDemiJournees): self
    {
        $this->nbDemiJournees = $nbDemiJournees;

        return $this;
    }

    public function getVhNbHeuresEnseignementSae(): float
    {
        return $this->vhNbHeuresEnseignementSae;
    }

    public function setVhNbHeuresEnseignementSae(float $vhNbHeuresEnseignementSae): self
    {
        $this->vhNbHeuresEnseignementSae = $vhNbHeuresEnseignementSae;

        return $this;
    }

    public function getVhNbHeuresEnseignementSaeRessource(): float
    {
        return $this->vhNbHeuresEnseignementSaeRessource;
    }

    public function setVhNbHeuresEnseignementSaeRessource(float $vhNbHeuresEnseignementSaeRessource): self
    {
        $this->vhNbHeuresEnseignementSaeRessource = $vhNbHeuresEnseignementSaeRessource;

        return $this;
    }

    public function getVhNbHeuresDontTpSaeRessource(): float
    {
        return $this->vhNbHeuresDontTpSaeRessource;
    }

    public function setVhNbHeuresDontTpSaeRessource(float $vhNbHeuresDontTpSaeRessource): self
    {
        $this->vhNbHeuresDontTpSaeRessource = $vhNbHeuresDontTpSaeRessource;

        return $this;
    }

    public function getVhNbHeuresProjetTutore(): float
    {
        return $this->vhNbHeuresProjetTutore;
    }

    public function setVhNbHeuresProjetTutore(float $vhNbHeuresProjetTutore): self
    {
        $this->vhNbHeuresProjetTutore = $vhNbHeuresProjetTutore;

        return $this;
    }

    public function getNbHeuresTpNational(): float
    {
        return $this->nbHeuresTpNational;
    }

    public function setNbHeuresTpNational(float $nbHeuresTpNational): self
    {
        $this->nbHeuresTpNational = $nbHeuresTpNational;

        return $this;
    }

    public function getNbHeuresTpLocale(): float
    {
        return $this->nbHeuresTpLocale;
    }

    public function setNbHeuresTpLocale(float $nbHeuresTpLocale): self
    {
        $this->nbHeuresTpLocale = $nbHeuresTpLocale;

        return $this;
    }

    public function getApcParcours(): ?ApcParcours
    {
        return $this->apcParcours;
    }

    public function setApcParcours(?ApcParcours $apcParcours): self
    {
        $this->apcParcours = $apcParcours;

        return $this;
    }

    public function ordreAnneeXml(): ?int
    {
        return match ($this->ordreLmd) {
            1, 3, 5 => 1,
            2, 4, 6 => 2,
            default => null,
        };
    }

    public function canAcceptPrerequisFromSemestre(?Semestre $candSemestre): bool
    {
        if ($candSemestre === null) {
            return false;
        }

        if ($this === $candSemestre) {
            return true;
        }

        if ($this->getId() !== null && $candSemestre->getId() !== null && $this->getId() === $candSemestre->getId()) {
            return true;
        }

        // Même semestre (comparaison par niveau et ordre si les identifiants ne sont pas encore définis)
        if ($this->getOrdreLmd() === $candSemestre->getOrdreLmd()) {
            if ($this->getApcParcours() !== null && $candSemestre->getApcParcours() !== null) {
                if ($this->getApcParcours()->getId() !== null && $candSemestre->getApcParcours()->getId() !== null) {
                    if ($this->getApcParcours()->getId() !== $candSemestre->getApcParcours()->getId()) {
                        return false;
                    }
                } elseif ($this->getApcParcours() !== $candSemestre->getApcParcours()) {
                    return false;
                }
            }

            if ($this->getAnnee() !== null && $candSemestre->getAnnee() !== null) {
                if ($this->getAnnee()->getId() !== null && $candSemestre->getAnnee()->getId() !== null) {
                    return $this->getAnnee()->getId() === $candSemestre->getAnnee()->getId();
                }

                return $this->getAnnee() === $candSemestre->getAnnee();
            }

            return true;
        }

        // Semestre N-1 s'il est dans la même année / niveau
        if ($candSemestre->getOrdreLmd() === $this->getOrdreLmd() - 1) {
            if ($this->getAnnee() !== null && $candSemestre->getAnnee() !== null) {
                if ($this->getAnnee()->getId() !== null && $candSemestre->getAnnee()->getId() !== null) {
                    if ($this->getAnnee()->getId() !== $candSemestre->getAnnee()->getId()) {
                        return false;
                    }
                } elseif ($this->getAnnee() !== $candSemestre->getAnnee()) {
                    return false;
                }
            } elseif ($this->getOrdreAnnee() !== $candSemestre->getOrdreAnnee()) {
                return false;
            } elseif ((int)ceil($candSemestre->getOrdreLmd() / 2) !== (int)ceil($this->getOrdreLmd() / 2)) {
                return false;
            }

            if ($this->getApcParcours() !== null && $candSemestre->getApcParcours() !== null) {
                if ($this->getApcParcours()->getId() !== null && $candSemestre->getApcParcours()->getId() !== null) {
                    if ($this->getApcParcours()->getId() !== $candSemestre->getApcParcours()->getId()) {
                        return false;
                    }
                } elseif ($this->getApcParcours() !== $candSemestre->getApcParcours()) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }
}
