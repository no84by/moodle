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
 * Contract for a content provider exposing addressable text fields in a course.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface content_provider {
    /**
     * Frankenstyle component name (for example core_course or mod_page).
     *
     * @return string
     */
    public function get_component(): string;

    /**
     * Item type name within the component (for example course, section, cm, page).
     *
     * @return string
     */
    public function get_itemtype(): string;

    /**
     * Return writable field definitions keyed by field name.
     *
     * @return array<string, field_definition>
     */
    public function get_fields(): array;

    /**
     * Load item metadata and resolve its owning course and context.
     *
     * @param int $itemid Item identifier.
     * @return content_item
     * @throws \dml_missing_record_exception|content_exception If the item does not exist.
     */
    public function load(int $itemid): content_item;

    /**
     * Read the current value and format of one field on a loaded item.
     *
     * @param content_item $item Loaded item.
     * @param string $field Field name.
     * @return field_value
     */
    public function read(content_item $item, string $field): field_value;

    /**
     * Validate and optionally normalise a candidate field value without mutating storage.
     *
     * @param content_item $item Loaded item.
     * @param string $field Field name.
     * @param field_value $new Candidate value.
     * @return field_value Validated (and possibly normalised) value.
     * @throws content_exception When the value is invalid.
     */
    public function validate(content_item $item, string $field, field_value $new): field_value;

    /**
     * Persist an updated field value inside the writer's delegated transaction.
     *
     * @param content_item $item Loaded item.
     * @param string $field Field name.
     * @param field_value $new Validated new value.
     * @param int|null $draftitemid Caller draft area ID for files, or null.
     */
    public function write(content_item $item, string $field, field_value $new, ?int $draftitemid): void;

    /**
     * Native Moodle capabilities required in the item's context to write the given field.
     *
     * @param string $field Field name.
     * @return string[]
     */
    public function get_required_capabilities(string $field): array;

    /**
     * Post-commit hook for cache invalidation and Moodle event emission.
     *
     * @param content_item $item Loaded item.
     * @param string $field Field name.
     */
    public function after_commit(content_item $item, string $field): void;

    /**
     * Return SQL-prefiltered search candidate records for this provider in a course.
     *
     * Each returned array contains:
     *   component, itemtype, itemid, field, text, viewurl, sort (array), cmid (int, 0 if not module-scoped).
     *
     * @param int $courseid Course ID.
     * @param string[] $fields Validated field names to search.
     * @param string $like Plain substring for SQL LIKE prefiltering.
     * @return array<int, array<string, mixed>>
     */
    public function search_candidates(int $courseid, array $fields, string $like): array;

    /**
     * Return course map descriptors for all items owned by this provider in a course.
     *
     * Each entry contains:
     *   component, itemtype, itemid, parentcmid (?int), cmid (?int), sectionid (?int),
     *   displayname (string), item (content_item), values (array<string, field_value>).
     *
     * @param int $courseid Course ID.
     * @return array<int, array<string, mixed>>
     */
    public function map_items(int $courseid): array;
}
