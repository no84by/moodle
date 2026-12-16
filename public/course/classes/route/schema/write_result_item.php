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
 * Schema for the outcome of a single write, undo, or rollback item.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class write_result_item extends schema_object implements referenced_object {
    /**
     * Constructor.
     *
     * @param mixed ...$extra Additional schema arguments.
     */
    public function __construct(...$extra) {
        $extra['description'] = 'Outcome of one field write, undo, or rollback operation.';
        $extra['content'] = [
            'component' => new scalar_type(param::COMPONENT, required: true, description: 'Component frankenstyle name.'),
            'itemType' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Item type within the component.'),
            'itemId' => new scalar_type(param::INT, required: true, description: 'Item identifier.'),
            'field' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Field name.'),
            'status' => new scalar_type(
                param::ALPHA,
                required: true,
                description: 'Outcome status: ok, skipped, conflict, refused, or error.',
            ),
            'code' => new scalar_type(param::ALPHANUMEXT, description: 'Short error code when status is not ok or skipped.'),
            'currentHash' => new scalar_type(param::ALPHANUM, description: 'Current field or block hash on conflict.'),
            'revisionId' => new scalar_type(param::INT, description: 'Recorded revision ID, or null on dry run or failure.'),
            'sourceRevisionId' => new scalar_type(param::INT, description: 'Original revision ID when undoing or rolling back.'),
            'newHash' => new scalar_type(param::ALPHANUM, description: 'Post-write keyed hash, or null on dry run or failure.'),
            'newText' => new scalar_type(param::RAW, description: 'Canonical stored field text after write.'),
            'etag' => new scalar_type(param::RAW, description: 'Post-write HTTP ETag matching GET.'),
            'viewUrl' => new scalar_type(param::URL, description: 'Canonical Moodle view URL for the item.'),
            'courseId' => new scalar_type(param::INT, description: 'Owning course ID (0 before access checks pass).'),
            'courseName' => new scalar_type(param::RAW, description: 'Owning course full name.'),
            'displayName' => new scalar_type(param::RAW, description: 'Display name of the item.'),
            'message' => new scalar_type(param::RAW, required: true, description: 'Human-readable outcome message.'),
            'warnings' => new array_of_items(
                itemtype: new scalar_type(param::RAW, required: true),
                description: 'Non-fatal post-commit warnings.',
            ),
            'batchId' => new scalar_type(param::ALPHANUMEXT, description: 'Batch UUID for single rollback responses.'),
        ];

        parent::__construct(...$extra);
    }
}
