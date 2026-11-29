<?php

declare(strict_types=1);

namespace App\Publication\Publisher;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/**
 * Exporte un build statique complet dans une archive ZIP portable prête à être
 * transférée vers un serveur Nginx indépendant.
 */
final class ArchiveExportPublisher
{
    private readonly Filesystem $filesystem;

    public function __construct()
    {
        $this->filesystem = new Filesystem();
    }

    /**
     * @return array{path: string, sha256: string, files_count: int, bytes: int}
     */
    public function exportZip(string $siteDir, string $destinationZipPath): array
    {
        $root = rtrim($siteDir, '/');
        if (!is_dir($root)) {
            throw new \InvalidArgumentException(sprintf('Répertoire source "%s" introuvable.', $root));
        }

        $this->filesystem->mkdir(dirname($destinationZipPath));

        $zip = new \ZipArchive();
        $res = $zip->open($destinationZipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        if ($res !== true) {
            throw new \RuntimeException(sprintf('Impossible de créer l\'archive "%s" (code %d).', $destinationZipPath, $res));
        }

        $finder = new Finder();
        $finder->files()->in($root)->sortByName();
        $count = 0;

        foreach ($finder as $file) {
            $relPath = str_replace('\\', '/', $file->getRelativePathname());
            $zip->addFile($file->getRealPath() ?: $file->getPathname(), $relPath);
            ++$count;
        }

        $zip->close();

        $sha256 = hash_file('sha256', $destinationZipPath);
        if ($sha256 === false) {
            throw new \RuntimeException(sprintf('Impossible de calculer l\'empreinte SHA-256 de "%s".', $destinationZipPath));
        }

        return [
            'path' => $destinationZipPath,
            'sha256' => $sha256,
            'files_count' => $count,
            'bytes' => (int) (filesize($destinationZipPath) ?: 0),
        ];
    }
}
