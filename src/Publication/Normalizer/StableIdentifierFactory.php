<?php

declare(strict_types=1);

namespace App\Publication\Normalizer;

/**
 * Fabrique d'identifiants publics déterministes (URN et slugs URL) pour le référentiel ouvert.
 */
final class StableIdentifierFactory
{
    public function specialiteUrn(string $primarySlug): string
    {
        return sprintf('urn:orebut:specialite:%s', $this->sanitizeSegment($primarySlug));
    }

    public function programmeUrn(string $versionSlug, int $versionAnnee): string
    {
        return sprintf('urn:orebut:programme:%s:%d', $this->sanitizeSegment($versionSlug), $versionAnnee);
    }

    public function parcoursUrn(string $versionSlug, int $versionAnnee, string $parcoursKey): string
    {
        return sprintf(
            'urn:orebut:parcours:%s:%d:%s',
            $this->sanitizeSegment($versionSlug),
            $versionAnnee,
            $this->sanitizeSegment($parcoursKey, false)
        );
    }

    public function competenceUrn(string $versionSlug, int $versionAnnee, int $numero): string
    {
        return sprintf(
            'urn:orebut:competence:%s:%d:C%d',
            $this->sanitizeSegment($versionSlug),
            $versionAnnee,
            $numero
        );
    }

    public function composanteEssentielleUrn(string $versionSlug, int $versionAnnee, string $code): string
    {
        return sprintf(
            'urn:orebut:ce:%s:%d:%s',
            $this->sanitizeSegment($versionSlug),
            $versionAnnee,
            $this->sanitizeSegment($code, false)
        );
    }

    public function situationProfessionnelleUrn(string $versionSlug, int $versionAnnee, int $compNum, int $ordre): string
    {
        return sprintf(
            'urn:orebut:sp:%s:%d:C%d-%d',
            $this->sanitizeSegment($versionSlug),
            $versionAnnee,
            $compNum,
            $ordre
        );
    }

    public function niveauUrn(string $versionSlug, int $versionAnnee, int $compNum, int $anneeOrdre): string
    {
        return sprintf(
            'urn:orebut:niveau:%s:%d:C%d-BUT%d',
            $this->sanitizeSegment($versionSlug),
            $versionAnnee,
            $compNum,
            $anneeOrdre
        );
    }

    public function apprentissageCritiqueUrn(string $versionSlug, int $versionAnnee, string $code): string
    {
        return sprintf(
            'urn:orebut:ac:%s:%d:%s',
            $this->sanitizeSegment($versionSlug),
            $versionAnnee,
            $this->sanitizeSegment($code, false)
        );
    }

    public function anneeUrn(string $versionSlug, int $versionAnnee, int $ordre): string
    {
        return sprintf(
            'urn:orebut:annee:%s:%d:BUT%d',
            $this->sanitizeSegment($versionSlug),
            $versionAnnee,
            $ordre
        );
    }

    public function semestreCode(int $ordreLmd, ?string $parcoursCode = null): string
    {
        if ($parcoursCode !== null && $parcoursCode !== '') {
            return sprintf('%s-S%d', $this->sanitizeSegment($parcoursCode, false), $ordreLmd);
        }

        return sprintf('S%d', $ordreLmd);
    }

    public function semestreSlug(int $ordreLmd, ?string $parcoursCode = null): string
    {
        return strtolower($this->semestreCode($ordreLmd, $parcoursCode));
    }

    public function semestreUrn(string $versionSlug, int $versionAnnee, int $ordreLmd, ?string $parcoursCode = null): string
    {
        return sprintf(
            'urn:orebut:semestre:%s:%d:%s',
            $this->sanitizeSegment($versionSlug),
            $versionAnnee,
            $this->semestreCode($ordreLmd, $parcoursCode)
        );
    }

    public function ressourceUrn(
        string $versionSlug,
        int $versionAnnee,
        int $ordreLmd,
        string $codeMatiere,
        ?string $parcoursCode = null,
        ?int $collisionIndex = null,
    ): string {
        $scope = $this->semestreCode($ordreLmd, $parcoursCode);
        $codePart = $this->sanitizeSegment($codeMatiere, false);
        if ($collisionIndex !== null && $collisionIndex > 1) {
            $codePart .= '-' . $collisionIndex;
        }

        return sprintf(
            'urn:orebut:ressource:%s:%d:%s-%s',
            $this->sanitizeSegment($versionSlug),
            $versionAnnee,
            $scope,
            $codePart
        );
    }

    public function saeUrn(
        string $versionSlug,
        int $versionAnnee,
        int $ordreLmd,
        string $codeMatiere,
        ?string $parcoursCode = null,
        ?int $collisionIndex = null,
    ): string {
        $scope = $this->semestreCode($ordreLmd, $parcoursCode);
        $codePart = $this->sanitizeSegment($codeMatiere, false);
        if ($collisionIndex !== null && $collisionIndex > 1) {
            $codePart .= '-' . $collisionIndex;
        }

        return sprintf(
            'urn:orebut:sae:%s:%d:%s-%s',
            $this->sanitizeSegment($versionSlug),
            $versionAnnee,
            $scope,
            $codePart
        );
    }

    public function slugifyForUrl(string $value, string $fallback = 'item'): string
    {
        $transliterated = $this->ascii($value);
        $lower = strtolower($transliterated);
        $slug = preg_replace('/[^a-z0-9._-]+/', '-', $lower) ?? $lower;
        $slug = trim($slug, '.-');

        return $slug !== '' ? $slug : $fallback;
    }

    public function sanitizeSegment(string $value, bool $lowercase = true): string
    {
        $transliterated = $this->ascii($value);
        if ($lowercase) {
            $transliterated = strtolower($transliterated);
        }

        $cleaned = preg_replace('/[^A-Za-z0-9._-]+/', '-', trim($transliterated)) ?? $transliterated;
        $cleaned = trim($cleaned, '-');

        return $cleaned !== '' ? $cleaned : 'item';
    }

    private function ascii(string $value): string
    {
        $replaced = str_replace(
            ['É', 'È', 'Ê', 'Ë', 'é', 'è', 'ê', 'ë', 'À', 'Â', 'à', 'â', 'Î', 'Ï', 'î', 'ï', 'Ô', 'ô', 'Ù', 'Û', 'ù', 'û', 'Ç', 'ç', 'œ', 'Œ'],
            ['E', 'E', 'E', 'E', 'e', 'e', 'e', 'e', 'A', 'A', 'a', 'a', 'I', 'I', 'i', 'i', 'O', 'o', 'U', 'U', 'u', 'u', 'C', 'c', 'oe', 'OE'],
            trim($value)
        );

        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $replaced);
            if (is_string($converted) && $converted !== '') {
                return $converted;
            }
        }

        return $replaced;
    }
}
