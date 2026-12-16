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
 * Value object describing one requested field write.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class write_request {
    /** @var string Component name (for example core_course or mod_page). */
    public string $component = '';

    /** @var string Item type within the component (for example course, section, cm). */
    public string $itemtype = '';

    /** @var int Item identifier. */
    public int $itemid = 0;

    /** @var string Field name. */
    public string $field = '';

    /** @var string Write mode: 'replace' or 'lang'. */
    public string $mode = 'replace';

    /** @var string|null New text for the field or language block. */
    public ?string $text = null;

    /** @var int|null New Moodle text format constant; null preserves the current format. */
    public ?int $format = null;

    /** @var string|null Target language code when mode is 'lang'. */
    public ?string $lang = null;

    /** @var string Multilingual dialect name when mode is 'lang' or validating markup. */
    public string $dialect = 'multilang';

    /** @var bool Wrap blockless text in a fallback block when creating the first language block. */
    public bool $createfallback = false;

    /** @var int|null Draft file area ID holding uploaded attachments for the field. */
    public ?int $draftitemid = null;

    /** @var string|null Expected keyed HMAC hash of the field or target language block. */
    public ?string $expectedhash = null;

    /** @var bool Allow whole-field replacement even when existing/new multilingual markup has problems. */
    public bool $force = false;

    /** @var string Reason recorded in the revision log (1 to 255 bytes). */
    public string $reason = '';

    /** @var int|null Revision this write undoes; checked and marked undone under the field lock (set by undo_service). */
    public ?int $undoesrevisionid = null;

    /** @var bool Skip the expected hash comparison under the field lock (forced undo, set by undo_service). */
    public bool $overwrite = false;
}
