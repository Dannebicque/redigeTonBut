<?php

declare(strict_types=1);

namespace App\Publication\Generator;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Génère le fichier `robots.txt` configurable pour les moteurs de recherche
 * et les robots d'indexation / d'entraînement IA.
 */
final class RobotsTxtGenerator
{
    private readonly Filesystem $filesystem;

    public function __construct(
        #[Autowire('%publication.public_base_url%')]
        private readonly string $publicBaseUrl,
        #[Autowire('%publication.robots.allow_ai_retrieval%')]
        private readonly bool $allowAiRetrieval = true,
        #[Autowire('%publication.robots.allow_ai_training%')]
        private readonly bool $allowAiTraining = true,
    ) {
        $this->filesystem = new Filesystem();
    }

    public function buildContent(): string
    {
        $baseUrl = rtrim($this->publicBaseUrl, '/');
        $retrievalRule = $this->allowAiRetrieval ? 'Allow: /' : 'Disallow: /';
        $trainingRule = $this->allowAiTraining ? 'Allow: /' : 'Disallow: /';

        $lines = [
            '# Référentiel public ouvert des programmes nationaux du B.U.T. (ORéBUT)',
            '# Politique configurable de recherche et d\'exploitation IA',
            '',
            '# Moteurs de recherche généralistes',
            'User-agent: Googlebot',
            'Allow: /',
            '',
            'User-agent: Bingbot',
            'Allow: /',
            '',
            'User-agent: DuckDuckBot',
            'Allow: /',
            '',
            'User-agent: Qwantify',
            'Allow: /',
            '',
            '# Robots de recherche / citation IA (RAG & navigation assistée)',
        ];

        foreach (['OAI-SearchBot', 'ChatGPT-User', 'PerplexityBot', 'Claude-SearchBot', 'Claude-User', 'Applebot'] as $bot) {
            $lines[] = 'User-agent: ' . $bot;
            $lines[] = $retrievalRule;
            $lines[] = '';
        }

        $lines[] = '# Robots d\'entraînement des modèles de langage';
        foreach (['GPTBot', 'Google-Extended', 'ClaudeBot', 'CCBot', 'Bytespider', 'Meta-ExternalAgent'] as $bot) {
            $lines[] = 'User-agent: ' . $bot;
            $lines[] = $trainingRule;
            $lines[] = '';
        }

        $lines[] = '# Règle par défaut';
        $lines[] = 'User-agent: *';
        $lines[] = 'Allow: /';
        $lines[] = '';
        $lines[] = 'Sitemap: ' . $baseUrl . '/sitemap.xml';

        return implode("\n", $lines) . "\n";
    }

    public function write(string $siteDir): string
    {
        $content = $this->buildContent();
        $path = rtrim($siteDir, '/') . '/robots.txt';
        $this->filesystem->dumpFile($path, $content);

        return $path;
    }
}
