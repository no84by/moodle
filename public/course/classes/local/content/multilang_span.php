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
 * One span of a parsed multilingual field: either shared text or a language block.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class multilang_span {
    /**
     * Constructor.
     *
     * @param string $kind Either 'shared' or 'block'.
     * @param string[] $langs Lowercased normalised language codes (empty for shared spans).
     * @param string $text Inner text for a block, or raw text for a shared span.
     * @param int $start Start byte offset in the field text (including opener).
     * @param int $end End byte offset in the field text (including closer).
     * @param string $opener Exact original opener tag bytes (blocks only).
     * @param string $closer Exact original closer tag bytes (blocks only).
     */
    public function __construct(
        /** @var string Span kind ('shared' or 'block'). */
        public readonly string $kind,
        /** @var string[] Language codes for this span. */
        public readonly array $langs,
        /** @var string Inner text or shared text. */
        public readonly string $text,
        /** @var int Start byte offset. */
        public readonly int $start,
        /** @var int End byte offset. */
        public readonly int $end,
        /** @var string Original opener bytes. */
        public readonly string $opener = '',
        /** @var string Original closer bytes. */
        public readonly string $closer = '',
    ) {
    }

    /**
     * Render the exact bytes of this span.
     *
     * @return string
     */
    public function render(): string {
        return $this->opener . $this->text . $this->closer;
    }
}
