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

use core\exception\invalid_parameter_exception;
use core\param;
use core\router\schema\objects\scalar_type;
use core\router\schema\objects\schema_object;
use core\router\schema\referenced_object;

/**
 * Schema for one edit instruction inside a batch edit request.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class batch_edit_item extends schema_object implements referenced_object {
    /**
     * Constructor.
     *
     * @param mixed ...$extra Additional schema arguments.
     */
    public function __construct(...$extra) {
        $extra['description'] = 'A single field edit entry inside a batch edit request.';
        $extra['content'] = [
            'component' => new scalar_type(param::COMPONENT, required: true, description: 'Component frankenstyle name.'),
            'itemtype' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Item type within the component.'),
            'itemid' => new scalar_type(param::INT, required: true, description: 'Item identifier.'),
            'field' => new scalar_type(param::ALPHANUMEXT, required: true, description: 'Field name.'),
            'text' => new scalar_type(param::RAW, required: true, description: 'Replacement text for the field or block.'),
            'mode' => new scalar_type(param::ALPHA, description: "Write mode: 'replace' (default) or 'lang'."),
            'format' => new scalar_type(param::INT, description: 'Moodle text format constant.'),
            'lang' => new scalar_type(param::ALPHANUMEXT, description: "Target language code when mode is 'lang'."),
            'dialect' => new scalar_type(param::ALPHANUMEXT, description: "Multilingual dialect name (default 'multilang')."),
            'createFallback' => new scalar_type(
                param::BOOL,
                description: 'Wrap blockless text in a fallback language block when adding the first block.',
            ),
            'draftItemId' => new scalar_type(param::INT, description: 'Draft file area ID with uploaded attachments.'),
            'expectedHash' => new scalar_type(
                param::ALPHANUM,
                description: 'Expected keyed HMAC hash of the whole field or target language block.',
            ),
            'force' => new scalar_type(
                param::BOOL,
                description: 'Allow whole-field replacement even when multilingual markup has problems.',
            ),
            'reason' => new scalar_type(param::RAW, required: true, description: 'Audit reason (1 to 255 bytes).'),
        ];

        parent::__construct(...$extra);
    }

    #[\Override]
    public function validate_data(mixed $data) {
        if (!is_array($data)) {
            throw new invalid_parameter_exception('Each edit item must be an object.');
        }

        return parent::validate_data($data);
    }
}
