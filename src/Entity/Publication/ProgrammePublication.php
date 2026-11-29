<?php

declare(strict_types=1);

namespace App\Entity\Publication;

use App\Entity\Departement;
use App\Entity\PdfDocument;
use App\Entity\Version;
use App\Publication\Enum\PdfOfficialStatus;
use App\Publication\Enum\PublicationStatus;
use App\Repository\Publication\ProgrammePublicationRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: ProgrammePublicationRepository::class)]
#[ORM\Table(name: 'publication_programme')]
#[ORM\UniqueConstraint(name: 'uniq_pub_dept_annee_rev', columns: ['departement_id', 'version_annee', 'revision'])]
#[ORM\Index(name: 'idx_pub_status_current', columns: ['status', 'is_current_for_version'])]
class ProgrammePublication
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Departement::class)]
    #[ORM\JoinColumn(nullable: false)]
    private Departement $departement;

    #[ORM\ManyToOne(targetEntity: Version::class)]
    #[ORM\JoinColumn(nullable: false)]
    private Version $version;

    #[ORM\Column(length: 64)]
    private string $specialiteSlug;

    #[ORM\Column]
    private int $versionAnnee;

    #[ORM\Column]
    private int $revision;

    #[ORM\Column(length: 30, enumType: PublicationStatus::class)]
    private PublicationStatus $status;

    #[ORM\Column(options: ['default' => false])]
    private bool $isCurrentForVersion = false;

    #[ORM\Column]
    private \DateTimeImmutable $generatedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $validatedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $withdrawnAt = null;

    #[ORM\Column(nullable: true)]
    private ?int $generatedByUserId = null;

    #[ORM\Column(nullable: true)]
    private ?int $validatedByUserId = null;

    #[ORM\Column(nullable: true)]
    private ?int $publishedByUserId = null;

    #[ORM\Column(nullable: true)]
    private ?int $withdrawnByUserId = null;

    #[ORM\Column]
    private int $firstAcademicYear;

    #[ORM\Column(nullable: true)]
    private ?int $lastAcademicYear = null;

    /**
     * @var array<int, array<string, mixed>>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $transitionRules = [];

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $regulatoryReference = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $officialSourceUrl = null;

    /**
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $availableFormats = [];

    /**
     * @var array<string, string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $filesChecksums = [];

    #[ORM\Column(length: 64)]
    private string $snapshotSha256;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $manifestSha256 = null;

    #[ORM\ManyToOne(targetEntity: PdfDocument::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?PdfDocument $pdfDocument = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $pdfRelativePath = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $pdfSha256 = null;

    #[ORM\Column(length: 30, enumType: PdfOfficialStatus::class)]
    private PdfOfficialStatus $pdfOfficialStatus = PdfOfficialStatus::NONE;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?self $supersedesPublication = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $withdrawalReason = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $lastErrorMessage = null;

    #[ORM\OneToOne(targetEntity: PublicationSnapshot::class, cascade: ['persist'])]
    #[ORM\JoinColumn(nullable: false)]
    private PublicationSnapshot $snapshot;

    /**
     * @var Collection<int, PublicationEvent>
     */
    #[ORM\OneToMany(mappedBy: 'publication', targetEntity: PublicationEvent::class, cascade: ['persist'])]
    #[ORM\OrderBy(['occurredAt' => 'DESC'])]
    private Collection $events;

    /**
     * @param array<int, array<string, mixed>> $transitionRules
     * @param list<string>                     $availableFormats
     */
    public function __construct(
        Departement $departement,
        Version $version,
        string $specialiteSlug,
        int $versionAnnee,
        int $revision,
        int $firstAcademicYear,
        ?int $lastAcademicYear,
        array $transitionRules,
        array $availableFormats,
        PublicationSnapshot $snapshot,
        ?int $generatedByUserId = null,
    ) {
        $this->id = Uuid::v7();
        $this->departement = $departement;
        $this->version = $version;
        $this->specialiteSlug = $specialiteSlug;
        $this->versionAnnee = $versionAnnee;
        $this->revision = $revision;
        $this->status = PublicationStatus::GENERATING;
        $this->generatedAt = new \DateTimeImmutable();
        $this->generatedByUserId = $generatedByUserId;
        $this->firstAcademicYear = $firstAcademicYear;
        $this->lastAcademicYear = $lastAcademicYear;
        $this->transitionRules = $transitionRules;
        $this->availableFormats = array_values($availableFormats);
        $this->snapshot = $snapshot;
        $this->snapshotSha256 = $snapshot->getPayloadSha256();
        $this->events = new ArrayCollection();
    }

    public function __toString(): string
    {
        return sprintf('%s %d (r%d)', strtoupper($this->specialiteSlug), $this->versionAnnee, $this->revision);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getDepartement(): Departement
    {
        return $this->departement;
    }

    public function getVersion(): Version
    {
        return $this->version;
    }

    public function getSpecialiteSlug(): string
    {
        return $this->specialiteSlug;
    }

    public function getVersionAnnee(): int
    {
        return $this->versionAnnee;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function getStatus(): PublicationStatus
    {
        return $this->status;
    }

    public function isCurrentForVersion(): bool
    {
        return $this->isCurrentForVersion;
    }

    public function getGeneratedAt(): \DateTimeImmutable
    {
        return $this->generatedAt;
    }

    public function getValidatedAt(): ?\DateTimeImmutable
    {
        return $this->validatedAt;
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function getWithdrawnAt(): ?\DateTimeImmutable
    {
        return $this->withdrawnAt;
    }

    public function getGeneratedByUserId(): ?int
    {
        return $this->generatedByUserId;
    }

    public function getValidatedByUserId(): ?int
    {
        return $this->validatedByUserId;
    }

    public function getPublishedByUserId(): ?int
    {
        return $this->publishedByUserId;
    }

    public function getWithdrawnByUserId(): ?int
    {
        return $this->withdrawnByUserId;
    }

    public function getFirstAcademicYear(): int
    {
        return $this->firstAcademicYear;
    }

    public function setFirstAcademicYear(int $firstAcademicYear): self
    {
        $this->firstAcademicYear = $firstAcademicYear;

        return $this;
    }

    public function getLastAcademicYear(): ?int
    {
        return $this->lastAcademicYear;
    }

    public function setLastAcademicYear(?int $lastAcademicYear): self
    {
        $this->lastAcademicYear = $lastAcademicYear;

        return $this;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getTransitionRules(): array
    {
        return $this->transitionRules;
    }

    public function getRegulatoryReference(): ?string
    {
        return $this->regulatoryReference;
    }

    public function setRegulatoryReference(?string $regulatoryReference): self
    {
        $this->regulatoryReference = $regulatoryReference;

        return $this;
    }

    public function getOfficialSourceUrl(): ?string
    {
        return $this->officialSourceUrl;
    }

    public function setOfficialSourceUrl(?string $officialSourceUrl): self
    {
        $this->officialSourceUrl = $officialSourceUrl;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getAvailableFormats(): array
    {
        return $this->availableFormats;
    }

    /**
     * @param list<string> $availableFormats
     */
    public function setAvailableFormats(array $availableFormats): self
    {
        $this->availableFormats = array_values($availableFormats);

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function getFilesChecksums(): array
    {
        return $this->filesChecksums;
    }

    /**
     * @param array<string, string> $filesChecksums
     */
    public function setFilesChecksums(array $filesChecksums): self
    {
        $this->filesChecksums = $filesChecksums;

        return $this;
    }

    public function getSnapshotSha256(): string
    {
        return $this->snapshotSha256;
    }

    public function getManifestSha256(): ?string
    {
        return $this->manifestSha256;
    }

    public function setManifestSha256(?string $manifestSha256): self
    {
        $this->manifestSha256 = $manifestSha256;

        return $this;
    }

    public function getPdfDocument(): ?PdfDocument
    {
        return $this->pdfDocument;
    }

    public function getPdfRelativePath(): ?string
    {
        return $this->pdfRelativePath;
    }

    public function getPdfSha256(): ?string
    {
        return $this->pdfSha256;
    }

    public function getPdfOfficialStatus(): PdfOfficialStatus
    {
        return $this->pdfOfficialStatus;
    }

    public function attachPdf(
        ?PdfDocument $pdfDocument,
        string $pdfRelativePath,
        string $pdfSha256,
        PdfOfficialStatus $pdfOfficialStatus,
    ): self {
        $this->pdfDocument = $pdfDocument;
        $this->pdfRelativePath = $pdfRelativePath;
        $this->pdfSha256 = $pdfSha256;
        $this->pdfOfficialStatus = $pdfOfficialStatus;

        return $this;
    }

    public function detachPdf(): self
    {
        $this->pdfDocument = null;
        $this->pdfRelativePath = null;
        $this->pdfSha256 = null;
        $this->pdfOfficialStatus = PdfOfficialStatus::NONE;

        return $this;
    }

    public function getSupersedesPublication(): ?self
    {
        return $this->supersedesPublication;
    }

    public function setSupersedesPublication(?self $supersedesPublication): self
    {
        $this->supersedesPublication = $supersedesPublication;

        return $this;
    }

    public function getWithdrawalReason(): ?string
    {
        return $this->withdrawalReason;
    }

    public function getLastErrorMessage(): ?string
    {
        return $this->lastErrorMessage;
    }

    public function getSnapshot(): PublicationSnapshot
    {
        return $this->snapshot;
    }

    /**
     * @return Collection<int, PublicationEvent>
     */
    public function getEvents(): Collection
    {
        return $this->events;
    }

    public function addEvent(PublicationEvent $event): self
    {
        if (!$this->events->contains($event)) {
            $this->events->add($event);
        }

        return $this;
    }

    /**
     * @param array<string, string> $filesChecksums
     */
    public function markGenerated(array $filesChecksums, ?string $manifestSha256): void
    {
        if ($this->status !== PublicationStatus::GENERATING && !$this->status->canTransitionTo(PublicationStatus::GENERATED)) {
            throw new \LogicException(sprintf('Transition invalide de %s vers generated.', $this->status->value));
        }

        $this->status = PublicationStatus::GENERATED;
        $this->filesChecksums = $filesChecksums;
        $this->manifestSha256 = $manifestSha256;
        $this->lastErrorMessage = null;
    }

    public function markGenerating(): void
    {
        if ($this->status !== PublicationStatus::GENERATING && !$this->status->canTransitionTo(PublicationStatus::GENERATING)) {
            throw new \LogicException(sprintf('Transition invalide de %s vers generating.', $this->status->value));
        }

        $this->status = PublicationStatus::GENERATING;
        $this->lastErrorMessage = null;
    }

    public function markError(string $errorMessage): void
    {
        if (!$this->status->canTransitionTo(PublicationStatus::ERROR) && $this->status !== PublicationStatus::ERROR) {
            throw new \LogicException(sprintf('Transition invalide de %s vers error.', $this->status->value));
        }

        $this->status = PublicationStatus::ERROR;
        $this->lastErrorMessage = $errorMessage;
    }

    public function markValidated(?int $userId): void
    {
        if (!$this->status->canTransitionTo(PublicationStatus::VALIDATED)) {
            throw new \LogicException(sprintf('Transition invalide de %s vers validated.', $this->status->value));
        }

        $this->status = PublicationStatus::VALIDATED;
        $this->validatedAt = new \DateTimeImmutable();
        $this->validatedByUserId = $userId;
        $this->lastErrorMessage = null;
    }

    public function markPublished(?int $userId): void
    {
        if (!$this->status->canTransitionTo(PublicationStatus::PUBLISHED)) {
            throw new \LogicException(sprintf('Transition invalide de %s vers published.', $this->status->value));
        }

        $this->status = PublicationStatus::PUBLISHED;
        $this->isCurrentForVersion = true;
        $this->publishedAt = $this->publishedAt ?? new \DateTimeImmutable();
        $this->publishedByUserId = $userId;
        $this->withdrawnAt = null;
        $this->withdrawnByUserId = null;
        $this->withdrawalReason = null;
    }

    public function markSuperseded(): void
    {
        if (!$this->status->canTransitionTo(PublicationStatus::SUPERSEDED)) {
            throw new \LogicException(sprintf('Transition invalide de %s vers superseded.', $this->status->value));
        }

        $this->status = PublicationStatus::SUPERSEDED;
        $this->isCurrentForVersion = false;
    }

    public function markWithdrawn(string $reason, ?int $userId): void
    {
        if (!$this->status->canTransitionTo(PublicationStatus::WITHDRAWN)) {
            throw new \LogicException(sprintf('Transition invalide de %s vers withdrawn.', $this->status->value));
        }

        $this->status = PublicationStatus::WITHDRAWN;
        $this->isCurrentForVersion = false;
        $this->withdrawnAt = new \DateTimeImmutable();
        $this->withdrawnByUserId = $userId;
        $this->withdrawalReason = $reason;
    }
}
