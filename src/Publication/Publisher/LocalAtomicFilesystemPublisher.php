<?php

declare(strict_types=1);

namespace App\Publication\Publisher;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Déploie un build statique validé sur le système de fichiers cible par bascule
 * atomique de lien symbolique (`current -> releases/<id>`), génère les règles
 * Nginx `_nginx_aliases.conf` et permet un rollback instantané.
 */
final class LocalAtomicFilesystemPublisher
{
    private readonly Filesystem $filesystem;

    public function __construct()
    {
        $this->filesystem = new Filesystem();
    }

    /**
     * @param array<string, string> $aliasRedirects
     *
     * @return array{
     *     release_name: string,
     *     release_dir: string,
     *     current_link: string,
     *     nginx_aliases_file: string
     * }
     */
    public function deploy(
        string $stagingDir,
        string $targetRootDir,
        array $aliasRedirects = [],
        int $keepReleases = 5,
    ): array {
        $source = rtrim($stagingDir, '/');
        if (!is_dir($source)) {
            throw new \InvalidArgumentException(sprintf('Le répertoire de staging "%s" est introuvable.', $source));
        }

        $root = rtrim($targetRootDir, '/');
        $releasesDir = $root . '/releases';
        $this->filesystem->mkdir($releasesDir);

        $releaseName = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $releaseDir = $releasesDir . '/' . $releaseName;

        $this->filesystem->mirror($source, $releaseDir);

        // Génération des règles Nginx pour redirections 301 d'alias (ex: /glt/ -> /mlt/)
        $nginxConfContent = $this->buildNginxAliasesConfig($aliasRedirects);
        $this->filesystem->dumpFile($releaseDir . '/_nginx_aliases.conf', $nginxConfContent);

        $tmpNginxConf = $root . '/._nginx_aliases.conf.tmp.' . bin2hex(random_bytes(4));
        $finalNginxConf = $root . '/_nginx_aliases.conf';
        $this->filesystem->dumpFile($tmpNginxConf, $nginxConfContent);
        $this->filesystem->rename($tmpNginxConf, $finalNginxConf, true);

        // Bascule atomique du lien symbolique `current`
        $currentLink = $root . '/current';
        $this->atomicSymlinkSwap('releases/' . $releaseName, $currentLink, $root);

        $this->pruneOldReleases($releasesDir, $releaseName, max(2, $keepReleases));

        return [
            'release_name' => $releaseName,
            'release_dir' => $releaseDir,
            'current_link' => $currentLink,
            'nginx_aliases_file' => $finalNginxConf,
        ];
    }

    /**
     * Restaure atomiquement la release précédente.
     */
    public function rollback(string $targetRootDir): string
    {
        $root = rtrim($targetRootDir, '/');
        $releases = $this->listReleases($root);
        if (count($releases) < 2) {
            throw new \RuntimeException('Aucune release antérieure disponible pour effectuer un rollback.');
        }

        $currentIndex = null;
        foreach ($releases as $idx => $rel) {
            if ($rel['is_current']) {
                $currentIndex = $idx;
                break;
            }
        }

        $targetRelease = null;
        if ($currentIndex !== null && isset($releases[$currentIndex + 1])) {
            $targetRelease = $releases[$currentIndex + 1];
        } elseif (isset($releases[1])) {
            $targetRelease = $releases[1];
        }

        if ($targetRelease === null) {
            throw new \RuntimeException('Impossible d\'identifier une release cible pour le rollback.');
        }

        $currentLink = $root . '/current';
        $this->atomicSymlinkSwap('releases/' . $targetRelease['name'], $currentLink, $root);

        $releaseAliases = $targetRelease['path'] . '/_nginx_aliases.conf';
        if (is_file($releaseAliases)) {
            $tmpNginxConf = $root . '/._nginx_aliases.conf.tmp.' . bin2hex(random_bytes(4));
            $this->filesystem->copy($releaseAliases, $tmpNginxConf, true);
            $this->filesystem->rename($tmpNginxConf, $root . '/_nginx_aliases.conf', true);
        }

        return $targetRelease['name'];
    }

    /**
     * @return list<array{name: string, path: string, is_current: bool}>
     */
    public function listReleases(string $targetRootDir): array
    {
        $root = rtrim($targetRootDir, '/');
        $releasesDir = $root . '/releases';
        if (!is_dir($releasesDir)) {
            return [];
        }

        $currentTargetName = null;
        $currentLink = $root . '/current';
        if (is_link($currentLink)) {
            $linkTarget = readlink($currentLink);
            if ($linkTarget !== false) {
                $currentTargetName = basename($linkTarget);
            }
        }

        $items = scandir($releasesDir);
        if (!is_array($items)) {
            return [];
        }

        $names = [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            if (is_dir($releasesDir . '/' . $item)) {
                $names[] = $item;
            }
        }

        rsort($names, SORT_STRING);

        $result = [];
        foreach ($names as $name) {
            $result[] = [
                'name' => $name,
                'path' => $releasesDir . '/' . $name,
                'is_current' => $name === $currentTargetName,
            ];
        }

        return $result;
    }

    /**
     * @param array<string, string> $aliasRedirects
     */
    public function buildNginxAliasesConfig(array $aliasRedirects): string
    {
        ksort($aliasRedirects);

        $lines = [
            '# Règles de redirection 301 des alias de spécialités et versions (généré par ORéBUT)',
            '# À inclure dans le bloc server Nginx servant /current.',
            '',
        ];

        foreach ($aliasRedirects as $from => $to) {
            $cleanFrom = '/' . trim($from, '/');
            $cleanTo = '/' . trim($to, '/') . '/';
            $escapedFrom = preg_quote($cleanFrom, '~');
            $lines[] = sprintf('rewrite ^%s/?$ %s permanent;', $escapedFrom, $cleanTo);
        }

        return implode("\n", $lines) . "\n";
    }

    private function atomicSymlinkSwap(string $target, string $linkPath, string $rootDir): void
    {
        $tmpLink = $rootDir . '/.current.tmp.' . bin2hex(random_bytes(4));
        if (!@symlink($target, $tmpLink)) {
            throw new \RuntimeException(sprintf('Impossible de créer le lien symbolique temporaire "%s".', $tmpLink));
        }

        if (!@rename($tmpLink, $linkPath)) {
            @unlink($tmpLink);
            throw new \RuntimeException(sprintf('Impossible de basculer atomiquement le lien "%s".', $linkPath));
        }
    }

    private function pruneOldReleases(string $releasesDir, string $keepCurrentName, int $keepReleases): void
    {
        $items = scandir($releasesDir);
        if (!is_array($items)) {
            return;
        }

        $names = [];
        foreach ($items as $item) {
            if ($item !== '.' && $item !== '..' && is_dir($releasesDir . '/' . $item)) {
                $names[] = $item;
            }
        }
        rsort($names, SORT_STRING);

        $kept = 0;
        foreach ($names as $name) {
            if ($name === $keepCurrentName || $kept < $keepReleases) {
                ++$kept;
                continue;
            }
            $this->filesystem->remove($releasesDir . '/' . $name);
        }
    }
}
