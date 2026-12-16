<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace core_course\local\content;

/**
 * Multilingual dialect for Moodle's core filter_multilang markup.
 *
 * Supports `<span lang="xx" class="multilang">...</span>` (in either attribute order,
 * preserving inner non-multilang HTML `<span>` elements) and legacy `<lang lang="xx">...</lang>`.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class span_multilang_dialect implements multilang_dialect {
    /** @var string Tokenizer matching span/lang opening and closing tags. */
    private const TAG_PATTERN = '/<(\/?)(span|lang)\b([^>]*)>/i';

    #[\Override]
    public function get_name(): string {
        return 'multilang';
    }

    #[\Override]
    public function parse(string $text): multilang_parse {
        preg_match_all(self::TAG_PATTERN, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $spans = [];
        $problems = [];
        $sharedstart = 0;
        $open = null;

        foreach ($matches as $tagmatch) {
            $raw = $tagmatch[0][0];
            $offset = $tagmatch[0][1];
            $isclosing = $tagmatch[1][0] === '/';
            $tagname = strtolower($tagmatch[2][0]);
            $attrs = $tagmatch[3][0];

            if (!$isclosing) {
                $lang = $this->extract_multilang_lang($tagname, $attrs);
                if ($lang !== null) {
                    if ($open !== null) {
                        $problems[] = $this->problem('nested', $offset);
                        if ($open['tag'] === 'span' && $tagname === 'span') {
                            $open['depth']++;
                        }
                        continue;
                    }
                    if ($offset > $sharedstart) {
                        $spans[] = new multilang_span(
                            'shared',
                            [],
                            substr($text, $sharedstart, $offset - $sharedstart),
                            $sharedstart,
                            $offset,
                        );
                    }
                    $sharedstart = $offset;
                    $open = [
                        'offset' => $offset,
                        'opener' => $raw,
                        'tag' => $tagname,
                        'lang' => $lang,
                        'depth' => 0,
                    ];
                    continue;
                }

                if ($open !== null && $open['tag'] === 'span' && $tagname === 'span') {
                    $open['depth']++;
                }
                continue;
            }

            if ($open === null) {
                if ($tagname === 'lang') {
                    $problems[] = $this->problem('unbalanced', $offset);
                }
                continue;
            }

            if ($tagname !== $open['tag']) {
                continue;
            }

            if ($open['tag'] === 'span' && $open['depth'] > 0) {
                $open['depth']--;
                continue;
            }

            $end = $offset + strlen($raw);
            $innerstart = $open['offset'] + strlen($open['opener']);
            $inner = substr($text, $innerstart, $offset - $innerstart);
            if ($inner === '' && $open['lang'] === 'other') {
                $problems[] = $this->problem('emptyfallback', $open['offset']);
            }
            $spans[] = new multilang_span(
                'block',
                [$open['lang']],
                $inner,
                $open['offset'],
                $end,
                $open['opener'],
                $raw,
            );
            $open = null;
            $sharedstart = $end;
        }

        if ($open !== null) {
            $problems[] = $this->problem('unbalanced', $open['offset']);
        }

        if ($sharedstart < strlen($text)) {
            $spans[] = new multilang_span(
                'shared',
                [],
                substr($text, $sharedstart),
                $sharedstart,
                strlen($text),
            );
        }

        usort($problems, static fn(array $a, array $b): int => $a['offset'] <=> $b['offset']);
        return new multilang_parse($spans, $problems);
    }

    #[\Override]
    public function replace_block(
        multilang_parse $parse,
        string $lang,
        string $newtext,
        bool $createfallback = false,
    ): string {
        if ($parse->problems) {
            $problem = $parse->problems[0];
            throw new content_exception('multilang_' . $problem['code'], ['offset' => $problem['offset']]);
        }

        if (preg_match_all(self::TAG_PATTERN, $newtext, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            // A stray closing tag would end the target block early and leave the rest as shared text.
            $depth = ['span' => 0, 'lang' => 0];
            foreach ($matches as $tagmatch) {
                $tagname = strtolower($tagmatch[2][0]);
                if ($tagmatch[1][0] === '') {
                    if ($this->extract_multilang_lang($tagname, $tagmatch[3][0]) !== null) {
                        throw new content_exception('multilang_nested', ['offset' => $tagmatch[0][1]]);
                    }
                    if (!str_ends_with(rtrim($tagmatch[3][0]), '/')) {
                        $depth[$tagname]++;
                    }
                } else if (--$depth[$tagname] < 0) {
                    throw new content_exception('multilang_unbalanced', ['offset' => $tagmatch[0][1]]);
                }
            }
            if ($depth['span'] !== 0 || $depth['lang'] !== 0) {
                throw new content_exception('multilang_unbalanced', ['offset' => strlen($newtext)]);
            }
        }

        $normalised = str_replace('-', '_', strtolower($lang));
        $lastblock = null;
        foreach ($parse->spans as $i => $span) {
            if ($span->kind === 'block') {
                $lastblock = $i;
            }
        }

        if ($lastblock === null) {
            if (!$createfallback) {
                throw new content_exception('multilang_nomlangblocks', ['offset' => 0]);
            }
            $old = $parse->render();
            $wrapped = ($normalised === 'other' || trim($old) === '')
                ? ''
                : $this->format_block('other', $old);
            return $wrapped . $this->format_block($normalised, $newtext);
        }

        $target = $parse->find_block_index($normalised);
        $out = '';
        foreach ($parse->spans as $i => $span) {
            if ($i === $target) {
                $out .= $span->opener . $newtext . $span->closer;
            } else {
                $out .= $span->render();
            }
            if ($target === null && $i === $lastblock) {
                $out .= $this->format_block($normalised, $newtext);
            }
        }

        return $out;
    }

    /**
     * Format a canonical span multilang block.
     *
     * @param string $lang Normalised language code.
     * @param string $text Inner block text.
     * @return string
     */
    private function format_block(string $lang, string $text): string {
        return '<span lang="' . $lang . '" class="multilang">' . $text . '</span>';
    }

    /**
     * Extract the normalised language code if a tag is a multilang opener, or return null.
     *
     * @param string $tagname Lowercase tag name ('span' or 'lang').
     * @param string $attrs Raw attribute string.
     * @return string|null
     */
    private function extract_multilang_lang(string $tagname, string $attrs): ?string {
        if (!preg_match('/(?:^|\s)lang\s*=\s*(?:"([a-zA-Z0-9_-]+)"|\'([a-zA-Z0-9_-]+)\')/i', $attrs, $langmatch)) {
            return null;
        }
        $lang = $langmatch[1] !== '' ? $langmatch[1] : ($langmatch[2] ?? '');
        if ($lang === '') {
            return null;
        }
        if ($tagname === 'lang') {
            return str_replace('-', '_', strtolower($lang));
        }
        if (!preg_match('/(?:^|\s)class\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $attrs, $classmatch)) {
            return null;
        }
        $classes = $classmatch[1] !== '' ? $classmatch[1] : ($classmatch[2] ?? '');
        if (!preg_match('/(?:^|\s)multilang(?:\s|$)/i', $classes)) {
            return null;
        }
        return str_replace('-', '_', strtolower($lang));
    }

    /**
     * Build a structured parse problem record.
     *
     * @param string $code Problem code (nested, unbalanced, emptyfallback).
     * @param int $offset Byte offset.
     * @return array{code: string, offset: int, message: string}
     */
    private function problem(string $code, int $offset): array {
        return [
            'code' => $code,
            'offset' => $offset,
            'message' => get_string('contentapi_multilang_' . $code, 'core_course', (object) ['offset' => $offset]),
        ];
    }
}
