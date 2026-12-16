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
 * Resolved content item metadata returned by a content provider.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class content_item {
    /** @var int Item identifier within the component and item type. */
    public int $itemid;

    /** @var int Course ID that owns this item. */
    public int $courseid;

    /** @var \context Moodle context for capability and file operations. */
    public \context $context;

    /** @var int|null Course module ID, if the item belongs to a course module. */
    public ?int $cmid = null;

    /** @var int|null Section ID, if applicable. */
    public ?int $sectionid = null;

    /** @var string Canonical Moodle view URL for the item. */
    public string $viewurl = '';

    /** @var int Last modified timestamp. */
    public int $timemodified = 0;

    /** @var string Human-readable display name. */
    public string $displayname = '';
}
