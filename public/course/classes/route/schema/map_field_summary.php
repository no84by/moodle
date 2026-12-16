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
 * Schema for one field summary inside a course content map.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class map_field_summary extends schema_object implements referenced_object {
    /**
     * Constructor.
     *
     * @param mixed ...$extra Additional schema arguments.
     */
    public function __construct(...$extra) {
        $extra['description'] = 'Summary of an addressable field in the course map.';
        $extra['content'] = [
            'field' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Field name.'),
            'languages' => new array_of_items(
                itemtype: new scalar_type(param::ALPHANUMEXT, required: true),
                description: 'Sorted language codes present in the field.',
            ),
            'hash' => new scalar_type(param::ALPHANUM, required: true, description: 'Keyed HMAC-SHA256 hash of the field.'),
            'hasfiles' => new scalar_type(param::BOOL, required: true, description: 'Whether the field has stored area files.'),
        ];

        parent::__construct(...$extra);
    }
}
