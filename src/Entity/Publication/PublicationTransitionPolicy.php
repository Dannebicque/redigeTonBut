<?php

declare(strict_types=1);

namespace App\Entity\Publication;

use App\Repository\Publication\PublicationTransitionPolicyRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: PublicationTransitionPolicyRepository::class)]
#[ORM\Table(name: 'publication_transition_policy')]
#[ORM\UniqueConstraint(name: 'uniq_pub_transition_year_but', columns: ['academic_year', 'but_year'])]
class PublicationTransitionPolicy
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private int $academicYear;

    #[ORM\Column]
    private int $butYear;

    #[ORM\Column]
    private int $targetVersionAnnee;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $label = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $isActive = true;

    public function __construct(
        int $academicYear = 2027,
        int $butYear = 1,
        int $targetVersionAnnee = 2027,
        ?string $label = null,
        bool $isActive = true,
    ) {
        $this->academicYear = $academicYear;
        $this->butYear = $butYear;
        $this->targetVersionAnnee = $targetVersionAnnee;
        $this->label = $label;
        $this->isActive = $isActive;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAcademicYear(): int
    {
        return $this->academicYear;
    }

    public function setAcademicYear(int $academicYear): self
    {
        $this->academicYear = $academicYear;

        return $this;
    }

    public function getButYear(): int
    {
        return $this->butYear;
    }

    public function setButYear(int $butYear): self
    {
        $this->butYear = $butYear;

        return $this;
    }

    public function getTargetVersionAnnee(): int
    {
        return $this->targetVersionAnnee;
    }

    public function setTargetVersionAnnee(int $targetVersionAnnee): self
    {
        $this->targetVersionAnnee = $targetVersionAnnee;

        return $this;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(?string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): self
    {
        $this->isActive = $isActive;

        return $this;
    }
}
