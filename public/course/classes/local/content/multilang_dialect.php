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
 * Contract for multilingual markup dialects supported by the Course Content API.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface multilang_dialect {
    /**
     * Return the canonical identifier for this dialect (for example 'multilang').
     *
     * @return string
     */
    public function get_name(): string;

    /**
     * Parse field text into ordered spans and any structural problems.
     *
     * @param string $text Raw field text.
     * @return multilang_parse
     */
    public function parse(string $text): multilang_parse;

    /**
     * Rebuild field text with one language block replaced, appended, or wrapped with a fallback.
     *
     * @param multilang_parse $parse Parsed structure of the existing field text.
     * @param string $lang Target language code.
     * @param string $newtext Replacement text for the target language block.
     * @param bool $createfallback Whether to wrap blockless text in a fallback block before adding $lang.
     * @return string Updated field text.
     * @throws content_exception When existing markup has problems, $newtext contains nested tags, or blocks are absent.
     */
    public function replace_block(
        multilang_parse $parse,
        string $lang,
        string $newtext,
        bool $createfallback = false,
    ): string;
}
