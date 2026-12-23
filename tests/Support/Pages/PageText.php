<?php

declare(strict_types=1);

namespace Tests\Support\Pages;

use Dom\Element;
use Dom\Node;
use Dom\Text;

/**
 * What a reader of a page sees, as lines of text: one line per table row (cells joined with ` | `) and one per block of
 * text. Team colours, which the pages show without any text, appear as `[team N]`.
 */
final class PageText
{
    /** Elements that start a line of their own. */
    private const string BLOCKS = 'address, article, aside, caption, div, footer, h1, h2, h3, h4, h5, h6, header, li, main, nav, ol, p, section, table, tbody, thead, tr, ul';

    /** Elements whose content no reader sees. */
    private const array HIDDEN = ['script', 'style', 'template', 'symbol', 'defs', 'noscript'];

    /** @return list<string> */
    public static function lines(Element $root): array {
        $lines = [];
        self::walk($root, $lines);
        return $lines;
    }

    /**
     * The child elements: `Dom\Element::$children` only exists from PHP 8.5.
     *
     * @return list<Element>
     */
    public static function elements(Element $element): array {
        $elements = [];
        foreach ($element->childNodes as $child) {
            if ($child instanceof Element) {
                $elements[] = $child;
            }
        }
        return $elements;
    }

    /** The text of one element on a single line, with the team colours it shows. */
    public static function inline(Element $element): string {
        $parts = [];
        self::collect($element, $parts);
        return trim((string) preg_replace('/\s+/u', ' ', implode(' ', $parts)));
    }

    /** @param list<string> $lines */
    private static function walk(Element $element, array &$lines): void {
        if (strtolower($element->tagName) === 'tr') {
            $cells = [];
            foreach (self::elements($element) as $cell) {
                $cells[] = self::inline($cell);
            }
            $lines[] = implode(' | ', $cells);
            return;
        }
        if ($element->querySelector(self::BLOCKS) === null) {
            $line = self::inline($element);
            if ($line !== '') {
                $lines[] = $line;
            }
            return;
        }
        foreach ($element->childNodes as $child) {
            if ($child instanceof Element) {
                if ( ! in_array(strtolower($child->tagName), self::HIDDEN, true)) {
                    self::walk($child, $lines);
                }
            } elseif ($child instanceof Text && trim($child->data) !== '') {
                $lines[] = trim((string) preg_replace('/\s+/u', ' ', $child->data));
            }
        }
    }

    /** @param list<string> $parts */
    private static function collect(Node $node, array &$parts): void {
        if ($node instanceof Text) {
            if (trim($node->data) !== '') {
                $parts[] = trim($node->data);
            }
            return;
        }
        if ( ! $node instanceof Element || in_array(strtolower($node->tagName), self::HIDDEN, true)) {
            return;
        }
        $class = (string) $node->getAttribute('class');
        if (preg_match('/(?:bg|text)-team-(?:evo\d-)?(\d+)\b/', $class, $match) === 1) {
            $parts[] = '[team ' . $match[1] . ']';
        }
        if (preg_match('/--team-color:\s*var\((--[\w-]+)\)/', (string) $node->getAttribute('style'), $match) === 1) {
            $parts[] = '[' . $match[1] . ']';
        }
        foreach ($node->childNodes as $child) {
            self::collect($child, $parts);
        }
    }
}
