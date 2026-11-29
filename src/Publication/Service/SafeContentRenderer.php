<?php

declare(strict_types=1);

namespace App\Publication\Service;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * Convertit le contenu Markdown/texte issu des fiches ORéBUT en HTML sûr,
 * nettoyé via Symfony HtmlSanitizer (`publication.content`) pour prévenir toute XSS.
 */
final class SafeContentRenderer
{
    private readonly \Parsedown $parsedown;
    private readonly HtmlSanitizerInterface $sanitizer;

    public function __construct(
        #[Target('publication.content')]
        ?HtmlSanitizerInterface $sanitizer = null,
    ) {
        $this->parsedown = new \Parsedown();
        $this->parsedown->setSafeMode(false);
        $this->parsedown->setBreaksEnabled(true);
        $this->sanitizer = $sanitizer ?? self::createDefaultSanitizer();
    }

    public function render(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        $html = $this->parsedown->text($trimmed);

        return trim($this->sanitizer->sanitize($html));
    }

    public function plainExcerpt(?string $raw, int $maxLength = 160): string
    {
        $html = $this->render($raw);
        if ($html === '') {
            return '';
        }

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);
        if ($text === '') {
            return '';
        }

        if (mb_strlen($text, 'UTF-8') <= $maxLength) {
            return $text;
        }

        $cut = mb_substr($text, 0, max(1, $maxLength - 1), 'UTF-8');
        $lastSpace = mb_strrpos($cut, ' ', 0, 'UTF-8');
        if ($lastSpace !== false && $lastSpace > (int) ($maxLength * 0.6)) {
            $cut = mb_substr($cut, 0, $lastSpace, 'UTF-8');
        }

        return rtrim($cut, " \t\n\r\0\x0B.,;:") . '…';
    }

    public static function createDefaultSanitizer(): HtmlSanitizerInterface
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
            ->allowElement('th', ['scope'])
            ->allowElement('a', ['href', 'title'])
            ->dropElement('script')
            ->dropElement('style')
            ->dropElement('iframe')
            ->dropElement('object')
            ->dropElement('embed')
            ->dropElement('form')
            ->dropElement('input')
            ->allowRelativeLinks(true)
            ->allowLinkSchemes(['https', 'http', 'mailto']);

        return new HtmlSanitizer($config);
    }
}
