<?php
/*
 * Copyright (c) 2021. | David Annebicque | IUT de Troyes  - All Rights Reserved
 * @file /Users/davidannebicque/htdocs/intranetV3/src/Entity/ApcRessource.php
 * @author davidannebicque
 * @project intranetV3
 * @lastUpdate 12/05/2021 15:22
 */

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use App\Entity\Traits\LifeCycleTrait;
use App\Repository\ApcRessourceRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\String\AbstractUnicodeString;
use Symfony\Component\String\Slugger\AsciiSlugger;
use App\Controller\api\GetRessourcesSpecialite;

#[ApiResource(
    operations: [
        new Get(),
        new GetCollection(),
        new GetCollection(
            uriTemplate: '/specialite/{specialite}/ressources',
            controller: GetRessourcesSpecialite::class,
            read: false,
            write: false,
            defaults: ['_api_persist' => false],
            name: 'get_ressources_by_specialite',
            openapi: new OpenApiOperation(
                parameters: [
                    new OpenApiParameter(
                        name: 'specialite',
                        in: 'path',
                        description: 'Spécialité (sigle du département)',
                        required: true,
                        schema: ['type' => 'string'],
                        style: 'simple',
                    ),
                    new OpenApiParameter(
                        name: 'annee',
                        in: 'query',
                        description: 'Année de la version',
                        required: false,
                        schema: ['type' => 'integer'],
                    ),
                ],
            ),
        ),
    ],
    normalizationContext: ['groups' => ['read:ressource']],
)]
#[ORM\Entity(repositoryClass: ApcRessourceRepository::class)]
#[ORM\HasLifecycleCallbacks]
class ApcRessource extends AbstractMatiere
{
    use LifeCycleTrait;

    public const string SOURCE = 'ressource';

    #[ORM\ManyToOne(targetEntity: Semestre::class, inversedBy: 'apcRessources')]
    #[Groups(['read:ressource'])]
    private ?Semestre $semestre;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['read:ressource'])]
    private ?string $motsCles = null;

    /**
     * @var Collection<int, ApcRessourceCompetence>
     */
    #[ORM\OneToMany(mappedBy: 'ressource', targetEntity: ApcRessourceCompetence::class, cascade: ['persist', 'remove'])]
    #[Groups(['read:ressource'])]
    private Collection $apcRessourceCompetences;

    /**
     * @var Collection<int, ApcRessourceApprentissageCritique>
     */
    #[ORM\OneToMany(mappedBy: 'ressource', targetEntity: ApcRessourceApprentissageCritique::class, cascade: ['persist', 'remove'])]
    #[Groups(['read:ressource'])]
    private Collection $apcRessourceApprentissageCritiques;

    /**
     * @var Collection<int, ApcSaeRessource>
     */
    #[ORM\OneToMany(mappedBy: 'ressource', targetEntity: ApcSaeRessource::class, cascade: ['persist', 'remove'])]
    private Collection $apcSaeRessources;

    /**
     * @var Collection<int, ApcRessourceParcours>
     */
    #[ORM\OneToMany(mappedBy: 'ressource', targetEntity: ApcRessourceParcours::class, cascade: ['persist', 'remove'], fetch: 'EAGER')]
    #[Groups(['read:ressource'])]
    private Collection $apcRessourceParcours;

    #[ORM\Column(type: Types::INTEGER)]
    #[Groups(['read:ressource'])]
    private ?int $ordre = 1;

    /**
     * @var Collection<int, ApcRessource>
     */
    #[ORM\ManyToMany(targetEntity: ApcRessource::class, inversedBy: 'apcRessources')]
    private Collection $ressourcesPreRequises;

    /**
     * @var Collection<int, ApcRessource>
     */
    #[ORM\ManyToMany(targetEntity: ApcRessource::class, mappedBy: 'ressourcesPreRequises')]
    private Collection $apcRessources;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $ficheAdaptationLocale = false;

    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    #[Groups(['read:ressource'])]
    private ?float $cmPreco = 0;

    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    #[Groups(['read:ressource'])]
    private ?float $tdPreco = 0;

    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    #[Groups(['read:ressource'])]
    private ?float $tpPreco = 0;

    #[ORM\Column]
    #[Groups(['read:ressource'])]
    private ?bool $isRessourceIA = false;

    #[ORM\Column]
    #[Groups(['read:ressource'])]
    private ?bool $isRessourceTEDS = false;

    #[ORM\Column]
    #[Groups(['read:ressource'])]
    private ?bool $isRessourcePpp = false;

    #[ORM\Column]
    #[Groups(['read:ressource'])]
    private ?bool $isRessourceExpression = false;

    #[ORM\Column]
    #[Groups(['read:ressource'])]
    private ?bool $isRessourceLve = false;

    public function __construct()
    {
        $this->apcRessourceCompetences = new ArrayCollection();
        $this->apcRessourceApprentissageCritiques = new ArrayCollection();
        $this->apcSaeRessources = new ArrayCollection();
        $this->apcRessourceParcours = new ArrayCollection();
        $this->ressourcesPreRequises = new ArrayCollection();
        $this->apcRessources = new ArrayCollection();
    }

    public function getSemestre(): ?Semestre
    {
        return $this->semestre;
    }

    public function setSemestre(?Semestre $semestre): self
    {
        $this->semestre = $semestre;

        return $this;
    }

    public function getMotsCles(): ?string
    {
        return $this->motsCles;
    }

    public function setMotsCles(?string $motsCles): self
    {
        $this->motsCles = $motsCles;

        return $this;
    }

    /**
     * @return Collection
     */
    public function getApcRessourceCompetences(): Collection
    {
        return $this->apcRessourceCompetences;
    }

    public function addApcRessourceCompetence(ApcRessourceCompetence $apcRessourceCompetence): self
    {
        if (!$this->apcRessourceCompetences->contains($apcRessourceCompetence)) {
            $this->apcRessourceCompetences[] = $apcRessourceCompetence;
            $apcRessourceCompetence->setRessource($this);
        }

        return $this;
    }

    public function removeApcRessourceCompetence(ApcRessourceCompetence $apcRessourceCompetence): self
    {
        // set the owning side to null (unless already changed)
        if ($this->apcRessourceCompetences->removeElement($apcRessourceCompetence) && $apcRessourceCompetence->getRessource() === $this) {
            $apcRessourceCompetence->setRessource(null);
        }

        return $this;
    }

    /**
     * @return Collection
     */
    public function getApcRessourceApprentissageCritiques(): Collection
    {
        return $this->apcRessourceApprentissageCritiques;
    }

    public function addApcRessourceApprentissageCritique(ApcRessourceApprentissageCritique $apcRessourceApprentissageCritique): self
    {
        if (!$this->apcRessourceApprentissageCritiques->contains($apcRessourceApprentissageCritique)) {
            $this->apcRessourceApprentissageCritiques[] = $apcRessourceApprentissageCritique;
            $apcRessourceApprentissageCritique->setRessource($this);
        }

        return $this;
    }

    public function removeApcRessourceApprentissageCritique(ApcRessourceApprentissageCritique $apcRessourceApprentissageCritique): self
    {
        // set the owning side to null (unless already changed)
        if ($this->apcRessourceApprentissageCritiques->removeElement($apcRessourceApprentissageCritique) && $apcRessourceApprentissageCritique->getRessource() === $this) {
            $apcRessourceApprentissageCritique->setRessource(null);
        }

        return $this;
    }

    public function getApcSaeRessources(): Collection
    {
        return $this->apcSaeRessources;
    }

    public function getApcSaeRessourcesOrdre(?ApcParcours $apcParcours = null): Collection|array
    {
        $saes = $this->apcSaeRessources;
        $t = [];
        $departementType = $apcParcours?->getVersion()?->getDepartement()?->getTypeStructure();
        foreach ($saes as $sae) {
            if ($departementType === Departement::TYPE3) {
                // Pour TYPE3, on trie par parcours puis ordre sans écraser les mêmes ordres entre parcours.
                $saeEntity = $sae->getSae();
                if (null === $saeEntity) {
                    continue;
                }

                $ordre = $saeEntity->getOrdre() ?? 0;
                $saeParcoursCollection = $saeEntity->getApcSaeParcours();

                if (count($saeParcoursCollection) === 0) {
                    if (!array_key_exists('', $t)) {
                        $t[''] = [];
                    }
                    if (!array_key_exists($ordre, $t[''])) {
                        $t[''][$ordre] = [];
                    }

                    $t[''][$ordre][] = $saeEntity;
                    continue;
                }

                foreach ($saeParcoursCollection as $saeParcours) {
                    $saeParcoursEntity = $saeParcours->getParcours();
                    if ($apcParcours !== null && $saeParcoursEntity?->getId() !== $apcParcours->getId()) {
                        continue;
                    }

                    $parcoursKey = $saeParcoursEntity?->getCode() ?? '';
                    if (!array_key_exists($parcoursKey, $t)) {
                        $t[$parcoursKey] = [];
                    }
                    if (!array_key_exists($ordre, $t[$parcoursKey])) {
                        $t[$parcoursKey][$ordre] = [];
                    }

                    $t[$parcoursKey][$ordre][] = $saeEntity;
                }
            } else {
                if ($sae->getSae()?->isGoodParcours($apcParcours)) {
                    $t[$sae->getSae()->getOrdre()] = $sae->getSae();
                }
            }
        }

        if ($departementType === Departement::TYPE3) {
            ksort($t);
            $flatten = [];
            foreach ($t as $saesParParcours) {
                ksort($saesParParcours);
                foreach ($saesParParcours as $saesByOrdre) {
                    foreach ($saesByOrdre as $saeEntity) {
                        $flatten[] = $saeEntity;
                    }
                }
            }

            return $flatten;
        }

        ksort($t);
        return $t;
    }

    public function addApcSaeRessource(ApcSaeRessource $apcSaeRessource): self
    {
        if (!$this->apcSaeRessources->contains($apcSaeRessource)) {
            $this->apcSaeRessources[] = $apcSaeRessource;
            $apcSaeRessource->setRessource($this);
        }

        return $this;
    }

    public function removeApcSaeRessource(ApcSaeRessource $apcSaeRessource): self
    {
        // set the owning side to null (unless already changed)
        if ($this->apcSaeRessources->removeElement($apcSaeRessource) && $apcSaeRessource->getRessource() === $this) {
            $apcSaeRessource->setRessource(null);
        }

        return $this;
    }


    /**
     * @return Collection
     */
    public function getCompetences(): Collection
    {
        $comptences = new ArrayCollection();

        foreach ($this->getApcRessourceCompetences() as $apcRessourceCompetence) {
            $comptences->add($apcRessourceCompetence->getCompetence());
        }

        return $comptences;
    }

    public function addCompetence(ApcCompetence $competence): self
    {
        $apcRessourceCompetence = new ApcRessourceCompetence($this, $competence);
        $this->addApcRessourceCompetence($apcRessourceCompetence);

        return $this;
    }

    public function removeCompetence(ApcCompetence $competence): self
    {
        foreach ($this->apcRessourceCompetences as $apcRessourceCompetence) {
            if ($apcRessourceCompetence->getCompetence() === $competence) {
                $this->apcRessourceCompetences->removeElement($apcRessourceCompetence);
            }
        }

        return $this;
    }

    public function getNiveau(): ?int
    {
        if (count($this->apcRessourceApprentissageCritiques) > 0) {
            $ac = $this->apcRessourceApprentissageCritiques[0]->getApprentissageCritique();

            return null !== $ac ? $ac->getNiveau()->getOrdre() : 0;
        }

        return null;
    }

    /**
     * @return Collection
     */
    public function getApcRessourceParcours(): Collection
    {
        return $this->apcRessourceParcours;
    }

    public function addApcRessourceParcour(ApcRessourceParcours $apcRessourceParcour): self
    {
        if (!$this->apcRessourceParcours->contains($apcRessourceParcour)) {
            $this->apcRessourceParcours[] = $apcRessourceParcour;
            $apcRessourceParcour->setRessource($this);
        }

        return $this;
    }

    public function removeApcRessourceParcour(ApcRessourceParcours $apcRessourceParcour): self
    {
        // set the owning side to null (unless already changed)
        if ($this->apcRessourceParcours->removeElement($apcRessourceParcour) && $apcRessourceParcour->getRessource() === $this) {
            $apcRessourceParcour->setRessource(null);
        }

        return $this;
    }

    public function getOrdre(): ?int
    {
        return $this->ordre;
    }

    public function setOrdre(int $ordre): self
    {
        $this->ordre = $ordre;

        return $this;
    }

    /**
     * @return Collection
     */
    public function getRessourcesPreRequises(): Collection
    {
        return $this->ressourcesPreRequises;
    }

    public function addRessourcesPreRequise(self $ressourcesPreRequise): self
    {
        if ($this === $ressourcesPreRequise || ($this->getId() !== null && $this->getId() === $ressourcesPreRequise->getId())) {
            return $this;
        }

        if (!$this->ressourcesPreRequises->contains($ressourcesPreRequise)) {
            $this->ressourcesPreRequises[] = $ressourcesPreRequise;
        }

        return $this;
    }

    public function removeRessourcesPreRequise(self $ressourcesPreRequise): self
    {
        $this->ressourcesPreRequises->removeElement($ressourcesPreRequise);

        return $this;
    }

    /**
     * @return Collection
     */
    public function getApcRessources(): Collection
    {
        return $this->apcRessources;
    }

    public function addApcRessource(self $apcRessource): self
    {
        if (!$this->apcRessources->contains($apcRessource)) {
            $this->apcRessources[] = $apcRessource;
            $apcRessource->addRessourcesPreRequise($this);
        }

        return $this;
    }

    public function removeApcRessource(self $apcRessource): self
    {
        if ($this->apcRessources->removeElement($apcRessource)) {
            $apcRessource->removeRessourcesPreRequise($this);
        }

        return $this;
    }

    public function getVersion(): ?Version
    {
        return $this->getSemestre()?->getAnnee()?->getVersion();
    }

    public function getFicheAdaptationLocale(): ?bool
    {
        return $this->ficheAdaptationLocale;
    }

    public function setficheAdaptationLocale(?bool $ficheAdaptationLocale): self
    {
        $this->ficheAdaptationLocale = $ficheAdaptationLocale;

        return $this;
    }

    public function getCmPreco(): ?float
    {
        return $this->cmPreco;
    }

    public function setCmPreco(?float $cmPreco): self
    {
        $this->cmPreco = $cmPreco;

        return $this;
    }

    public function getTdPreco(): ?float
    {
        return $this->tdPreco;
    }

    public function setTdPreco(?float $tdPreco): self
    {
        $this->tdPreco = $tdPreco;

        return $this;
    }

    public function getTpPreco(): ?float
    {
        return $this->tpPreco;
    }

    public function setTpPreco(?float $tpPreco): self
    {
        $this->tpPreco = $tpPreco;

        return $this;
    }

    public function getSlugName(): AbstractUnicodeString
    {
        $slugger = new AsciiSlugger();
        return $slugger->slug($this->getCodeMatiere());
    }

    public function isGoodParcours(?ApcParcours $apcParcours = null): bool
    {
        if (!$apcParcours instanceof ApcParcours) {
            return true;
        }

        if ($this->apcRessourceParcours->count() === 0) {
            //pas de parcours dans la SAE, donc tous les parcours
            return true;
        }

        foreach ($this->apcRessourceParcours as $apcRessourceParcours) {
            if ($apcRessourceParcours->getParcours()->getId() === $apcParcours->getId()) {
                return true;
            }
        }

        return false;
    }

    public function getRessourcesPreRequisesOrdre(Semestre $semestre, ?ApcParcours $apcParcours = null): array
    {
        $t = [];
        foreach ($this->ressourcesPreRequises as $ressource) {
            if ($ressource === $this || ($this->getId() !== null && $ressource->getId() !== null && $ressource->getId() === $this->getId())) {
                continue;
            }

            if (!$ressource->isGoodParcoursAndSemestre($semestre, $apcParcours)) {
                continue;
            }

            $t[] = $ressource;
        }

        usort($t, function (ApcRessource $a, ApcRessource $b): int {
            $semA = $a->getSemestre()?->getOrdreLmd() ?? 0;
            $semB = $b->getSemestre()?->getOrdreLmd() ?? 0;
            if ($semA !== $semB) {
                return $semA <=> $semB;
            }

            $ordA = $a->getOrdre() ?? 0;
            $ordB = $b->getOrdre() ?? 0;
            if ($ordA !== $ordB) {
                return $ordA <=> $ordB;
            }

            return strcmp((string)$a->getCodeMatiere(), (string)$b->getCodeMatiere());
        });

        return $t;
    }

    public function getRessourcesPreRequisesFiltrees(?ApcParcours $apcParcours = null): array
    {
        $currentSemestre = $this->getSemestre();
        if ($currentSemestre === null) {
            return [];
        }

        return $this->getRessourcesPreRequisesOrdre($currentSemestre, $apcParcours);
    }

    public function isGoodParcoursAndSemestre(Semestre $semestre, ?ApcParcours $apcParcours = null): bool
    {
        $prereqSemestre = $this->getSemestre();
        if ($prereqSemestre === null || !$semestre->canAcceptPrerequisFromSemestre($prereqSemestre)) {
            return false;
        }

        if ($apcParcours === null) {
            return true;
        }

        if ($this->apcRessourceParcours->count() === 0) {
            return true;
        }

        foreach ($this->apcRessourceParcours as $apcRessourceParcours) {
            if ($apcRessourceParcours->getParcours()?->getId() === $apcParcours->getId()) {
                return true;
            }
        }

        return false;
    }

    public function apcRessourceApprentissageCritiquesOrdre(?ApcParcours $apcParcours = null): Collection|array
    {
        $acs = $this->apcRessourceApprentissageCritiques;
        $t = [];
        foreach ($acs as $ac) {
            if ($ac->getApprentissageCritique()?->isGoodParcours($apcParcours)) {
                if (!array_key_exists($ac->getApprentissageCritique()->getCompetence()->getCouleur(), $t)) {
                    $t[$ac->getApprentissageCritique()->getCompetence()->getCouleur()] = [];
                }

                $t[$ac->getApprentissageCritique()->getCompetence()->getCouleur()][$ac->getApprentissageCritique()->getOrdre()] = $ac->getApprentissageCritique();
            }
        }

        ksort($t);
        foreach (array_keys($t) as $couleur) {
            ksort($t[$couleur]);
        }

        return $t;
    }

    public function isRessourceIA(): ?bool
    {
        return $this->isRessourceIA ?? false;
    }

    public function getIsRessourceIA(): ?bool
    {
        return $this->isRessourceIA();
    }

    public function setIsRessourceIA(bool $isRessourceIA): static
    {
        $this->isRessourceIA = $isRessourceIA;

        return $this;
    }

    public function isRessourceTEDS(): ?bool
    {
        return $this->isRessourceTEDS ?? false;
    }

    public function getIsRessourceTEDS(): ?bool
    {
        return $this->isRessourceTEDS();
    }

    public function setIsRessourceTEDS(bool $isRessourceTEDS): static
    {
        $this->isRessourceTEDS = $isRessourceTEDS;

        return $this;
    }

    public function isRessourcePpp(): ?bool
    {
        return $this->isRessourcePpp ?? false;
    }

    public function getIsRessourcePpp(): ?bool
    {
        return $this->isRessourcePpp();
    }

    public function setIsRessourcePpp(bool $isRessourcePpp): static
    {
        $this->isRessourcePpp = $isRessourcePpp;

        return $this;
    }

    public function isRessourceExpression(): ?bool
    {
        return $this->isRessourceExpression ?? false;
    }

    public function getIsRessourceExpression(): ?bool
    {
        return $this->isRessourceExpression();
    }

    public function setIsRessourceExpression(bool $isRessourceExpression): static
    {
        $this->isRessourceExpression = $isRessourceExpression;

        return $this;
    }

    public function isRessourceLve(): ?bool
    {
        return $this->isRessourceLve ?? false;
    }

    public function getIsRessourceLve(): ?bool
    {
        return $this->isRessourceLve();
    }

    public function setIsRessourceLve(bool $isRessourceLve): static
    {
        $this->isRessourceLve = $isRessourceLve;

        return $this;
    }
}
