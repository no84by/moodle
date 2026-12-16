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
 * Schema for a child content item attached to a course module (such as a lesson page or answer).
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class map_child_item extends schema_object implements referenced_object {
    /**
     * Constructor.
     *
     * @param mixed ...$extra Additional schema arguments.
     */
    public function __construct(...$extra) {
        $extra['description'] = 'A child content item owned by a course module.';
        $extra['content'] = [
            'component' => new scalar_type(param::COMPONENT, required: true, description: 'Component frankenstyle name.'),
            'itemtype' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Child item type.'),
            'itemid' => new scalar_type(param::INT, required: true, description: 'Child item ID.'),
            'displayname' => new scalar_type(param::RAW, required: true, description: 'Child item display name.'),
            'languages' => new array_of_items(
                itemtype: new scalar_type(param::ALPHANUMEXT, required: true),
                description: 'Sorted language codes across the child item fields.',
            ),
            'fields' => new array_of_items(
                itemtype: new map_field_summary(),
                description: 'Addressable field summaries for this child item.',
            ),
        ];

        parent::__construct(...$extra);
    }
}
