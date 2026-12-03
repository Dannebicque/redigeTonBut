<?php

declare(strict_types=1);

namespace App\Publication\Generator;

use App\Entity\Publication\ProgrammePublication;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Construit un bundle ZIP autonome (`programme-{slug}-{annee}.zip`) regroupant
 * les artefacts structurés (JSON, manifeste, Markdown, PDF éventuel) d'une publication.
 */
final class PublicationArchiveBuilder
{
    private readonly Filesystem $filesystem;

    /** @var list<string> */
    private const BUNDLE_CANDIDATES = [
        'manifest.json',
        'programme.json',
        'competences.json',
        'parcours.json',
        'structure.json',
        'ressources.json',
        'saes.json',
        'programme.schemaorg.jsonld',
        'programme.md',
        'programme.pdf',
    ];

    public function __construct()
    {
        $this->filesystem = new Filesystem();
    }

    public function getArchiveFilename(ProgrammePublication $publication): string
    {
        return sprintf('programme-%s-%d.zip', $publication->getSpecialiteSlug(), $publication->getVersionAnnee());
    }

    /**
     * @return array{filename: string, path: string, sha256: string, bytes: int}
     */
    public function build(ProgrammePublication $publication, string $versionDir): array
    {
        $dir = rtrim($versionDir, '/');
        $this->filesystem->mkdir($dir);

        $filename = $this->getArchiveFilename($publication);
        $zipPath = $dir . '/' . $filename;

        $zip = new \ZipArchive();
        $res = $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        if ($res !== true) {
            throw new \RuntimeException(sprintf('Impossible de créer l\'archive ZIP "%s" (code %d).', $zipPath, $res));
        }

        $rootInZip = sprintf('%s-%d', $publication->getSpecialiteSlug(), $publication->getVersionAnnee());
        $added = 0;

        foreach (self::BUNDLE_CANDIDATES as $candidate) {
            $full = $dir . '/' . $candidate;
            if (is_file($full)) {
                $zip->addFile($full, $rootInZip . '/' . $candidate);
                ++$added;
            }
        }

        if ($added === 0) {
            $zip->close();
            $this->filesystem->remove($zipPath);
            throw new \RuntimeException(sprintf('Aucun artefact disponible pour créer l\'archive ZIP dans "%s".', $dir));
        }

        $zip->close();

        $sha256 = hash_file('sha256', $zipPath);
        if ($sha256 === false) {
            throw new \RuntimeException(sprintf('Impossible de calculer le SHA-256 de "%s".', $zipPath));
        }

        return [
            'filename' => $filename,
            'path' => $zipPath,
            'sha256' => $sha256,
            'bytes' => (int) (filesize($zipPath) ?: 0),
        ];
    }
}
