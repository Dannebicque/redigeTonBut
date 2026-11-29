<?php

declare(strict_types=1);

namespace App\Publication\Generator;

use App\Entity\Publication\ProgrammePublication;
use App\Publication\Enum\PdfOfficialStatus;
use App\Publication\Normalizer\SnapshotHydrator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;

/**
 * Génère la représentation Markdown structurée (`programme.md`) d'une publication
 * directement depuis son snapshot normalisé immuable (jamais par conversion HTML/PDF).
 */
final class MarkdownPublicationGenerator
{
    private readonly Filesystem $filesystem;

    public function __construct(
        private readonly Environment $twig,
        private readonly SnapshotHydrator $snapshotHydrator,
        #[Autowire('%publication.public_base_url%')]
        private readonly string $publicBaseUrl,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * @return array{path: string, media_type: string, sha256: string, bytes: int}
     */
    public function generate(ProgrammePublication $publication, string $targetVersionDir): array
    {
        $content = $this->render($publication);
        $this->filesystem->mkdir($targetVersionDir);

        $fullPath = rtrim($targetVersionDir, '/') . '/programme.md';
        $this->filesystem->dumpFile($fullPath, $content);

        return [
            'path' => 'programme.md',
            'media_type' => 'text/markdown; charset=utf-8',
            'sha256' => hash('sha256', $content),
            'bytes' => strlen($content),
        ];
    }

    public function render(ProgrammePublication $publication): string
    {
        $dto = $this->snapshotHydrator->hydrate($publication->getSnapshot());
        $meta = $this->snapshotHydrator->buildPublicationMetadata($publication);
        $meta['snapshot_sha256'] = $publication->getSnapshotSha256();

        $slug = (string) ($dto->specialite['slug'] ?? $publication->getSpecialiteSlug());
        $annee = (int) ($dto->specialite['version_annee'] ?? $publication->getVersionAnnee());
        $baseVersionUrl = sprintf('%s/%s/%d', rtrim($this->publicBaseUrl, '/'), $slug, $annee);
        $canonicalUrl = $baseVersionUrl . '/';

        $parcoursById = [];
        foreach ($dto->parcours as $p) {
            $parcoursById[(string) $p['id']] = $p;
        }
        $competenceById = [];
        $acById = [];
        foreach ($dto->competences as $c) {
            $competenceById[(string) $c['id']] = $c;
            foreach ($c['niveaux'] ?? [] as $niv) {
                foreach ($niv['apprentissages_critiques'] ?? [] as $ac) {
                    $acById[(string) $ac['id']] = $ac;
                }
            }
        }
        $semestreById = [];
        foreach ($dto->semestres as $s) {
            $semestreById[(string) $s['id']] = $s;
        }
        $ressourceById = [];
        foreach ($dto->ressources as $r) {
            $ressourceById[(string) $r['id']] = $r;
        }

        $alternance = is_array($dto->specialite['caracteristiques_diplome']['alternance_heures_entreprise'] ?? null)
            ? $dto->specialite['caracteristiques_diplome']['alternance_heures_entreprise']
            : [];
        $anneesStats = [];
        foreach ($dto->annees as $anneeItem) {
            $heuresRessSae = 0.0;
            $heuresProj = 0.0;
            $semIds = is_array($anneeItem['semestres_ids'] ?? null) ? $anneeItem['semestres_ids'] : [];
            foreach ($semIds as $semId) {
                $semData = $semestreById[(string) $semId] ?? null;
                if ($semData !== null) {
                    $vols = is_array($semData['volumes_horaires_structure'] ?? null) ? $semData['volumes_horaires_structure'] : $semData;
                    $heuresRessSae += (float) ($vols['nb_heures_ressource_sae'] ?? 0);
                    $heuresProj += (float) ($vols['nb_heures_projet'] ?? 0);
                }
            }
            $ordre = (int) ($anneeItem['ordre'] ?? 1);
            $anneesStats[] = [
                'libelle' => $anneeItem['libelle'] ?? ('BUT' . $ordre),
                'libelle_long' => $anneeItem['libelle_long'] ?? null,
                'semestres_count' => count($semIds),
                'heures_totales' => $heuresRessSae,
                'heures_projet' => $heuresProj,
                'heures_alternance' => (float) ($alternance['but' . $ordre] ?? 0),
            ];
        }

        $pdfStatusLabel = match ($publication->getPdfOfficialStatus()) {
            PdfOfficialStatus::GENERATED_INFORMATIVE => sprintf('%s/programme.pdf (généré depuis ORéBUT à titre informatif)', $baseVersionUrl),
            PdfOfficialStatus::REGULATORY_VALIDATED => sprintf('%s/programme.pdf (validé réglementairement)', $baseVersionUrl),
            PdfOfficialStatus::NONE => null,
        };

        return $this->twig->render('publication_markdown/programme.md.twig', [
            'dto' => $dto,
            'meta' => $meta,
            'canonical_url' => $canonicalUrl,
            'base_version_url' => $baseVersionUrl,
            'pdf_status_label' => $pdfStatusLabel,
            'annees_stats' => $anneesStats,
            'parcours_by_id' => $parcoursById,
            'competence_by_id' => $competenceById,
            'ac_by_id' => $acById,
            'semestre_by_id' => $semestreById,
            'ressource_by_id' => $ressourceById,
        ]);
    }
}
