<?php

namespace App\Portal\Calendar;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use Illuminate\Support\Str;

/** Text module HTML: a small whitelist, safe links, bare URLs made clickable. Used on save and on output. */
final class CalendarHtml
{
    private const ALLOWED = ['p', 'br', 'strong', 'em', 'ul', 'ol', 'li', 'a'];

    private const BLOCKS = ['div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'table', 'thead', 'tbody', 'tr', 'td', 'th', 'section', 'article', 'header', 'footer', 'dl', 'dt', 'dd', 'figure', 'figcaption'];

    private const SCHEMES = ['http', 'https', 'mailto'];

    public static function clean(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }

        $sanitised = Str::sanitizeHtml($html);

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><div id="root">'.$sanitised.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $dom->getElementById('root') ?? $dom->documentElement;

        self::restrict($root);
        self::autolink($dom, $root);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }
        $out = trim($out);

        return trim(html_entity_decode(strip_tags($out), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '' ? null : $out;
    }

    private static function restrict(DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            self::restrict($child);

            $tag = strtolower($child->tagName);

            if (! in_array($tag, self::ALLOWED, true)) {
                if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'template'], true)) {
                    $node->removeChild($child);

                    continue;
                }
                if (in_array($tag, self::BLOCKS, true)) {
                    $paragraph = $child->ownerDocument->createElement('p');
                    while ($child->firstChild) {
                        $paragraph->appendChild($child->firstChild);
                    }
                    $node->replaceChild($paragraph, $child);

                    continue;
                }
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);

                continue;
            }

            $href = $tag === 'a' ? self::safeHref($child->getAttribute('href')) : null;

            foreach (iterator_to_array($child->attributes) as $attribute) {
                $child->removeAttribute($attribute->name);
            }

            if ($tag === 'a') {
                if ($href === null || trim($child->textContent) === '') {
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);

                    continue;
                }
                $child->setAttribute('href', $href);
                $child->setAttribute('target', '_blank');
                $child->setAttribute('rel', 'noopener noreferrer');
            }
        }
    }

    private static function safeHref(string $href): ?string
    {
        $href = trim($href);

        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', preg_replace('/[\x00-\x20]+/', '', $href) ?? '', $m) !== 1) {
            return null;
        }

        return in_array(strtolower($m[1]), self::SCHEMES, true) ? $href : null;
    }

    private static function autolink(DOMDocument $dom, DOMElement $root): void
    {
        $xpath = new DOMXPath($dom);

        foreach (iterator_to_array($xpath->query('.//text()[not(ancestor::a)]', $root)) as $text) {
            /** @var DOMText $text */
            $parts = preg_split('~(https?://[^\s<>"\']+)~i', $text->data, -1, PREG_SPLIT_DELIM_CAPTURE);

            if ($parts === false || count($parts) < 2) {
                continue;
            }

            $fragment = $dom->createDocumentFragment();

            foreach ($parts as $i => $part) {
                if ($part === '') {
                    continue;
                }
                if ($i % 2 === 0) {
                    $fragment->appendChild($dom->createTextNode($part));

                    continue;
                }
                $trail = '';
                while ($part !== '' && str_contains('.,;:!?)', substr($part, -1))) {
                    $trail = substr($part, -1).$trail;
                    $part = substr($part, 0, -1);
                }
                $a = $dom->createElement('a');
                $a->appendChild($dom->createTextNode($part));
                $a->setAttribute('href', $part);
                $a->setAttribute('target', '_blank');
                $a->setAttribute('rel', 'noopener noreferrer');
                $fragment->appendChild($a);
                if ($trail !== '') {
                    $fragment->appendChild($dom->createTextNode($trail));
                }
            }

            $text->parentNode->replaceChild($fragment, $text);
        }
    }
}
