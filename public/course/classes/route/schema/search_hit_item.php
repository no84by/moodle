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
use core\router\schema\objects\scalar_type;
use core\router\schema\objects\schema_object;
use core\router\schema\referenced_object;

/**
 * Schema for one text search match hit within a course.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class search_hit_item extends schema_object implements referenced_object {
    /**
     * Constructor.
     *
     * @param mixed ...$extra Additional schema arguments.
     */
    public function __construct(...$extra) {
        $extra['description'] = 'A matching excerpt within a course content field.';
        $extra['content'] = [
            'component' => new scalar_type(param::COMPONENT, required: true, description: 'Component frankenstyle name.'),
            'itemtype' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Item type within the component.'),
            'itemid' => new scalar_type(param::INT, required: true, description: 'Item identifier.'),
            'field' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Field name.'),
            'offset' => new scalar_type(param::INT, required: true, description: 'Byte offset of the match.'),
            'excerpt' => new scalar_type(param::RAW, required: true, description: 'UTF-8 excerpt surrounding the match.'),
            'viewurl' => new scalar_type(param::URL, required: true, description: 'Canonical Moodle view URL for the item.'),
        ];

        parent::__construct(...$extra);
    }
}
