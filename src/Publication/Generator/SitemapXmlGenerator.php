<?php

declare(strict_types=1);

namespace App\Publication\Generator;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Génère le fichier `sitemap.xml` conforme au protocole Sitemaps 0.9
 * à partir des URL canoniques indexables du référentiel statique.
 */
final class SitemapXmlGenerator
{
    private readonly Filesystem $filesystem;

    public function __construct(
        #[Autowire('%publication.public_base_url%')]
        private readonly string $publicBaseUrl,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * @param list<array{path: string, lastmod?: string, changefreq?: string, priority?: string}> $entries
     */
    public function buildXml(array $entries): string
    {
        $baseUrl = rtrim($this->publicBaseUrl, '/');
        $seen = [];

        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
        ];

        foreach ($entries as $entry) {
            $relativePath = '/' . ltrim($entry['path'], '/');
            if (isset($seen[$relativePath])) {
                continue;
            }
            $seen[$relativePath] = true;

            $loc = htmlspecialchars($baseUrl . $relativePath, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $lines[] = '  <url>';
            $lines[] = '    <loc>' . $loc . '</loc>';
            if (!empty($entry['lastmod'])) {
                $lines[] = '    <lastmod>' . htmlspecialchars($entry['lastmod'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</lastmod>';
            }
            if (!empty($entry['changefreq'])) {
                $lines[] = '    <changefreq>' . htmlspecialchars($entry['changefreq'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</changefreq>';
            }
            if (!empty($entry['priority'])) {
                $lines[] = '    <priority>' . htmlspecialchars($entry['priority'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</priority>';
            }
            $lines[] = '  </url>';
        }

        $lines[] = '</urlset>';

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<array{path: string, lastmod?: string, changefreq?: string, priority?: string}> $entries
     */
    public function write(string $siteDir, array $entries): string
    {
        $xml = $this->buildXml($entries);
        $path = rtrim($siteDir, '/') . '/sitemap.xml';
        $this->filesystem->dumpFile($path, $xml);

        return $path;
    }
}
