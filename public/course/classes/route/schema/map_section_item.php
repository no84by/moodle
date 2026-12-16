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
 * Schema for one section entry inside a course content map.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class map_section_item extends schema_object implements referenced_object {
    /**
     * Constructor.
     *
     * @param mixed ...$extra Additional schema arguments.
     */
    public function __construct(...$extra) {
        $extra['description'] = 'A course section entry in the course content map.';
        $extra['content'] = [
            'sectionid' => new scalar_type(param::INT, required: true, description: 'Course section ID.'),
            'number' => new scalar_type(param::INT, required: true, description: 'Section number.'),
            'name' => new scalar_type(param::RAW, required: true, description: 'Section display name.'),
            'visible' => new scalar_type(param::BOOL, required: true, description: 'Whether the section is visible.'),
            'restrictionlang' => new scalar_type(param::ALPHANUMEXT, description: 'Availability language restriction if present.'),
            'fields' => new array_of_items(
                itemtype: new map_field_summary(),
                description: 'Addressable field summaries for this section.',
            ),
            'modules' => new array_of_items(
                itemtype: new map_module_item(),
                description: 'Visible/readable modules inside this section.',
            ),
        ];

        parent::__construct(...$extra);
    }
}
