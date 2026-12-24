<?php

namespace App\Support;

use DOMDocument;
use DOMElement;

/** Keeps the drawing of an SVG and throws everything else away: scripts, links, outside files, style sheets. */
class Svg
{
    private const TAGS = ['svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'defs', 'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask', 'title', 'desc', 'symbol', 'use', 'text', 'tspan'];

    private const ATTRIBUTES = '/^(id|d|x|y|x1|y1|x2|y2|cx|cy|r|rx|ry|fx|fy|dx|dy|width|height|viewbox|points|transform|fill|fill-(opacity|rule)|stroke|stroke-[a-z]+|opacity|offset|stop-(color|opacity)|gradientunits|gradienttransform|spreadmethod|clip-path|clip-rule|clippathunits|mask|maskunits|preserveaspectratio|font-[a-z]+|text-anchor|letter-spacing|xmlns|version)$/i';

    public static function clean(string $source): ?string
    {
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $source)) {
            return null;
        }
        $page = new DOMDocument;
        if (! @$page->loadXML($source, LIBXML_NONET) || strtolower((string) $page->documentElement?->localName) !== 'svg') {
            return null;
        }
        self::walk($page->documentElement);

        return $page->saveXML($page->documentElement) ?: null;
    }

    private static function walk(DOMElement $element): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            $inside = in_array(strtolower($attribute->nodeName), ['href', 'xlink:href'], true) && preg_match('/^#[\w-]+$/', $attribute->value);
            if (! $inside && (! preg_match(self::ATTRIBUTES, $attribute->nodeName) || (str_contains(strtolower($attribute->value), 'url(') && ! preg_match('/^url\(#[\w-]+\)$/', trim($attribute->value))))) {
                $element->removeAttributeNode($attribute);
            }
        }
        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof DOMElement && in_array(strtolower((string) $child->localName), self::TAGS, true)) {
                self::walk($child);
            } elseif ($child->nodeType !== XML_TEXT_NODE) {
                $element->removeChild($child);
            }
        }
    }
}
