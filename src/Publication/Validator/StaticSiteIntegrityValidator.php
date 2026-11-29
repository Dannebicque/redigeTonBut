<?php

declare(strict_types=1);

namespace App\Publication\Validator;

use Symfony\Component\Finder\Finder;

/**
 * Contrôle l'intégrité d'un répertoire de site statique avant bascule atomique :
 * présence des fichiers socles, validité HTML5/sémantique minimale, JSON-LD valide,
 * absence de liens internes cassés et absence de marqueurs privés ORéBUT.
 */
final class StaticSiteIntegrityValidator
{
    /** @var list<string> */
    private const REQUIRED_ROOT_FILES = [
        'index.html',
        'specialites/index.html',
        'documentation/index.html',
        'schemas/index.html',
        'robots.txt',
        'sitemap.xml',
        'catalogue.json',
        'assets/publication.css',
    ];

    /** @var list<string> */
    private const FORBIDDEN_LEAK_MARKERS = [
        'SECRET_COMMENTAIRE_PRIVE',
        '/_profiler/',
        'ROLE_ADMIN',
        'ficheAdaptationLocale',
        'var/publications/',
    ];

    /**
     * @return list<string>
     */
    public function validate(string $siteDir, bool $requireLlmsTxt = false): array
    {
        $root = rtrim($siteDir, '/');
        $errors = [];

        if (!is_dir($root)) {
            return [sprintf('Le répertoire cible "%s" n\'existe pas.', $root)];
        }

        $required = self::REQUIRED_ROOT_FILES;
        if ($requireLlmsTxt) {
            $required[] = 'llms.txt';
        }

        foreach ($required as $relFile) {
            $full = $root . '/' . $relFile;
            if (!is_file($full) || filesize($full) === 0) {
                $errors[] = sprintf('Fichier socle manquant ou vide : %s', $relFile);
            }
        }

        // Validation de sitemap.xml
        $sitemapPath = $root . '/sitemap.xml';
        if (is_file($sitemapPath)) {
            $sitemapXml = (string) file_get_contents($sitemapPath);
            $prevErrors = libxml_use_internal_errors(true);
            $xmlDoc = new \DOMDocument();
            if ($sitemapXml === '' || !$xmlDoc->loadXML($sitemapXml)) {
                $errors[] = 'sitemap.xml est invalide (XML mal formé).';
            }
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);
        }

        // Validation de toutes les pages HTML
        $finder = new Finder();
        $finder->files()->in($root)->name('*.html');

        foreach ($finder as $file) {
            $relPath = str_replace('\\', '/', $file->getRelativePathname());
            $html = $file->getContents();

            if (trim($html) === '') {
                $errors[] = sprintf('%s : fichier HTML vide.', $relPath);
                continue;
            }

            foreach (self::FORBIDDEN_LEAK_MARKERS as $marker) {
                if (str_contains($html, $marker)) {
                    $errors[] = sprintf('%s : marqueur privé ou interne détecté (%s).', $relPath, $marker);
                }
            }

            $errors = [...$errors, ...$this->validateHtmlDocument($root, $relPath, $html)];
        }

        return $errors;
    }

    public function assertValid(string $siteDir, bool $requireLlmsTxt = false): void
    {
        $errors = $this->validate($siteDir, $requireLlmsTxt);
        if ($errors !== []) {
            throw new \RuntimeException(
                "Échec de validation du site statique :\n- " . implode("\n- ", array_slice($errors, 0, 25))
            );
        }
    }

    /**
     * @return list<string>
     */
    private function validateHtmlDocument(string $root, string $relPath, string $html): array
    {
        $errors = [];

        $prevErrors = libxml_use_internal_errors(true);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        // Force UTF-8 decoding in libxml HTML parser
        $loaded = $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);

        if (!$loaded) {
            return [sprintf('%s : impossible d\'analyser le DOM HTML.', $relPath)];
        }

        $xpath = new \DOMXPath($dom);
        $isRedirectPage = $xpath->query('//meta[@http-equiv="refresh"]')->length > 0;

        $titles = $dom->getElementsByTagName('title');
        if ($titles->length === 0 || trim((string) $titles->item(0)?->textContent) === '') {
            $errors[] = sprintf('%s : balise <title> absente ou vide.', $relPath);
        }

        $canonicals = $xpath->query('//link[@rel="canonical"]/@href');
        if ($canonicals->length === 0) {
            $errors[] = sprintf('%s : balise <link rel="canonical"> absente.', $relPath);
        }

        if (!$isRedirectPage) {
            $htmlNodes = $dom->getElementsByTagName('html');
            $langAttr = $htmlNodes->length > 0 ? strtolower(trim((string) $htmlNodes->item(0)?->getAttribute('lang'))) : '';
            if ($langAttr === '' || ($langAttr !== 'fr' && !str_starts_with($langAttr, 'fr-'))) {
                $errors[] = sprintf('%s : attribut <html lang="fr"> absent ou invalide.', $relPath);
            }

            $viewports = $xpath->query('//meta[@name="viewport"]/@content');
            if ($viewports === false || $viewports->length === 0 || trim((string) $viewports->item(0)?->nodeValue) === '') {
                $errors[] = sprintf('%s : balise <meta name="viewport"> absente ou vide.', $relPath);
            }

            $mains = $dom->getElementsByTagName('main');
            if ($mains->length === 0) {
                $errors[] = sprintf('%s : landmark <main> absent.', $relPath);
            }

            $navs = $dom->getElementsByTagName('nav');
            if ($navs->length === 0) {
                $errors[] = sprintf('%s : landmark <nav> absent.', $relPath);
            }

            $h1s = $dom->getElementsByTagName('h1');
            if ($h1s->length !== 1 || trim((string) $h1s->item(0)?->textContent) === '') {
                $errors[] = sprintf('%s : la page doit contenir exactement un <h1> non vide (trouvé : %d).', $relPath, $h1s->length);
            }

            $headings = $xpath->query('//h1|//h2|//h3|//h4|//h5|//h6');
            if ($headings !== false) {
                $prevLevel = 0;
                foreach ($headings as $heading) {
                    $level = (int) substr($heading->nodeName, 1);
                    if (trim((string) $heading->textContent) === '') {
                        $errors[] = sprintf('%s : titre <%s> vide détecté.', $relPath, $heading->nodeName);
                    }
                    if ($prevLevel > 0 && $level > $prevLevel + 1) {
                        $errors[] = sprintf('%s : saut de niveau de titre (<h%d> suivi de <h%d>).', $relPath, $prevLevel, $level);
                    }
                    $prevLevel = $level;
                }
            }

            $imagesWithoutAlt = $xpath->query('//img[not(@alt)]');
            if ($imagesWithoutAlt !== false && $imagesWithoutAlt->length > 0) {
                $errors[] = sprintf('%s : %d image(s) sans attribut alt.', $relPath, $imagesWithoutAlt->length);
            }

            $tables = $dom->getElementsByTagName('table');
            foreach ($tables as $idx => $table) {
                if (strtolower($table->getAttribute('role')) === 'presentation') {
                    continue;
                }
                $captions = $table->getElementsByTagName('caption');
                if ($captions->length === 0 || trim((string) $captions->item(0)?->textContent) === '') {
                    $errors[] = sprintf('%s : tableau #%d sans <caption> non vide.', $relPath, $idx + 1);
                }
                $ths = $table->getElementsByTagName('th');
                foreach ($ths as $th) {
                    $scope = strtolower(trim($th->getAttribute('scope')));
                    if (!in_array($scope, ['col', 'row', 'colgroup', 'rowgroup'], true) && $th->getAttribute('id') === '') {
                        $errors[] = sprintf('%s : cellule <th> sans attribut scope valide ni id dans le tableau #%d.', $relPath, $idx + 1);
                        break;
                    }
                }
            }

            $descriptions = $xpath->query('//meta[@name="description"]/@content');
            if ($descriptions === false || $descriptions->length === 0 || trim((string) $descriptions->item(0)?->nodeValue) === '') {
                $errors[] = sprintf('%s : <meta name="description"> absent ou vide.', $relPath);
            }
        }

        // Validation JSON-LD
        $ldScripts = $xpath->query('//script[@type="application/ld+json"]');
        if ($ldScripts !== false) {
            foreach ($ldScripts as $scriptNode) {
                $rawJson = trim((string) $scriptNode->textContent);
                if ($rawJson === '') {
                    $errors[] = sprintf('%s : bloc JSON-LD vide.', $relPath);
                    continue;
                }
                try {
                    $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
                    if (!is_array($decoded) || !isset($decoded['@context'])) {
                        $errors[] = sprintf('%s : bloc JSON-LD sans @context.', $relPath);
                    }
                } catch (\JsonException $e) {
                    $errors[] = sprintf('%s : JSON-LD invalide (%s).', $relPath, $e->getMessage());
                }
            }
        }

        // Vérification de tous les liens et assets internes
        $urlNodes = $xpath->query('//@href | //@src');
        if ($urlNodes !== false) {
            foreach ($urlNodes as $attr) {
                $rawTarget = trim((string) $attr->nodeValue);
                if ($rawTarget === '' || str_starts_with($rawTarget, '#')) {
                    continue;
                }
                if (
                    str_starts_with($rawTarget, 'http://')
                    || str_starts_with($rawTarget, 'https://')
                    || str_starts_with($rawTarget, 'mailto:')
                    || str_starts_with($rawTarget, 'tel:')
                    || str_starts_with($rawTarget, 'data:')
                ) {
                    continue;
                }

                // Ignorer la balise <link rel="canonical"> si jamais elle était relative (normalement absolue)
                $ownerElement = $attr instanceof \DOMAttr ? $attr->ownerElement : null;
                if ($ownerElement !== null && $ownerElement->nodeName === 'link' && $ownerElement->getAttribute('rel') === 'canonical') {
                    continue;
                }

                $targetWithoutFragment = explode('#', $rawTarget, 2)[0];
                $targetWithoutQuery = explode('?', $targetWithoutFragment, 2)[0];
                if ($targetWithoutQuery === '') {
                    continue;
                }

                if (!$this->targetExists($root, $relPath, $targetWithoutQuery)) {
                    $errors[] = sprintf('%s : lien interne cassé "%s".', $relPath, $rawTarget);
                }
            }
        }

        return $errors;
    }

    private function targetExists(string $root, string $currentRelPath, string $target): bool
    {
        if (str_starts_with($target, '/')) {
            $candidate = ltrim($target, '/');
        } else {
            $currentDir = dirname($currentRelPath);
            $joined = ($currentDir === '.' ? '' : $currentDir . '/') . $target;
            $candidate = $this->normalizeRelativePath($joined);
            if ($candidate === null) {
                return false;
            }
        }

        if ($candidate === '') {
            return is_file($root . '/index.html');
        }

        $full = $root . '/' . $candidate;
        if (is_file($full)) {
            return true;
        }
        if (str_ends_with($candidate, '/') && is_file($root . '/' . $candidate . 'index.html')) {
            return true;
        }
        if (is_dir($full) && is_file($full . '/index.html')) {
            return true;
        }

        return false;
    }

    private function normalizeRelativePath(string $path): ?string
    {
        $trailingSlash = str_ends_with($path, '/');
        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }

        $normalized = implode('/', $parts);
        if ($trailingSlash && $normalized !== '') {
            $normalized .= '/';
        }

        return $normalized;
    }
}
