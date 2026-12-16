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
 * Reads content fields, course maps, multilingual metadata, and area files via registered providers.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class content_reader {
    /**
     * Resolve a content provider for a component and item type.
     *
     * @param string $component Component name.
     * @param string $itemtype Item type name.
     * @return content_provider
     * @throws content_exception When no provider is registered.
     */
    public static function provider(string $component, string $itemtype): content_provider {
        return provider_registry::get($component, $itemtype);
    }

    /**
     * Validate that a field exists on the provider and return its definition.
     *
     * @param content_provider $provider Content provider.
     * @param string $field Field name.
     * @return field_definition
     * @throws content_exception When the field is invalid for this provider.
     */
    public static function assert_field(content_provider $provider, string $field): field_definition {
        $fields = $provider->get_fields();
        if (!isset($fields[$field])) {
            $valid = array_keys($fields);
            sort($valid);
            throw new content_exception('invalidfield', [
                'what' => $field . ' (valid fields of ' . $provider->get_component() . ' ' . $provider->get_itemtype() . ': '
                    . implode(', ', $valid) . ')',
            ]);
        }
        return $fields[$field];
    }

    /**
     * Read one field with optional course ownership enforcement and read capability verification.
     *
     * @param string $component Component name.
     * @param string $itemtype Item type name.
     * @param int $itemid Item ID.
     * @param string $field Field name.
     * @param int|null $expectedcourseid Expected course ID to prevent cross-course IDOR, or null.
     * @param string $dialect Multilingual dialect name.
     * @return array Canonical field_item array.
     * @throws content_exception On missing item, cross-course IDOR, invalid field, or missing capability.
     */
    public static function field(
        string $component,
        string $itemtype,
        int $itemid,
        string $field,
        ?int $expectedcourseid = null,
        string $dialect = 'multilang',
    ): array {
        $provider = self::provider($component, $itemtype);
        self::assert_field($provider, $field);

        try {
            $item = $provider->load($itemid);
        } catch (\dml_missing_record_exception) {
            throw new content_exception('itemnotfound');
        }

        if ($expectedcourseid !== null && (int) $item->courseid !== $expectedcourseid) {
            throw new content_exception('itemnotfound');
        }

        if (!has_capability('moodle/course:contentread', $item->context)) {
            throw new content_exception('nocapability');
        }
        if (!self::is_visible($item)) {
            throw new content_exception('itemnotfound');
        }

        return self::field_item($provider, $item, $field, null, $dialect);
    }

    /**
     * Whether the current user may read revisions of an item: content read access in the item context and the
     * same section and activity visibility as reads and search.
     *
     * When the item no longer exists, its revisions stay visible only to users who can see hidden activities.
     *
     * @param string $component Component name.
     * @param string $itemtype Item type name.
     * @param int $itemid Item ID.
     * @param int $courseid Course that owns the revisions.
     * @return bool
     */
    public static function can_read_item_revisions(string $component, string $itemtype, int $itemid, int $courseid): bool {
        try {
            $item = self::provider($component, $itemtype)->load($itemid);
        } catch (content_exception | \dml_missing_record_exception) {
            return has_capability('moodle/course:viewhiddenactivities', \context_course::instance($courseid));
        }
        return (int) $item->courseid === $courseid
            && has_capability('moodle/course:contentread', $item->context)
            && self::is_visible($item);
    }

    /**
     * Whether the current user can see the section or activity holding an item.
     *
     * Hidden or restricted sections and activities stay invisible unless the user may see them in the course
     * (moodle/course:viewhiddensections, moodle/course:viewhiddenactivities, availability), as in the course page.
     *
     * @param content_item $item Loaded item.
     * @return bool
     */
    public static function is_visible(content_item $item): bool {
        if ($item->cmid === null && $item->sectionid === null) {
            return true;
        }
        $modinfo = get_fast_modinfo($item->courseid);
        if ($item->cmid !== null) {
            $cm = $modinfo->get_cms()[$item->cmid] ?? null;
            return $cm !== null && $cm->uservisible;
        }
        $section = $modinfo->get_section_info_by_id($item->sectionid);
        return $section !== null && $section->uservisible;
    }

    /**
     * Build the canonical field_item representation for a loaded item and field.
     *
     * Used identically by GET responses, ETag generation, and If-Match validation inside locks.
     *
     * @param content_provider $provider Content provider.
     * @param content_item $item Loaded item.
     * @param string $field Validated field name.
     * @param field_value|null $value Pre-read field value, or null to read from provider.
     * @param string $dialect Multilingual dialect name.
     * @return array
     */
    public static function field_item(
        content_provider $provider,
        content_item $item,
        string $field,
        ?field_value $value = null,
        string $dialect = 'multilang',
    ): array {
        $value ??= $provider->read($item, $field);
        $row = [
            'component' => $provider->get_component(),
            'itemtype' => $provider->get_itemtype(),
            'itemid' => $item->itemid,
            'field' => $field,
            'text' => $value->text,
            'format' => $value->format,
            'hash' => $value->hash(),
        ] + self::multilang_info($value->text, true, $dialect) + [
            'files' => self::files($provider, $item, $field),
            'courseid' => $item->courseid,
        ];

        if ($item->cmid !== null) {
            $row['cmid'] = $item->cmid;
        }
        if ($item->sectionid !== null) {
            $row['sectionid'] = $item->sectionid;
        }

        $row['viewurl'] = $item->viewurl;
        $row['timemodified'] = $item->timemodified;
        $row['displayname'] = $item->displayname;

        return $row;
    }

    /**
     * Inspect multilingual block structure of a text under the selected dialect.
     *
     * @param string $text Field text.
     * @param bool $withhashes Include keyed block hashes (true only for text read from the database).
     * @param string $dialect Dialect name.
     * @return array{blocks: array, shared: bool, languages: string[], problems: array}
     */
    public static function multilang_info(
        string $text,
        bool $withhashes = false,
        string $dialect = 'multilang',
    ): array {
        $parse = dialect_registry::get($dialect)->parse($text);
        $blocks = [];
        foreach ($parse->spans as $span) {
            if ($span->kind === 'block') {
                $block = ['langs' => array_values($span->langs)];
                if ($withhashes) {
                    $block['hash'] = content_hash::block($span->text);
                }
                $blocks[] = $block;
            }
        }
        $problems = [];
        foreach ($parse->problems as $problem) {
            $problems[] = [
                'code' => (string) $problem['code'],
                'offset' => (int) $problem['offset'],
                'message' => (string) $problem['message'],
            ];
        }

        return [
            'blocks' => $blocks,
            'shared' => $parse->has_shared(),
            'languages' => $parse->languages(),
            'problems' => $problems,
        ];
    }

    /**
     * List stored files in the field's file area without issuing URLs or tokens.
     *
     * @param content_provider $provider Content provider.
     * @param content_item $item Loaded item.
     * @param string $field Field name.
     * @return array
     */
    public static function files(content_provider $provider, content_item $item, string $field): array {
        $area = self::file_area($provider, $item, $field);
        if ($area === null) {
            return [];
        }

        $out = [];
        $files = get_file_storage()->get_area_files(
            $area['contextid'],
            $area['component'],
            $area['filearea'],
            $area['itemid'],
            'filepath, filename',
            false,
        );
        foreach ($files as $file) {
            $out[] = [
                'fileid' => (int) $file->get_id(),
                'filename' => $file->get_filename(),
                'filesize' => (int) $file->get_filesize(),
                'mimetype' => (string) $file->get_mimetype(),
                'filepath' => $file->get_filepath(),
                'contextid' => (int) $file->get_contextid(),
                'component' => $file->get_component(),
                'filearea' => $file->get_filearea(),
                'itemid' => (int) $file->get_itemid(),
            ];
        }

        return $out;
    }

    /**
     * Locate the file area that stores the embedded files of a field.
     *
     * @param content_provider $provider Content provider.
     * @param content_item $item Loaded item.
     * @param string $field Field name.
     * @return array{contextid: int, component: string, filearea: string, itemid: int}|null Null when the field has no file area.
     */
    private static function file_area(content_provider $provider, content_item $item, string $field): ?array {
        $def = $provider->get_fields()[$field] ?? null;
        if ($def === null || $def->filearea === null) {
            return null;
        }

        return [
            'contextid' => (int) $item->context->id,
            'component' => $provider->get_component() === 'core_course' ? 'course' : $provider->get_component(),
            'filearea' => $def->filearea,
            'itemid' => $def->fileareaperitem ? (int) $item->itemid : 0,
        ];
    }

    /**
     * List every non-empty file area in a course and its activities with one query.
     *
     * @param \context_course $coursecontext Course context.
     * @return array Set of file area keys ("contextid/component/filearea/itemid" => true).
     */
    private static function course_file_areas(\context_course $coursecontext): array {
        global $DB;

        $rs = $DB->get_recordset_sql(
            "SELECT DISTINCT f.contextid, f.component, f.filearea, f.itemid
               FROM {files} f
               JOIN {context} ctx ON ctx.id = f.contextid
              WHERE f.filename <> '.'
                AND (ctx.id = :coursecontextid OR ctx.path LIKE :coursepath)",
            [
                'coursecontextid' => $coursecontext->id,
                'coursepath' => $coursecontext->path . '/%',
            ],
        );
        $areas = [];
        foreach ($rs as $row) {
            $areas[self::file_area_key((array) $row)] = true;
        }
        $rs->close();

        return $areas;
    }

    /**
     * Build the lookup key of a file area.
     *
     * @param array $area File area with contextid, component, filearea and itemid.
     * @return string
     */
    private static function file_area_key(array $area): string {
        return "{$area['contextid']}/{$area['component']}/{$area['filearea']}/{$area['itemid']}";
    }

    /**
     * Build the provider-driven content map for a course.
     *
     * @param int $courseid Course ID.
     * @param bool $includehidden Whether to include hidden sections and modules.
     * @param string $dialect Multilingual dialect name.
     * @return array{courseid: int, fields: array, sections: array}
     * @throws content_exception When the course does not exist or read capability is missing.
     */
    public static function course_map(
        int $courseid,
        bool $includehidden = true,
        string $dialect = 'multilang',
    ): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course) {
            throw new content_exception('itemnotfound');
        }
        $coursecontext = \context_course::instance($course->id);
        if (!has_capability('moodle/course:contentread', $coursecontext)) {
            throw new content_exception('nocapability');
        }

        dialect_registry::get($dialect);

        // Preload contexts and file areas so the map does not query them per item.
        \context_helper::preload_course($course->id);
        $fileareas = self::course_file_areas($coursecontext);

        $coursefields = [];
        $sectionentries = [];
        $cmentries = [];
        $childrenbycmid = [];

        foreach (provider_registry::all() as $provider) {
            $entries = $provider->map_items($courseid);
            foreach ($entries as $entry) {
                if ($entry['component'] === 'core_course' && $entry['itemtype'] === 'course') {
                    $coursefields = self::summarise_fields($provider, $entry['item'], $entry['values'], $dialect, $fileareas);
                } else if ($entry['component'] === 'core_course' && $entry['itemtype'] === 'section') {
                    $sectionentries[(int) $entry['itemid']] = [$provider, $entry];
                } else if ($entry['parentcmid'] !== null) {
                    $childrenbycmid[(int) $entry['parentcmid']][] = [$provider, $entry];
                } else if ($entry['cmid'] !== null) {
                    $cmentries[(int) $entry['cmid']] = [$provider, $entry];
                }
            }
        }

        $cms = $DB->get_records_sql(
            "SELECT cm.id, cm.section, cm.visible, cm.availability, cm.instance, m.name AS modname
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.course = :course AND cm.deletioninprogress = 0",
            ['course' => $course->id],
        );

        $modinfo = get_fast_modinfo($course);
        $sections = [];
        foreach ($DB->get_records('course_sections', ['course' => $course->id], 'section ASC') as $section) {
            if (!$includehidden && !$section->visible) {
                continue;
            }
            if (!$modinfo->get_section_info_by_id($section->id)?->uservisible) {
                continue;
            }
            $secid = (int) $section->id;
            $secfields = [];
            if (isset($sectionentries[$secid])) {
                [$secprovider, $secentry] = $sectionentries[$secid];
                $secfields = self::summarise_fields($secprovider, $secentry['item'], $secentry['values'], $dialect, $fileareas);
            }
            $secout = [
                'sectionid' => $secid,
                'number' => (int) $section->section,
                'name' => get_section_name($course, $section),
                'visible' => (bool) $section->visible,
            ];
            $seclang = self::restriction_lang($section->availability);
            if ($seclang !== '') {
                $secout['restrictionlang'] = $seclang;
            }
            $secout['fields'] = $secfields;
            $secout['modules'] = [];

            foreach (array_filter(explode(',', (string) $section->sequence)) as $rawcmid) {
                $cmid = (int) $rawcmid;
                if (!isset($cms[$cmid])) {
                    continue;
                }
                $cm = $cms[$cmid];
                if (!$includehidden && !$cm->visible) {
                    continue;
                }
                if (!($modinfo->get_cms()[$cmid] ?? null)?->uservisible) {
                    continue;
                }
                $modcontext = \context_module::instance($cmid);
                if (!has_capability('moodle/course:contentread', $modcontext)) {
                    continue;
                }

                $component = 'mod_' . $cm->modname;
                $modname = '';
                $modfields = [];
                if (isset($cmentries[$cmid])) {
                    [$cmprovider, $cmentry] = $cmentries[$cmid];
                    $modname = (string) $cmentry['displayname'];
                    $modfields = self::summarise_fields($cmprovider, $cmentry['item'], $cmentry['values'], $dialect, $fileareas);
                } else {
                    $modname = (string) $DB->get_field($cm->modname, 'name', ['id' => $cm->instance]);
                }

                $modout = [
                    'cmid' => $cmid,
                    'modname' => $cm->modname,
                    'name' => $modname,
                    'visible' => (bool) $cm->visible,
                ];
                $modlang = self::restriction_lang($cm->availability);
                if ($modlang !== '') {
                    $modout['restrictionlang'] = $modlang;
                }
                $modout['component'] = $component;
                $modout['itemtype'] = 'cm';
                $modout['fields'] = $modfields;
                $modout['children'] = [];

                foreach ($childrenbycmid[$cmid] ?? [] as [$childprovider, $childentry]) {
                    $langs = [];
                    foreach ($childentry['values'] as $childvalue) {
                        $langs = array_merge($langs, self::multilang_info($childvalue->text, false, $dialect)['languages']);
                    }
                    $langs = array_values(array_unique($langs));
                    sort($langs);

                    $modout['children'][] = [
                        'component' => $childentry['component'],
                        'itemtype' => $childentry['itemtype'],
                        'itemid' => (int) $childentry['itemid'],
                        'displayname' => (string) $childentry['displayname'],
                        'languages' => $langs,
                        'fields' => self::summarise_fields(
                            $childprovider,
                            $childentry['item'],
                            $childentry['values'],
                            $dialect,
                            $fileareas,
                        ),
                    ];
                }

                $secout['modules'][] = $modout;
            }

            $sections[] = $secout;
        }

        return [
            'courseid' => (int) $course->id,
            'fields' => $coursefields,
            'sections' => $sections,
        ];
    }

    /**
     * Summarise all fields of an item for the course map.
     *
     * @param content_provider $provider Provider instance.
     * @param content_item $item Loaded item.
     * @param field_value[] $values Preloaded field values keyed by field name.
     * @param string $dialect Multilingual dialect name.
     * @param array $fileareas Keys of the non-empty file areas of the course, from course_file_areas().
     * @return array
     */
    private static function summarise_fields(
        content_provider $provider,
        content_item $item,
        array $values,
        string $dialect,
        array $fileareas,
    ): array {
        $out = [];
        foreach (array_keys($provider->get_fields()) as $field) {
            $value = $values[$field] ?? $provider->read($item, $field);
            $area = self::file_area($provider, $item, $field);
            $out[] = [
                'field' => $field,
                'languages' => self::multilang_info($value->text, false, $dialect)['languages'],
                'hash' => $value->hash(),
                'hasfiles' => $area !== null && isset($fileareas[self::file_area_key($area)]),
            ];
        }
        return $out;
    }

    /**
     * Extract the first non-negated language restriction from a Moodle availability JSON tree.
     *
     * @param string|null $json Availability JSON string.
     * @return string Language code or empty string.
     */
    public static function restriction_lang(?string $json): string {
        if ($json === null || $json === '') {
            return '';
        }
        $tree = json_decode($json);
        return is_object($tree) ? self::find_language($tree) : '';
    }

    /**
     * Depth-first search for the first non-negated language leaf in an availability tree.
     *
     * @param \stdClass $node Availability node.
     * @return string
     */
    private static function find_language(\stdClass $node): string {
        if (($node->type ?? null) === 'language') {
            return (string) ($node->id ?? '');
        }
        if (str_starts_with((string) ($node->op ?? ''), '!')) {
            return '';
        }
        foreach (($node->c ?? []) as $child) {
            if (is_object($child) && ($found = self::find_language($child)) !== '') {
                return $found;
            }
        }
        return '';
    }
}
