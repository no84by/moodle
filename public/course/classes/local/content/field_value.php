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
 * A text field value paired with its Moodle text format.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class field_value {
    /**
     * Constructor.
     *
     * @param string $text Field text.
     * @param int $format Moodle text format constant.
     */
    public function __construct(
        /** @var string Field text. */
        public string $text,
        /** @var int Moodle text format. */
        public int $format,
    ) {
    }

    /**
     * Return the keyed HMAC-SHA256 hash of this field value.
     *
     * @return string
     */
    public function hash(): string {
        return content_hash::field($this->text, $this->format);
    }
}
