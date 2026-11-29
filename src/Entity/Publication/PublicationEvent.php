<?php

declare(strict_types=1);

namespace App\Entity\Publication;

use App\Repository\Publication\PublicationEventRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: PublicationEventRepository::class)]
#[ORM\Table(name: 'publication_event')]
#[ORM\Index(name: 'idx_pub_event_pub_date', columns: ['publication_id', 'occurred_at'])]
class PublicationEvent
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: ProgrammePublication::class, inversedBy: 'events')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ProgrammePublication $publication;

    #[ORM\Column(length: 50)]
    private string $action;

    #[ORM\Column(length: 30, nullable: true)]
    private ?string $previousStatus;

    #[ORM\Column(length: 30, nullable: true)]
    private ?string $newStatus;

    #[ORM\Column(nullable: true)]
    private ?int $actorUserId;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $actorEmailSnapshot;

    #[ORM\Column]
    private \DateTimeImmutable $occurredAt;

    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $context;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $errorMessage;

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        ProgrammePublication $publication,
        string $action,
        ?string $previousStatus,
        ?string $newStatus,
        ?int $actorUserId,
        ?string $actorEmailSnapshot,
        array $context = [],
        ?string $errorMessage = null,
    ) {
        $this->id = Uuid::v7();
        $this->publication = $publication;
        $this->action = $action;
        $this->previousStatus = $previousStatus;
        $this->newStatus = $newStatus;
        $this->actorUserId = $actorUserId;
        $this->actorEmailSnapshot = $actorEmailSnapshot;
        $this->occurredAt = new \DateTimeImmutable();
        $this->context = $context;
        $this->errorMessage = $errorMessage;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getPublication(): ProgrammePublication
    {
        return $this->publication;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getPreviousStatus(): ?string
    {
        return $this->previousStatus;
    }

    public function getNewStatus(): ?string
    {
        return $this->newStatus;
    }

    public function getActorUserId(): ?int
    {
        return $this->actorUserId;
    }

    public function getActorEmailSnapshot(): ?string
    {
        return $this->actorEmailSnapshot;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    /**
     * @return array<string, mixed>
     */
    public function getContext(): array
    {
        return $this->context;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }
}
