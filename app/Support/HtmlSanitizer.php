<?php

declare(strict_types=1);

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Allowlist HTML sanitizer for teacher-authored rich text (H6).
 * No external dependency: DOMDocument parsing, formatting tags only,
 * http/https (or relative) links/images, no event handlers or styles.
 * Teacher question diagrams (`<figure class="quiz-figure">` with an
 * embedded raster data:image) are a supported scenario and survive;
 * SVG data URIs do not (script-bearing).
 */
final class HtmlSanitizer
{
    private const ALLOWED = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'ul', 'ol', 'li',
        'blockquote', 'h2', 'h3', 'h4', 'span', 'div', 'table', 'thead',
        'tbody', 'tr', 'td', 'th', 'a', 'img', 'sub', 'sup', 'hr', 'pre', 'code',
        'figure', 'figcaption',
    ];

    /** Max length of an embedded data:image URI (~1.5 MB of image bytes). */
    private const MAX_DATA_IMAGE_LENGTH = 2_000_000;

    /** Tags removed together with their contents. */
    private const DROP_WITH_CONTENT = [
        'script', 'style', 'iframe', 'object', 'embed', 'form', 'input',
        'button', 'textarea', 'select', 'svg', 'math', 'link', 'meta',
        'title', 'head', 'noscript', 'template', 'video', 'audio', 'source',
    ];

    public static function clean(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }
        $html = trim($html);
        if ($html === '') {
            return $html;
        }
        // Plain text (no tags) passes through untouched.
        if (! str_contains($html, '<')) {
            return $html;
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML(
            '<?xml encoding="UTF-8"><div id="__sanitize_root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('__sanitize_root');
        if (! $root) {
            return strip_tags($html);
        }
        self::cleanNode($root);

        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }

        return trim($out);
    }

    private static function cleanNode(DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes ?? []) as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
                $child->parentNode?->removeChild($child);
                continue;
            }

            self::cleanNode($child);

            if (! in_array($tag, self::ALLOWED, true)) {
                // Unwrap: keep children, drop the tag itself.
                while ($child->firstChild) {
                    $child->parentNode?->insertBefore($child->firstChild, $child);
                }
                $child->parentNode?->removeChild($child);
                continue;
            }

            self::cleanAttributes($child, $tag);
        }
    }

    private static function cleanAttributes(DOMElement $element, string $tag): void
    {
        $allowed = match ($tag) {
            'a' => ['href', 'title', 'target'],
            'img' => ['src', 'alt', 'width', 'height'],
            'figure' => ['class'],
            'td', 'th' => ['colspan', 'rowspan'],
            default => [],
        };

        foreach (iterator_to_array($element->attributes ?? []) as $attr) {
            if (! in_array(strtolower($attr->name), $allowed, true)) {
                $element->removeAttribute($attr->name);
            }
        }

        if ($tag === 'a') {
            $href = trim($element->getAttribute('href'));
            if (! self::safeUrl($href, allowMailto: true)) {
                $element->removeAttribute('href');
            }
            if ($element->getAttribute('target') === '_blank') {
                $element->setAttribute('rel', 'noopener noreferrer');
            } else {
                $element->removeAttribute('target');
            }
        }

        if ($tag === 'figure' && $element->getAttribute('class') !== 'quiz-figure') {
            $element->removeAttribute('class');
        }

        if ($tag === 'img') {
            $src = trim($element->getAttribute('src'));
            if (! self::safeUrl($src) && ! self::safeDataImage($src)) {
                $element->parentNode?->removeChild($element);
                return;
            }
            foreach (['width', 'height'] as $dimension) {
                $value = $element->getAttribute($dimension);
                if ($value !== '' && ! ctype_digit($value)) {
                    $element->removeAttribute($dimension);
                }
            }
        }
    }

    /** Embedded raster diagram only: no SVG, strict base64, size-capped. */
    private static function safeDataImage(string $url): bool
    {
        if (strlen($url) > self::MAX_DATA_IMAGE_LENGTH) {
            return false;
        }

        return preg_match(
            '#^data:image/(?:png|jpe?g|gif|webp);base64,[A-Za-z0-9+/]+={0,2}$#',
            $url,
        ) === 1;
    }

    private static function safeUrl(string $url, bool $allowMailto = false): bool
    {
        if ($url === '') {
            return false;
        }
        // Relative URLs (but not protocol-relative //host).
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return true;
        }
        if (str_starts_with($url, '#')) {
            return true;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        return in_array($scheme, $allowMailto ? ['http', 'https', 'mailto'] : ['http', 'https'], true);
    }
}
