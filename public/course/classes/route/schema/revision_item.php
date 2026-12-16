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
 * Schema for a Content API revision record (metadata in lists, full text in single-revision reads).
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class revision_item extends schema_object implements referenced_object {
    /**
     * Constructor.
     *
     * @param mixed ...$extra Additional schema arguments.
     */
    public function __construct(...$extra) {
        $extra['description'] = 'An audited course content revision entry.';
        $extra['content'] = [
            'id' => new scalar_type(param::INT, required: true, description: 'Revision ID.'),
            'batchId' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Batch UUID.'),
            'component' => new scalar_type(param::COMPONENT, required: true, description: 'Component frankenstyle name.'),
            'itemType' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Item type within the component.'),
            'itemId' => new scalar_type(param::INT, required: true, description: 'Item identifier.'),
            'courseId' => new scalar_type(param::INT, required: true, description: 'Owning course ID.'),
            'field' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Field name.'),
            'mode' => new scalar_type(param::ALPHA, required: true, description: "Write mode ('replace' or 'lang')."),
            'lang' => new scalar_type(param::ALPHANUMEXT, description: "Target language code when mode is 'lang'."),
            'oldHash' => new scalar_type(param::ALPHANUM, required: true, description: 'Keyed hash before the write.'),
            'newHash' => new scalar_type(param::ALPHANUM, required: true, description: 'Keyed hash after the write.'),
            'userId' => new scalar_type(param::INT, required: true, description: 'User ID who performed the write (0 if erased).'),
            'timeCreated' => new scalar_type(param::INT, required: true, description: 'Unix timestamp of creation.'),
            'reason' => new scalar_type(param::RAW, required: true, description: 'Audit reason.'),
            'undoneBy' => new scalar_type(param::INT, description: 'Revision ID that undid this revision, if any.'),
            'oldText' => new scalar_type(param::RAW, description: 'Previous field text (included on single-revision reads).'),
            'oldFormat' => new scalar_type(param::INT, description: 'Previous Moodle text format constant.'),
            'newText' => new scalar_type(param::RAW, description: 'Updated field text (included on single-revision reads).'),
            'newFormat' => new scalar_type(param::INT, description: 'Updated Moodle text format constant.'),
        ];

        parent::__construct(...$extra);
    }
}
