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
 * Schema for stored file metadata attached to a content field area.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class content_file_item extends schema_object implements referenced_object {
    /**
     * Constructor.
     *
     * @param mixed ...$extra Additional schema arguments.
     */
    public function __construct(...$extra) {
        $extra['description'] = 'Metadata for a file stored in the field file area.';
        $extra['content'] = [
            'fileid' => new scalar_type(param::INT, required: true, description: 'Stored file ID.'),
            'filename' => new scalar_type(param::RAW, required: true, description: 'File name.'),
            'filesize' => new scalar_type(param::INT, required: true, description: 'File size in bytes.'),
            'mimetype' => new scalar_type(param::RAW, required: true, description: 'MIME type.'),
            'filepath' => new scalar_type(param::RAW, required: true, description: 'Directory path within the file area.'),
            'contextid' => new scalar_type(param::INT, required: true, description: 'Owning Moodle context ID.'),
            'component' => new scalar_type(param::COMPONENT, required: true, description: 'File area component.'),
            'filearea' => new scalar_type(param::AREA, required: true, description: 'File area name.'),
            'itemid' => new scalar_type(param::INT, required: true, description: 'File area item ID.'),
        ];

        parent::__construct(...$extra);
    }
}
