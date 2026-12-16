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
 * Schema for one entry in a batch field read response (with uniform error masking).
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class field_batch_result_item extends schema_object implements referenced_object {
    /**
     * Constructor.
     *
     * @param mixed ...$extra Additional schema arguments.
     */
    public function __construct(...$extra) {
        $extra['description'] = 'Result entry for one requested field in a batch field read.';
        $extra['content'] = [
            'ok' => new scalar_type(param::BOOL, required: true, description: 'Whether the field was read successfully.'),
            'component' => new scalar_type(param::COMPONENT, required: true, description: 'Component frankenstyle name.'),
            'itemtype' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Item type within the component.'),
            'itemid' => new scalar_type(param::INT, required: true, description: 'Item identifier.'),
            'field' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Field name.'),
            'item' => new field_item(),
            'code' => new scalar_type(param::ALPHANUMEXT, description: 'Uniform error code when ok is false.'),
            'error' => new scalar_type(param::RAW, description: 'Masked error message when ok is false.'),
        ];

        parent::__construct(...$extra);
    }
}
