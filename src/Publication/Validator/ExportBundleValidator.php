<?php

declare(strict_types=1);

namespace App\Publication\Validator;

use Symfony\Component\Finder\Finder;

/**
 * Contrôle l'intégrité d'un bundle d'export officiel ORéBUT avant diffusion ou archivage ZIP :
 * présence des fichiers socles, conformité JSON Schema (`catalogue.json`, `programme.json`, `manifest.json`),
 * validité JSON-LD Schema.org (`catalogue.schemaorg.jsonld`, `programme.schemaorg.jsonld`)
 * et absence de marqueurs privés ou d'adaptations locales.
 */
final class ExportBundleValidator
{
    /** @var list<string> */
    private const REQUIRED_ROOT_FILES = [
        'catalogue.json',
        'catalogue.schemaorg.jsonld',
        'schemas/programme.schema.json',
        'schemas/catalogue.schema.json',
        'schemas/manifest.schema.json',
    ];

    /** @var list<string> */
    private const FORBIDDEN_LEAK_MARKERS = [
        'SECRET_COMMENTAIRE_PRIVE',
        '/_profiler/',
        'ROLE_ADMIN',
        'ficheAdaptationLocale',
        'var/publications/',
    ];

    public function __construct(
        private readonly JsonSchemaValidator $schemaValidator,
    ) {
    }

    /**
     * @return list<string>
     */
    public function validate(string $bundleDir, bool $requireLlmsTxt = false): array
    {
        $root = rtrim($bundleDir, '/');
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

        $cataloguePath = $root . '/catalogue.json';
        if (is_file($cataloguePath)) {
            $catalogueContent = (string) file_get_contents($cataloguePath);
            foreach ($this->schemaValidator->validateJsonString($catalogueContent, 'catalogue.schema.json') as $err) {
                $errors[] = 'catalogue.json : ' . $err;
            }
        }

        $finder = new Finder();
        $finder->files()->in($root)->name(['*.json', '*.jsonld', '*.md']);

        foreach ($finder as $file) {
            $relPath = str_replace('\\', '/', $file->getRelativePathname());
            if (str_starts_with($relPath, 'schemas/')) {
                continue;
            }

            $content = $file->getContents();
            if (trim($content) === '') {
                $errors[] = sprintf('%s : fichier vide.', $relPath);
                continue;
            }

            foreach (self::FORBIDDEN_LEAK_MARKERS as $marker) {
                if (str_contains($content, $marker)) {
                    $errors[] = sprintf('%s : marqueur privé ou interne détecté (%s).', $relPath, $marker);
                }
            }

            $basename = $file->getFilename();
            if ($basename === 'programme.json') {
                foreach ($this->schemaValidator->validateJsonString($content, 'programme.schema.json') as $err) {
                    $errors[] = $relPath . ' : ' . $err;
                }
            } elseif ($basename === 'manifest.json') {
                foreach ($this->schemaValidator->validateJsonString($content, 'manifest.schema.json') as $err) {
                    $errors[] = $relPath . ' : ' . $err;
                }
            } elseif (str_ends_with($basename, '.jsonld')) {
                $errors = [...$errors, ...$this->validateJsonLd($relPath, $content)];
            }
        }

        return $errors;
    }

    public function assertValid(string $bundleDir, bool $requireLlmsTxt = false): void
    {
        $errors = $this->validate($bundleDir, $requireLlmsTxt);
        if ($errors !== []) {
            throw new \RuntimeException(
                "Échec de validation du bundle d'export :\n- " . implode("\n- ", array_slice($errors, 0, 25))
            );
        }
    }

    /**
     * @return list<string>
     */
    private function validateJsonLd(string $relPath, string $content): array
    {
        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return [sprintf('%s : JSON-LD invalide (%s).', $relPath, $e->getMessage())];
        }

        if (!is_array($decoded)) {
            return [sprintf('%s : la racine JSON-LD doit être un objet.', $relPath)];
        }

        $errors = [];
        if (($decoded['@context'] ?? null) !== 'https://schema.org') {
            $errors[] = sprintf('%s : @context doit valoir "https://schema.org".', $relPath);
        }

        if (!isset($decoded['@graph']) || !is_array($decoded['@graph']) || $decoded['@graph'] === []) {
            $errors[] = sprintf('%s : @graph doit être une liste non vide de nœuds Schema.org.', $relPath);
        }

        return $errors;
    }
}
