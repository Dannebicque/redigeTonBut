<?php

declare(strict_types=1);

namespace App\Publication\Dto;

/**
 * Représentation canonique normalisée d'un programme national figé dans un snapshot.
 */
final class PublishedProgrammeDto
{
    public const string SCHEMA_VERSION = '1.0.0';

    /**
     * @param array<string, mixed>              $specialite
     * @param list<array<string, mixed>>        $parcours
     * @param list<array<string, mixed>>        $competences
     * @param list<array<string, mixed>>        $annees
     * @param list<array<string, mixed>>        $semestres
     * @param list<array<string, mixed>>        $ressources
     * @param list<array<string, mixed>>        $saes
     */
    public function __construct(
        public readonly string $schemaVersion,
        public readonly string $id,
        public readonly array $specialite,
        public readonly array $parcours,
        public readonly array $competences,
        public readonly array $annees,
        public readonly array $semestres,
        public readonly array $ressources,
        public readonly array $saes,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            schemaVersion: (string) ($data['schema_version'] ?? self::SCHEMA_VERSION),
            id: (string) ($data['id'] ?? ''),
            specialite: is_array($data['specialite'] ?? null) ? $data['specialite'] : [],
            parcours: array_values(is_array($data['parcours'] ?? null) ? $data['parcours'] : []),
            competences: array_values(is_array($data['competences'] ?? null) ? $data['competences'] : []),
            annees: array_values(is_array($data['annees'] ?? null) ? $data['annees'] : []),
            semestres: array_values(is_array($data['semestres'] ?? null) ? $data['semestres'] : []),
            ressources: array_values(is_array($data['ressources'] ?? null) ? $data['ressources'] : []),
            saes: array_values(is_array($data['saes'] ?? null) ? $data['saes'] : []),
        );
    }

    /**
     * Payload canonique stocké dans `PublicationSnapshot::$payloadJson`.
     *
     * @return array<string, mixed>
     */
    public function toSnapshotArray(): array
    {
        return [
            'schema_version' => $this->schemaVersion,
            'id' => $this->id,
            'specialite' => $this->specialite,
            'parcours' => $this->parcours,
            'competences' => $this->competences,
            'annees' => $this->annees,
            'semestres' => $this->semestres,
            'ressources' => $this->ressources,
            'saes' => $this->saes,
        ];
    }

    public function toCanonicalJson(): string
    {
        return self::encodeJson($this->toSnapshotArray(), false);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function encodeJson(array $payload, bool $pretty = true): string
    {
        $normalized = self::preserveEmptyAssociativeObjects($payload);
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        return json_encode($normalized, $flags);
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private static function preserveEmptyAssociativeObjects(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($key === 'ects_par_parcours' && is_array($value) && $value === []) {
                $data[$key] = new \stdClass();
            } elseif (is_array($value)) {
                $data[$key] = self::preserveEmptyAssociativeObjects($value);
            }
        }

        return $data;
    }

    /**
     * Payload complet exporté dans `{slug}/{annee}/programme.json`.
     *
     * @param array<string, mixed> $publicationMeta
     *
     * @return array<string, mixed>
     */
    public function toPublicProgrammeArray(string $publicBaseUrl, array $publicationMeta): array
    {
        return [
            '$schema' => rtrim($publicBaseUrl, '/') . '/schemas/programme.schema.json',
            'schema_version' => $this->schemaVersion,
            'id' => $this->id,
            'publication' => $publicationMeta,
            'specialite' => $this->specialite,
            'parcours' => $this->parcours,
            'competences' => $this->competences,
            'annees' => $this->annees,
            'semestres' => $this->semestres,
            'ressources' => $this->ressources,
            'saes' => $this->saes,
        ];
    }

    /**
     * @param array<string, mixed> $publicationMeta
     *
     * @return array<string, mixed>
     */
    public function toCompetencesPayload(array $publicationMeta): array
    {
        return [
            'schema_version' => $this->schemaVersion,
            'programme_id' => $this->id,
            'publication' => $publicationMeta,
            'specialite' => $this->specialiteSummary(),
            'competences' => $this->competences,
        ];
    }

    /**
     * @param array<string, mixed> $publicationMeta
     *
     * @return array<string, mixed>
     */
    public function toParcoursPayload(array $publicationMeta): array
    {
        return [
            'schema_version' => $this->schemaVersion,
            'programme_id' => $this->id,
            'publication' => $publicationMeta,
            'specialite' => $this->specialiteSummary(),
            'parcours' => $this->parcours,
        ];
    }

    /**
     * @param array<string, mixed> $publicationMeta
     *
     * @return array<string, mixed>
     */
    public function toStructurePayload(array $publicationMeta): array
    {
        return [
            'schema_version' => $this->schemaVersion,
            'programme_id' => $this->id,
            'publication' => $publicationMeta,
            'specialite' => $this->specialiteSummary(),
            'caracteristiques_diplome' => $this->specialite['caracteristiques_diplome'] ?? [],
            'annees' => $this->annees,
            'semestres' => $this->semestres,
        ];
    }

    /**
     * @param array<string, mixed> $publicationMeta
     *
     * @return array<string, mixed>
     */
    public function toRessourcesPayload(array $publicationMeta): array
    {
        return [
            'schema_version' => $this->schemaVersion,
            'programme_id' => $this->id,
            'publication' => $publicationMeta,
            'specialite' => $this->specialiteSummary(),
            'ressources' => $this->ressources,
        ];
    }

    /**
     * @param array<string, mixed> $publicationMeta
     *
     * @return array<string, mixed>
     */
    public function toSaesPayload(array $publicationMeta): array
    {
        return [
            'schema_version' => $this->schemaVersion,
            'programme_id' => $this->id,
            'publication' => $publicationMeta,
            'specialite' => $this->specialiteSummary(),
            'saes' => $this->saes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function specialiteSummary(): array
    {
        return [
            'id' => $this->specialite['id'] ?? null,
            'slug' => $this->specialite['slug'] ?? null,
            'primary_slug' => $this->specialite['primary_slug'] ?? null,
            'aliases' => $this->specialite['aliases'] ?? [],
            'sigle' => $this->specialite['sigle'] ?? null,
            'libelle' => $this->specialite['libelle'] ?? null,
            'version_annee' => $this->specialite['version_annee'] ?? null,
            'version_libelle' => $this->specialite['version_libelle'] ?? null,
        ];
    }
}
