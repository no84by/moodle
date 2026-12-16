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
 * Schema for one course module entry inside a course content map section.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class map_module_item extends schema_object implements referenced_object {
    /**
     * Constructor.
     *
     * @param mixed ...$extra Additional schema arguments.
     */
    public function __construct(...$extra) {
        $extra['description'] = 'A course module entry in the course content map.';
        $extra['content'] = [
            'cmid' => new scalar_type(param::INT, required: true, description: 'Course module ID.'),
            'modname' => new scalar_type(param::PLUGIN, required: true, description: 'Activity module name.'),
            'name' => new scalar_type(param::RAW, required: true, description: 'Module display name.'),
            'visible' => new scalar_type(param::BOOL, required: true, description: 'Whether the module is visible.'),
            'restrictionlang' => new scalar_type(param::ALPHANUMEXT, description: 'Availability language restriction if present.'),
            'component' => new scalar_type(param::COMPONENT, required: true, description: 'Module component name.'),
            'itemtype' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Module item type (cm).'),
            'fields' => new array_of_items(
                itemtype: new map_field_summary(),
                description: 'Addressable field summaries for this module.',
            ),
            'children' => new array_of_items(
                itemtype: new map_child_item(),
                description: 'Child content items (such as lesson pages and answers).',
            ),
        ];

        parent::__construct(...$extra);
    }
}
