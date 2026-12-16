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
 * Content provider for course section name and summary fields.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class section_provider implements content_provider {
    #[\Override]
    public function get_component(): string {
        return 'core_course';
    }

    #[\Override]
    public function get_itemtype(): string {
        return 'section';
    }

    #[\Override]
    public function get_fields(): array {
        return [
            'name' => new field_definition(hasformat: false, filearea: null, maxlength: 1333),
            'summary' => new field_definition(
                hasformat: true,
                filearea: 'section',
                maxlength: null,
                fileareaperitem: true,
            ),
        ];
    }

    #[\Override]
    public function load(int $itemid): content_item {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');

        $section = $this->record($itemid);
        $item = new content_item();
        $item->itemid = (int) $section->id;
        $item->courseid = (int) $section->course;
        $item->context = \context_course::instance($section->course);
        $item->sectionid = (int) $section->id;
        $item->viewurl = (new \moodle_url('/course/section.php', ['id' => $section->id]))->out(false);
        $item->timemodified = (int) $section->timemodified;
        $item->displayname = get_section_name($section->course, $section);
        return $item;
    }

    /**
     * Fetch the course_sections database row.
     *
     * @param int $id Section ID.
     * @return \stdClass
     */
    private function record(int $id): \stdClass {
        global $DB;
        return $DB->get_record('course_sections', ['id' => $id], '*', MUST_EXIST);
    }

    #[\Override]
    public function read(content_item $item, string $field): field_value {
        $section = $this->record($item->itemid);
        if ($field === 'name') {
            return new field_value((string) $section->name, 0);
        }
        return new field_value((string) $section->summary, (int) $section->summaryformat);
    }

    #[\Override]
    public function validate(content_item $item, string $field, field_value $new): field_value {
        if ($field === 'name' && clean_param($new->text, PARAM_TEXT) !== $new->text) {
            throw new content_exception('invalidvalue', [
                'field' => $field,
                'detail' => 'The name contains characters or markup that Moodle removes from names.',
            ]);
        }
        return $new;
    }

    #[\Override]
    public function write(content_item $item, string $field, field_value $new, ?int $draftitemid): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');

        $new = $this->validate($item, $field, $new);
        $section = $this->record($item->itemid);
        if ($field === 'name') {
            // Core stores NULL for the default section name.
            course_update_section($section->course, $section, ['name' => $new->text === '' ? null : $new->text]);
            return;
        }

        $text = $new->text;
        if ($draftitemid !== null) {
            $text = file_merger::merge_and_save($draftitemid, $item->context, 'course', 'section', $item->itemid, $text);
        }
        course_update_section($section->course, $section, ['summary' => $text, 'summaryformat' => $new->format]);
    }

    #[\Override]
    public function get_required_capabilities(string $field): array {
        return ['moodle/course:update'];
    }

    #[\Override]
    public function after_commit(content_item $item, string $field): void {
        // Core's course_update_section() already purged caches and triggered the event.
    }

    #[\Override]
    public function search_candidates(int $courseid, array $fields, string $like): array {
        global $DB;

        $valid = ['name', 'summary'];
        $params = ['courseid' => $courseid];
        $pattern = '%' . $DB->sql_like_escape($like) . '%';
        $conds = [];
        $select = '';
        $used = [];

        foreach ($fields as $i => $field) {
            if (!in_array($field, $valid, true)) {
                continue;
            }
            $params['like' . $i] = $pattern;
            $conds[] = $DB->sql_like("t.{$field}", ':like' . $i, false);
            $select .= ", t.{$field} AS f_{$field}";
            $used[] = $field;
        }

        if (!$conds) {
            return [];
        }

        $where = '(' . implode(' OR ', $conds) . ')';
        $rows = $DB->get_records_sql(
            "SELECT t.id, t.section AS secnum{$select}
               FROM {course_sections} t
              WHERE t.course = :courseid AND {$where}",
            $params,
        );

        $out = [];
        foreach ($rows as $row) {
            $url = (new \moodle_url('/course/section.php', ['id' => $row->id]))->out(false);
            foreach ($used as $field) {
                $col = 'f_' . $field;
                if (isset($row->$col) && (string) $row->$col !== '') {
                    $out[] = [
                        'component' => $this->get_component(),
                        'itemtype' => $this->get_itemtype(),
                        'itemid' => (int) $row->id,
                        'field' => $field,
                        'text' => (string) $row->$col,
                        'viewurl' => $url,
                        'sort' => [(int) $row->secnum, -1, 0, (int) $row->id],
                        'cmid' => 0,
                    ];
                }
            }
        }
        return $out;
    }

    #[\Override]
    public function map_items(int $courseid): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course) {
            return [];
        }
        $context = \context_course::instance($course->id);
        $sections = $DB->get_records('course_sections', ['course' => $courseid], 'section ASC');
        $out = [];
        foreach ($sections as $section) {
            $item = new content_item();
            $item->itemid = (int) $section->id;
            $item->courseid = (int) $course->id;
            $item->context = $context;
            $item->sectionid = (int) $section->id;
            $item->viewurl = (new \moodle_url('/course/section.php', ['id' => $section->id]))->out(false);
            $item->timemodified = (int) $section->timemodified;
            $item->displayname = get_section_name($course, $section);

            $out[] = [
                'component' => $this->get_component(),
                'itemtype' => $this->get_itemtype(),
                'itemid' => (int) $section->id,
                'parentcmid' => null,
                'cmid' => null,
                'sectionid' => (int) $section->id,
                'displayname' => $item->displayname,
                'item' => $item,
                'values' => [
                    'name' => new field_value((string) $section->name, 0),
                    'summary' => new field_value((string) $section->summary, (int) $section->summaryformat),
                ],
            ];
        }
        return $out;
    }
}
