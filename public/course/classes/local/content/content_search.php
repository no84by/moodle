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
 * Provider-driven text search across one course with SQL prefiltering and PHP matching.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class content_search {
    /** @var int Maximum total hits collected across providers. */
    public const MAXTOTAL = 500;

    /** @var int Default hits per page. */
    public const PERPAGE = 50;

    /** @var int Target excerpt length in bytes. */
    private const EXCERPT = 80;

    /** @var int Maximum regex pattern length in bytes. */
    private const MAXPATTERN = 200;

    /**
     * Search content fields within a course.
     *
     * @param int $courseid Course ID.
     * @param string $needle Plain substring or regular expression body when $regex is true.
     * @param bool $regex Treat $needle as a PCRE regular expression body.
     * @param string|null $prefilter Required plain substring for SQL prefiltering when $regex is true.
     * @param string|null $lang Restrict matching to blocks of this language under $dialect.
     * @param string[] $itemtypes Optional item types filter (empty searches all registered types).
     * @param int $page Zero-based page index.
     * @param int $perpage Hits per page.
     * @param string $dialect Multilingual dialect name when $lang is specified.
     * @return array{total: int, truncated: bool, hits: array} total counts the collected hits; truncated is true when
     *     collection stopped at MAXTOTAL, so the real number of matches is unknown.
     * @throws content_exception On invalid query parameters or missing read capability.
     */
    public static function run(
        int $courseid,
        string $needle,
        bool $regex = false,
        ?string $prefilter = null,
        ?string $lang = null,
        array $itemtypes = [],
        int $page = 0,
        int $perpage = self::PERPAGE,
        string $dialect = 'multilang',
    ): array {
        $coursecontext = \context_course::instance($courseid, IGNORE_MISSING);
        if (!$coursecontext) {
            throw new content_exception('itemnotfound');
        }
        if (!has_capability('moodle/course:contentread', $coursecontext)) {
            throw new content_exception('nocapability');
        }

        if ($needle === '') {
            throw new content_exception('invalidrequest', ['what' => 'needle']);
        }

        $like = $needle;
        $pattern = null;
        if ($regex) {
            if ($prefilter === null || $prefilter === '') {
                throw new content_exception('invalidrequest', ['what' => 'prefilter (required with regex)']);
            }
            $like = $prefilter;
            if (strlen($needle) > self::MAXPATTERN) {
                throw new content_exception('invalidrequest', [
                    'what' => 'needle (longer than ' . self::MAXPATTERN . ' bytes)',
                ]);
            }
            $pattern = '~' . str_replace('~', '\~', $needle) . '~u';
            if (@preg_match($pattern, '') === false) {
                throw new content_exception('invalidrequest', ['what' => 'needle (not a valid regular expression)']);
            }
        }

        $lang = ($lang === null || $lang === '') ? null : str_replace('-', '_', strtolower($lang));
        $dialectimpl = $lang !== null ? dialect_registry::get($dialect) : null;

        $providers = provider_registry::all();
        if ($itemtypes) {
            $valid = [];
            foreach ($providers as $provider) {
                $valid[] = $provider->get_itemtype();
            }
            $valid = array_values(array_unique($valid));
            sort($valid);
            $unknown = array_values(array_diff($itemtypes, $valid));
            if ($unknown) {
                throw new content_exception('invalidrequest', [
                    'what' => get_string('contentapi_invaliditemtypes', 'core_course', (object) [
                        'unknown' => implode(', ', $unknown),
                        'valid' => implode(', ', $valid),
                    ]),
                ]);
            }
        }

        $candidates = [];
        foreach ($providers as $provider) {
            if ($itemtypes && !in_array($provider->get_itemtype(), $itemtypes, true)) {
                continue;
            }
            $fields = array_keys($provider->get_fields());
            if (!$fields) {
                continue;
            }
            $candidates = array_merge($candidates, $provider->search_candidates($courseid, $fields, $like));
        }

        usort($candidates, static fn(array $a, array $b): int => [$a['sort'], $a['field']] <=> [$b['sort'], $b['field']]);

        $hits = [];
        $truncated = false;
        $allowed = [];
        $modinfo = get_fast_modinfo($courseid);
        foreach ($candidates as $candidate) {
            $cmid = (int) ($candidate['cmid'] ?? 0);
            if (!self::visible($modinfo, $candidate, $cmid)) {
                continue;
            }
            if ($cmid > 0) {
                $allowed[$cmid] ??= has_capability('moodle/course:contentread', \context_module::instance($cmid));
                if (!$allowed[$cmid]) {
                    continue;
                }
            }

            $text = (string) $candidate['text'];
            if ($regex && !self::contains($text, (string) $prefilter, $lang, $dialectimpl)) {
                continue;
            }

            foreach (self::matches($text, $pattern, $needle, $lang, $dialectimpl) as [$offset, $length]) {
                $hits[] = [
                    'component' => $candidate['component'],
                    'itemtype' => $candidate['itemtype'],
                    'itemid' => (int) $candidate['itemid'],
                    'field' => $candidate['field'],
                    'offset' => $offset,
                    'excerpt' => self::excerpt($text, $offset, $length),
                    'viewurl' => $candidate['viewurl'],
                ];
                if (count($hits) >= self::MAXTOTAL) {
                    $truncated = true;
                    break 2;
                }
            }
        }

        $perpage = max(1, $perpage);
        $page = max(0, $page);

        return [
            'total' => count($hits),
            'truncated' => $truncated,
            'hits' => array_slice($hits, $page * $perpage, $perpage),
        ];
    }

    /**
     * Whether a search candidate sits in a section and activity the current user can see.
     *
     * @param \core_course\modinfo $modinfo Course module information for the current user.
     * @param array $candidate Search candidate.
     * @param int $cmid Course module ID of the candidate, or 0.
     * @return bool
     */
    private static function visible(\core_course\modinfo $modinfo, array $candidate, int $cmid): bool {
        if ($cmid > 0) {
            return (bool) ($modinfo->get_cms()[$cmid] ?? null)?->uservisible;
        }
        if ($candidate['component'] === 'core_course' && $candidate['itemtype'] === 'section') {
            return (bool) $modinfo->get_section_info_by_id((int) $candidate['itemid'])?->uservisible;
        }
        return true;
    }

    /**
     * Compute byte ranges inside text that should be searched (either whole text or blocks of one language).
     *
     * @param string $text Field text.
     * @param string|null $lang Normalised language code or null.
     * @param multilang_dialect|null $dialect Dialect parser when $lang is set.
     * @return array<int, array{0: int, 1: string}> List of [base byte offset, substring].
     */
    private static function ranges(string $text, ?string $lang, ?multilang_dialect $dialect): array {
        if ($lang === null || $dialect === null) {
            return [[0, $text]];
        }
        $ranges = [];
        foreach ($dialect->parse($text)->spans as $span) {
            if ($span->kind === 'block' && in_array($lang, $span->langs, true)) {
                $ranges[] = [$span->start + strlen($span->opener), $span->text];
            }
        }
        return $ranges;
    }

    /**
     * Check whether the prefilter substring occurs in the target ranges.
     *
     * @param string $text Field text.
     * @param string $prefilter Substring.
     * @param string|null $lang Language filter.
     * @param multilang_dialect|null $dialect Dialect parser.
     * @return bool
     */
    private static function contains(
        string $text,
        string $prefilter,
        ?string $lang,
        ?multilang_dialect $dialect,
    ): bool {
        foreach (self::ranges($text, $lang, $dialect) as [, $part]) {
            if (mb_stripos($part, $prefilter) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Find all match [offset, length] pairs inside the target ranges.
     *
     * @param string $text Field text.
     * @param string|null $pattern Regex pattern or null for case-insensitive literal match.
     * @param string $needle Plain needle.
     * @param string|null $lang Language filter.
     * @param multilang_dialect|null $dialect Dialect parser.
     * @return array<int, array{0: int, 1: int}>
     */
    private static function matches(
        string $text,
        ?string $pattern,
        string $needle,
        ?string $lang,
        ?multilang_dialect $dialect,
    ): array {
        $ranges = self::ranges($text, $lang, $dialect);
        $found = [];
        foreach ($ranges as [$base, $part]) {
            if ($pattern !== null) {
                $ok = preg_match_all($pattern, $part, $matches, PREG_OFFSET_CAPTURE);
                if ($ok === false || preg_last_error() !== PREG_NO_ERROR) {
                    throw new content_exception('invalidrequest', ['what' => 'needle (pattern too complex)']);
                }
                if (!empty($matches[0])) {
                    foreach ($matches[0] as [$match, $offset]) {
                        if ($match !== '') {
                            $found[] = [$base + $offset, strlen($match)];
                        }
                    }
                }
                continue;
            }

            $pos = 0;
            $length = mb_strlen($part);
            $nlen = mb_strlen($needle);
            while ($pos <= $length - $nlen && ($at = mb_stripos($part, $needle, $pos)) !== false) {
                $found[] = [
                    $base + strlen(mb_substr($part, 0, $at)),
                    strlen(mb_substr($part, $at, $nlen)),
                ];
                $pos = $at + max(1, $nlen);
            }
        }
        return $found;
    }

    /**
     * Extract a UTF-8 safe excerpt around a match.
     *
     * @param string $text Field text.
     * @param int $offset Match byte offset.
     * @param int $length Match byte length.
     * @return string
     */
    private static function excerpt(string $text, int $offset, int $length): string {
        $len = strlen($text);
        $start = max(0, $offset - intdiv(max(0, self::EXCERPT - $length), 2));
        $end = min($len, max($start + self::EXCERPT, $offset + $length));
        while ($start > 0 && (ord($text[$start]) & 0xC0) === 0x80) {
            $start--;
        }
        while ($end < $len && (ord($text[$end]) & 0xC0) === 0x80) {
            $end++;
        }
        return substr($text, $start, $end - $start);
    }
}
