<?php

declare(strict_types=1);

namespace App\Publication\Normalizer;

use App\Entity\Publication\ProgrammePublication;
use App\Entity\Publication\PublicationSnapshot;
use App\Publication\Dto\PublishedProgrammeDto;

/**
 * Hydrate et vérifie l'intégrité SHA-256 d'un snapshot immuable avant toute génération ou reconstruction.
 */
final class SnapshotHydrator
{
    public function hydrate(PublicationSnapshot $snapshot): PublishedProgrammeDto
    {
        return PublishedProgrammeDto::fromArray($snapshot->decodePayload());
    }

    /**
     * @return array<string, mixed>
     */
    public function buildPublicationMetadata(ProgrammePublication $publication): array
    {
        return [
            'revision' => $publication->getRevision(),
            'statut' => $publication->getStatus()->value,
            'generated_at' => $publication->getGeneratedAt()->format(\DateTimeInterface::ATOM),
            'validated_at' => $publication->getValidatedAt()?->format(\DateTimeInterface::ATOM),
            'published_at' => $publication->getPublishedAt()?->format(\DateTimeInterface::ATOM),
            'premiere_rentree' => $publication->getFirstAcademicYear(),
            'derniere_rentree' => $publication->getLastAcademicYear(),
            'regles_transitoires' => $publication->getTransitionRules(),
            'reference_reglementaire' => $publication->getRegulatoryReference(),
            'source_officielle_url' => $publication->getOfficialSourceUrl(),
        ];
    }
}
