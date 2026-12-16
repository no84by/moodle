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

namespace core_course\route\responses;

use core\router\schema\objects\array_of_items;
use core\router\schema\objects\schema_object;
use core\router\schema\referenced_object;
use core\router\schema\response\content\payload_response_type;
use core\router\schema\response\response;
use core_course\route\schema\field_batch_result_item;

/**
 * OpenAPI response definition for a batch field read request.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class field_batch_response extends response implements referenced_object {
    /**
     * Constructor.
     */
    public function __construct() {
        parent::__construct(
            content: new payload_response_type(
                schema: new schema_object(
                    content: [
                        'results' => new array_of_items(
                            itemtype: new field_batch_result_item(),
                            description: 'Ordered field read results matching the requested items.',
                        ),
                    ],
                ),
            ),
        );
    }
}
