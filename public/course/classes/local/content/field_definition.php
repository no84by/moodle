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
 * Metadata describing an addressable field on a content provider.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class field_definition {
    /**
     * Constructor.
     *
     * @param bool $hasformat Whether the field stores an associated Moodle text format.
     * @param string|null $filearea File area name if the field supports embedded files, or null.
     * @param int|null $maxlength Maximum length in characters, or null if unbounded by column size.
     * @param bool $fileareaperitem True when files in the area are keyed by itemid rather than 0.
     */
    public function __construct(
        /** @var bool Whether the field has a format column. */
        public readonly bool $hasformat = false,
        /** @var string|null Associated file area name, or null. */
        public readonly ?string $filearea = null,
        /** @var int|null Maximum character length, or null. */
        public readonly ?int $maxlength = null,
        /** @var bool Whether area files are stored under the item's ID instead of 0. */
        public readonly bool $fileareaperitem = false,
    ) {
    }
}
