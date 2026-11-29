<?php

declare(strict_types=1);

namespace App\Entity\Publication;

use App\Repository\Publication\PublicationSnapshotRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: PublicationSnapshotRepository::class)]
#[ORM\Table(name: 'publication_snapshot')]
class PublicationSnapshot
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\Column(length: 20)]
    private string $schemaVersion;

    #[ORM\Column(type: Types::TEXT, length: 4294967295)]
    private string $payloadJson;

    #[ORM\Column(length: 64)]
    private string $payloadSha256;

    #[ORM\Column]
    private int $payloadBytes;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        string $schemaVersion,
        string $payloadJson,
    ) {
        $this->id = Uuid::v7();
        $this->schemaVersion = $schemaVersion;
        $this->payloadJson = $payloadJson;
        $this->payloadSha256 = hash('sha256', $payloadJson);
        $this->payloadBytes = strlen($payloadJson);
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getSchemaVersion(): string
    {
        return $this->schemaVersion;
    }

    public function getPayloadJson(): string
    {
        return $this->payloadJson;
    }

    public function getPayloadSha256(): string
    {
        return $this->payloadSha256;
    }

    public function getPayloadBytes(): int
    {
        return $this->payloadBytes;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function verifyIntegrity(): bool
    {
        return hash_equals($this->payloadSha256, hash('sha256', $this->payloadJson));
    }

    /**
     * @return array<string, mixed>
     */
    public function decodePayload(): array
    {
        if (!$this->verifyIntegrity()) {
            throw new \RuntimeException(sprintf('Intégrité compromise pour le snapshot %s.', (string) $this->id));
        }

        $decoded = json_decode($this->payloadJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \RuntimeException(sprintf('Le payload du snapshot %s n\'est pas un objet JSON valide.', (string) $this->id));
        }

        return $decoded;
    }
}
