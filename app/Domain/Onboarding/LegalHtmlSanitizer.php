<?php

declare(strict_types=1);

namespace App\Domain\Onboarding;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Pulisce l'HTML dei testi legali (Lettera di Incarico, Regolamento) con un elenco di ciò che è ammesso:
 * tutto il resto viene tolto. Sostituisce il vecchio filtro a espressioni regolari, che si lasciava aggirare.
 *
 * Ammessi: i tag di un testo normale (paragrafi, titoli, elenchi, tabelle, grassetto…), link solo http/https/mailto,
 * e pochi attributi (class, colspan, rowspan). Niente script, stili, form, iframe, immagini, gestori di eventi.
 */
final class LegalHtmlSanitizer
{
    /** Tag ammessi, senza attributi. */
    private const ELEMENTS = [
        'p', 'br', 'hr', 'div', 'span', 'blockquote',
        'strong', 'b', 'em', 'i', 'u', 's', 'sub', 'sup',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'ul', 'ol', 'li',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th',
    ];

    /** Tag da togliere insieme al loro contenuto (non solo il tag). */
    private const DROPPED = ['script', 'style', 'iframe', 'object', 'embed', 'noscript', 'template', 'svg', 'math', 'form', 'textarea', 'select', 'option', 'button', 'frame', 'frameset', 'applet', 'meta', 'link', 'base', 'title'];

    private ?HtmlSanitizer $sanitizer = null;

    public function clean(string $html): string
    {
        return trim($this->sanitizer()->sanitize($html));
    }

    private function sanitizer(): HtmlSanitizer
    {
        if ($this->sanitizer !== null) {
            return $this->sanitizer;
        }

        $config = new HtmlSanitizerConfig;
        foreach (self::ELEMENTS as $tag) {
            $config = $config->allowElement($tag);
        }
        foreach (self::DROPPED as $tag) {
            $config = $config->dropElement($tag);
        }

        $config = $config
            ->allowElement('a', ['href'])
            ->allowAttribute('class', ['p', 'div', 'span', 'a', 'li', 'ul', 'ol', 'table', 'tr', 'td', 'th', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'])
            ->allowAttribute('colspan', ['td', 'th'])
            ->allowAttribute('rowspan', ['td', 'th'])
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks(false)
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->withMaxInputLength(2_000_000);

        return $this->sanitizer = new HtmlSanitizer($config);
    }
}
