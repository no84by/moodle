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

namespace core_course\route\schema;

use core\param;
use core\router\schema\objects\array_of_items;
use core\router\schema\objects\scalar_type;
use core\router\schema\objects\schema_object;
use core\router\schema\referenced_object;

/**
 * Schema for a canonical addressable course content field representation.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class field_item extends schema_object implements referenced_object {
    /**
     * Constructor.
     *
     * @param mixed ...$extra Additional schema arguments.
     */
    public function __construct(...$extra) {
        $extra['description'] = 'An addressable course content field with optimistic concurrency hashes and metadata.';
        $extra['content'] = [
            'component' => new scalar_type(param::COMPONENT, required: true, description: 'Component frankenstyle name.'),
            'itemtype' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Item type within the component.'),
            'itemid' => new scalar_type(param::INT, required: true, description: 'Item identifier.'),
            'field' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Field name.'),
            'text' => new scalar_type(param::RAW, required: true, description: 'Raw stored field text (site content).'),
            'format' => new scalar_type(param::INT, required: true, description: 'Moodle text format constant.'),
            'hash' => new scalar_type(param::ALPHANUM, required: true, description: 'Keyed HMAC-SHA256 hash of the field.'),
            'blocks' => new array_of_items(
                itemtype: new multilang_block_item(),
                description: 'Parsed multilingual blocks in order.',
            ),
            'shared' => new scalar_type(param::BOOL, required: true, description: 'Whether text exists outside language blocks.'),
            'languages' => new array_of_items(
                itemtype: new scalar_type(param::ALPHANUMEXT, required: true),
                description: 'Sorted unique language codes present in the field.',
            ),
            'problems' => new array_of_items(
                itemtype: new multilang_problem_item(),
                description: 'Multilingual markup problems detected during parsing.',
            ),
            'files' => new array_of_items(
                itemtype: new content_file_item(),
                description: 'Files stored in the field file area.',
            ),
            'courseid' => new scalar_type(param::INT, required: true, description: 'Owning course ID.'),
            'cmid' => new scalar_type(param::INT, description: 'Course module ID when applicable.'),
            'sectionid' => new scalar_type(param::INT, description: 'Course section ID when applicable.'),
            'viewurl' => new scalar_type(param::URL, required: true, description: 'Canonical Moodle view URL for the item.'),
            'timemodified' => new scalar_type(param::INT, required: true, description: 'Unix timestamp of last modification.'),
            'displayname' => new scalar_type(param::RAW, required: true, description: 'Display name of the item.'),
        ];

        parent::__construct(...$extra);
    }
}
