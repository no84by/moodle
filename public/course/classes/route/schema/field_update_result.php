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
use core\router\schema\specification;

/**
 * Schema for a single-field PATCH update response (covering both dryRun and committed writes).
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class field_update_result extends schema_object implements referenced_object {
    /**
     * Constructor.
     *
     * @param mixed ...$extra Additional schema arguments.
     */
    public function __construct(...$extra) {
        $extra['description'] = 'Outcome of a single-field PATCH update, including dry-run metadata and committed field state.';
        $extra['content'] = [
            'dryRun' => new scalar_type(param::BOOL, required: true, description: 'Whether the request ran as a dry run.'),
            'status' => new scalar_type(param::ALPHA, required: true, description: 'Outcome status (ok).'),
            'message' => new scalar_type(param::RAW, required: true, description: 'Human-readable outcome message.'),
            'batchId' => new scalar_type(
                param::ALPHANUMEXT,
                required: true,
                description: 'Batch UUID correlated with this update.',
            ),
            'revisionId' => new scalar_type(param::INT, description: 'Recorded revision ID, or null on dry run.'),
            'newHash' => new scalar_type(param::ALPHANUM, description: 'Post-write keyed HMAC hash, or null on dry run.'),
            'newText' => new scalar_type(param::RAW, description: 'Canonical stored field text (or proposed text on dry run).'),
            'etag' => new scalar_type(param::RAW, description: 'Post-write HTTP ETag matching GET, or null on dry run.'),
            'item' => new field_item(),
            'warnings' => new array_of_items(
                itemtype: new scalar_type(param::RAW, required: true),
                description: 'Non-fatal post-commit warnings.',
            ),
        ];

        parent::__construct(...$extra);
    }

    #[\Override]
    public function get_openapi_description(
        specification $api,
        ?string $path = null,
    ): ?\stdClass {
        $description = parent::get_openapi_description($api, $path);

        // A dry run reports no revision, hash, ETag or committed item.
        $description->properties->revisionId->type = ['integer', 'null'];
        $description->properties->newHash->type = ['string', 'null'];
        $description->properties->etag->type = ['string', 'null'];
        $description->properties->item = (object) [
            'oneOf' => [
                $description->properties->item,
                (object) ['type' => 'null'],
            ],
        ];

        return $description;
    }
}
