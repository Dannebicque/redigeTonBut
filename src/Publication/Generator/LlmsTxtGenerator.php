<?php

declare(strict_types=1);

namespace App\Publication\Generator;

use App\Entity\Publication\ProgrammePublication;
use App\Publication\Enum\PublicationFormat;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Génère le fichier `/llms.txt` résumant le rôle du référentiel, les spécialités,
 * les versions et périodes d'application, ainsi que les liens vers HTML, JSON et Markdown.
 * (Mécanisme complémentaire et expérimental, en plus des pages HTML sémantiques et JSON-LD.)
 */
final class LlmsTxtGenerator
{
    private readonly Filesystem $filesystem;

    public function __construct(
        private readonly SpecialiteSlugResolver $slugResolver,
        #[Autowire('%publication.public_base_url%')]
        private readonly string $publicBaseUrl,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * @param list<ProgrammePublication> $activePublications
     */
    public function buildContent(array $activePublications): string
    {
        $baseUrl = rtrim($this->publicBaseUrl, '/');

        $grouped = [];
        foreach ($activePublications as $pub) {
            $dept = $pub->getDepartement();
            $primarySlug = $this->slugResolver->resolvePrimarySlug($dept);
            $grouped[$primarySlug]['sigle'] = $this->slugResolver->resolveVersionSigle($dept, 2027);
            $grouped[$primarySlug]['libelle'] = (string) $dept->getLibelle();
            $grouped[$primarySlug]['aliases'] = $this->slugResolver->getAliases($dept);
            $grouped[$primarySlug]['versions'][] = $pub;
        }
        uasort($grouped, static fn (array $a, array $b): int => strcmp($a['sigle'], $b['sigle']));

        $lines = [
            '# Référentiel ouvert des programmes nationaux du B.U.T. (ORéBUT)',
            '',
            '> Référentiel public statique et versionné des programmes nationaux des spécialités de Bachelor Universitaire de Technologie (B.U.T.), produit à partir des données structurées validées dans ORéBUT (hors adaptations locales des IUT).',
            '',
            '## Règles d\'interprétation et transition 2021 / 2027',
            '- À la rentrée de septembre 2027, la 1re année (BUT1) bascule sur le programme national 2027 tandis que BUT2 et BUT3 poursuivent le programme national 2021.',
            '- En septembre 2028 : BUT1 et BUT2 suivent le programme 2027 ; BUT3 suit le programme 2021.',
            '- En septembre 2029 : toutes les années (BUT1, BUT2, BUT3) suivent le programme 2027.',
            '- Seul le texte publié au BOESR / Journal officiel fait foi sur le plan réglementaire.',
            '',
            '## Points d\'entrée globaux',
            sprintf('- [Accueil du référentiel](%s/) : présentation générale et matrice de transition', $baseUrl),
            sprintf('- [Catalogue des spécialités HTML](%s/specialites/) : index navigable de toutes les spécialités', $baseUrl),
            sprintf('- [Catalogue JSON global](%s/catalogue.json) : index machine-readable des spécialités et versions', $baseUrl),
            sprintf('- [Schémas JSON Schema](%s/schemas/) : validation des exports JSON', $baseUrl),
            sprintf('- [Documentation](%s/documentation/) : formats, URN et politique d\'archivage', $baseUrl),
            '',
            '## Programmes nationaux par spécialité',
        ];

        foreach ($grouped as $primarySlug => $spec) {
            $versions = $spec['versions'];
            usort($versions, static fn (ProgrammePublication $a, ProgrammePublication $b): int => $b->getVersionAnnee() <=> $a->getVersionAnnee());
            $latestAnnee = $versions[0]->getVersionAnnee();

            $aliasNote = $spec['aliases'] !== [] ? sprintf(' (alias : %s)', implode(', ', $spec['aliases'])) : '';
            $lines[] = '';
            $lines[] = sprintf('### B.U.T. %s — %s%s', $spec['sigle'], $spec['libelle'], $aliasNote);
            $lines[] = sprintf('- Hub spécialité : %s/%s/', $baseUrl, $primarySlug);

            foreach ($versions as $pub) {
                $vSlug = $pub->getSpecialiteSlug();
                $vAnnee = $pub->getVersionAnnee();
                $vSigle = $this->slugResolver->resolveVersionSigle($pub->getDepartement(), $vAnnee);
                $isLatest = $vAnnee === $latestAnnee;
                $statusText = $isLatest ? 'version la plus récente' : 'version antérieure / transition';
                $period = $pub->getLastAcademicYear() !== null
                    ? sprintf('rentrées %d à %d', $pub->getFirstAcademicYear(), $pub->getLastAcademicYear())
                    : sprintf('à partir de la rentrée %d', $pub->getFirstAcademicYear());

                $links = [
                    sprintf('[HTML](%s/%s/%d/)', $baseUrl, $vSlug, $vAnnee),
                    sprintf('[JSON](%s/%s/%d/programme.json)', $baseUrl, $vSlug, $vAnnee),
                ];
                if (in_array(PublicationFormat::MARKDOWN->value, $pub->getAvailableFormats(), true)) {
                    $links[] = sprintf('[Markdown](%s/%s/%d/programme.md)', $baseUrl, $vSlug, $vAnnee);
                }

                $lines[] = sprintf(
                    '- **PN %d (%s, r%d)** — %s, %s : %s',
                    $vAnnee,
                    $vSigle,
                    $pub->getRevision(),
                    $statusText,
                    $period,
                    implode(' · ', $links)
                );
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<ProgrammePublication> $activePublications
     */
    public function write(string $siteDir, array $activePublications): string
    {
        $content = $this->buildContent($activePublications);
        $path = rtrim($siteDir, '/') . '/llms.txt';
        $this->filesystem->dumpFile($path, $content);

        return $path;
    }
}
