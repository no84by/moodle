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

namespace core_course\local\content;

/**
 * Outcome of one content write or rollback operation.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class write_result {
    /** @var string Outcome status: ok, skipped, conflict, refused, or error. */
    public string $status = 'ok';

    /** @var string|null Error code when status is not ok or skipped. */
    public ?string $code = null;

    /** @var string|null Current field or block hash returned on conflict. */
    public ?string $currenthash = null;

    /** @var int|null Recorded revision ID, or null on dry run, skip, or failure. */
    public ?int $revisionid = null;

    /** @var string|null Post-write keyed hash for subsequent optimistic concurrency checks. */
    public ?string $newhash = null;

    /** @var string|null Canonical stored field text after write. */
    public ?string $newtext = null;

    /** @var string|null Post-write HTTP ETag matching the canonical field representation. */
    public ?string $etag = null;

    /** @var array|null Canonical post-write field_item representation. */
    public ?array $fielditem = null;

    /** @var string Moodle view URL for the item. */
    public string $viewurl = '';

    /** @var int Owning course ID, or 0 before scope and capability checks pass. */
    public int $courseid = 0;

    /** @var string Owning course full name, or empty before checks pass. */
    public string $coursename = '';

    /** @var string Display name of the item, or empty before checks pass. */
    public string $displayname = '';

    /** @var string Human-readable outcome message. */
    public string $message = '';

    /** @var string[] Non-fatal post-commit warnings. */
    public array $warnings = [];
}
