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

use core\router\schema\objects\etag;
use core\router\schema\referenced_object;
use core\router\schema\response\content\payload_response_type;
use core\router\schema\response\response;
use core_course\route\schema\field_update_result;

/**
 * OpenAPI response definition for a single-field PATCH update with optional post-write ETag header.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class field_update_response extends response implements referenced_object {
    /**
     * Constructor.
     */
    public function __construct() {
        parent::__construct(
            headers: [new etag()],
            content: new payload_response_type(
                schema: new field_update_result(),
            ),
        );
    }
}
