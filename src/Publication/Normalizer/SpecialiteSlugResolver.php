<?php

declare(strict_types=1);

namespace App\Publication\Normalizer;

use App\Entity\Departement;
use App\Repository\DepartementRepository;

/**
 * Résout les slugs canoniques par version, les sigles historiques et les alias bidirectionnels
 * pour les 24 spécialités du BUT (notamment GLT/MLT, GTE/MT2E, PEC/PACK, STID/SD, GCCP/GCGP, Info-Com/InfoCom).
 */
final class SpecialiteSlugResolver
{
    /**
     * Table des spécialités ayant changé de sigle ou d'écriture de slug entre PN 2021 et PN 2027.
     *
     * Clé = sigle actuel en base (normalisé en minuscules).
     *
     * @var array<string, array{
     *     primary_slug: string,
     *     sigle_2021: string,
     *     slug_2021: string,
     *     sigle_2027: string,
     *     slug_2027: string,
     *     aliases: list<string>,
     *     db_sigles: list<string>
     * }>
     */
    private const array RENAMED_SPECIALITES = [
        'mlt' => [
            'primary_slug' => 'mlt',
            'sigle_2021' => 'GLT',
            'slug_2021' => 'glt',
            'sigle_2027' => 'MLT',
            'slug_2027' => 'mlt',
            'aliases' => ['glt', 'mlt'],
            'db_sigles' => ['MLT', 'GLT'],
        ],
        'glt' => [
            'primary_slug' => 'mlt',
            'sigle_2021' => 'GLT',
            'slug_2021' => 'glt',
            'sigle_2027' => 'MLT',
            'slug_2027' => 'mlt',
            'aliases' => ['glt', 'mlt'],
            'db_sigles' => ['MLT', 'GLT'],
        ],
        'mt2e' => [
            'primary_slug' => 'mt2e',
            'sigle_2021' => 'GTE',
            'slug_2021' => 'gte',
            'sigle_2027' => 'MT2E',
            'slug_2027' => 'mt2e',
            'aliases' => ['gte', 'mt2e'],
            'db_sigles' => ['MT2E', 'GTE'],
        ],
        'gte' => [
            'primary_slug' => 'mt2e',
            'sigle_2021' => 'GTE',
            'slug_2021' => 'gte',
            'sigle_2027' => 'MT2E',
            'slug_2027' => 'mt2e',
            'aliases' => ['gte', 'mt2e'],
            'db_sigles' => ['MT2E', 'GTE'],
        ],
        'pack' => [
            'primary_slug' => 'pack',
            'sigle_2021' => 'PEC',
            'slug_2021' => 'pec',
            'sigle_2027' => 'PACK',
            'slug_2027' => 'pack',
            'aliases' => ['pec', 'pack'],
            'db_sigles' => ['PACK', 'PEC'],
        ],
        'pec' => [
            'primary_slug' => 'pack',
            'sigle_2021' => 'PEC',
            'slug_2021' => 'pec',
            'sigle_2027' => 'PACK',
            'slug_2027' => 'pack',
            'aliases' => ['pec', 'pack'],
            'db_sigles' => ['PACK', 'PEC'],
        ],
        'sd' => [
            'primary_slug' => 'sd',
            'sigle_2021' => 'STID',
            'slug_2021' => 'stid',
            'sigle_2027' => 'SD',
            'slug_2027' => 'sd',
            'aliases' => ['stid', 'sd'],
            'db_sigles' => ['SD', 'STID'],
        ],
        'stid' => [
            'primary_slug' => 'sd',
            'sigle_2021' => 'STID',
            'slug_2021' => 'stid',
            'sigle_2027' => 'SD',
            'slug_2027' => 'sd',
            'aliases' => ['stid', 'sd'],
            'db_sigles' => ['SD', 'STID'],
        ],
        'gcgp' => [
            'primary_slug' => 'gcgp',
            'sigle_2021' => 'GCCP',
            'slug_2021' => 'gccp',
            'sigle_2027' => 'GCGP',
            'slug_2027' => 'gcgp',
            'aliases' => ['gccp', 'gcgp'],
            'db_sigles' => ['GCGP', 'GCCP'],
        ],
        'gccp' => [
            'primary_slug' => 'gcgp',
            'sigle_2021' => 'GCCP',
            'slug_2021' => 'gccp',
            'sigle_2027' => 'GCGP',
            'slug_2027' => 'gcgp',
            'aliases' => ['gccp', 'gcgp'],
            'db_sigles' => ['GCGP', 'GCCP'],
        ],
        'info-com' => [
            'primary_slug' => 'info-com',
            'sigle_2021' => 'Info-Com',
            'slug_2021' => 'info-com',
            'sigle_2027' => 'Info-Com',
            'slug_2027' => 'info-com',
            'aliases' => ['info-com', 'infocom'],
            'db_sigles' => ['Info-Com', 'InfoCom', 'INFOCOM'],
        ],
        'infocom' => [
            'primary_slug' => 'info-com',
            'sigle_2021' => 'Info-Com',
            'slug_2021' => 'info-com',
            'sigle_2027' => 'Info-Com',
            'slug_2027' => 'info-com',
            'aliases' => ['info-com', 'infocom'],
            'db_sigles' => ['Info-Com', 'InfoCom', 'INFOCOM'],
        ],
    ];

    /**
     * Slug canonique pour une version donnée (ex. `glt` en 2021, `mlt` en 2027).
     */
    public function resolveCanonicalSlug(Departement|string $specialite, int $versionAnnee): string
    {
        $raw = $this->extractKey($specialite);
        if (isset(self::RENAMED_SPECIALITES[$raw])) {
            $entry = self::RENAMED_SPECIALITES[$raw];

            return $versionAnnee <= 2021 ? $entry['slug_2021'] : $entry['slug_2027'];
        }

        return $raw;
    }

    /**
     * Slug principal du hub spécialité (`/{slug}/`), aligné sur le sigle courant.
     */
    public function resolvePrimarySlug(Departement|string $specialite): string
    {
        $raw = $this->extractKey($specialite);
        if (isset(self::RENAMED_SPECIALITES[$raw])) {
            return self::RENAMED_SPECIALITES[$raw]['primary_slug'];
        }

        return $raw;
    }

    /**
     * Sigle officiel à afficher pour une version donnée (ex. `GLT` en 2021, `MLT` en 2027).
     */
    public function resolveVersionSigle(Departement|string $specialite, int $versionAnnee): string
    {
        $raw = $this->extractKey($specialite);
        if (isset(self::RENAMED_SPECIALITES[$raw])) {
            $entry = self::RENAMED_SPECIALITES[$raw];

            return $versionAnnee <= 2021 ? $entry['sigle_2021'] : $entry['sigle_2027'];
        }

        return $specialite instanceof Departement
            ? (string) $specialite->getSigle()
            : trim($specialite);
    }

    /**
     * Tous les alias de slug distincts du slug principal (ou du slug d'une version donnée).
     *
     * @return list<string>
     */
    public function getAliases(Departement|string $specialite, ?int $versionAnnee = null): array
    {
        $raw = $this->extractKey($specialite);
        if (!isset(self::RENAMED_SPECIALITES[$raw])) {
            return [];
        }

        $targetSlug = $versionAnnee === null
            ? $this->resolvePrimarySlug($specialite)
            : $this->resolveCanonicalSlug($specialite, $versionAnnee);

        $aliases = [];
        foreach (self::RENAMED_SPECIALITES[$raw]['aliases'] as $candidate) {
            if ($candidate !== $targetSlug && !in_array($candidate, $aliases, true)) {
                $aliases[] = $candidate;
            }
        }

        return $aliases;
    }

    /**
     * Tous les sigles/slugs reconnus pour cette spécialité (toutes versions confondues).
     *
     * @return list<string>
     */
    public function getAllKnownSlugs(Departement|string $specialite): array
    {
        $raw = $this->extractKey($specialite);
        if (isset(self::RENAMED_SPECIALITES[$raw])) {
            return self::RENAMED_SPECIALITES[$raw]['aliases'];
        }

        return [$raw];
    }

    /**
     * Recherche un Departement par sigle exact, slug ou alias historique.
     */
    public function findDepartement(DepartementRepository $repository, string $identifier): ?Departement
    {
        $normalized = $this->normalizeSlug($identifier);
        $candidates = [$identifier, strtoupper($normalized)];

        if (isset(self::RENAMED_SPECIALITES[$normalized])) {
            foreach (self::RENAMED_SPECIALITES[$normalized]['db_sigles'] as $sigle) {
                $candidates[] = $sigle;
            }
        }

        foreach (array_unique($candidates) as $candidate) {
            $dept = $repository->findOneBy(['sigle' => $candidate]);
            if ($dept instanceof Departement) {
                return $dept;
            }
        }

        foreach ($repository->findAll() as $dept) {
            if ($this->normalizeSlug((string) $dept->getSigle()) === $normalized) {
                return $dept;
            }
        }

        return null;
    }

    private function extractKey(Departement|string $specialite): string
    {
        $raw = $specialite instanceof Departement
            ? (string) $specialite->getSigle()
            : $specialite;

        return $this->normalizeSlug($raw);
    }

    private function normalizeSlug(string $value): string
    {
        $trimmed = mb_strtolower(trim($value));
        $ascii = str_replace(['é', 'è', 'ê', 'à', 'ç', ' '], ['e', 'e', 'e', 'a', 'c', '-'], $trimmed);
        $cleaned = preg_replace('/[^a-z0-9\-]+/', '-', $ascii) ?? $ascii;

        return trim($cleaned, '-');
    }
}
