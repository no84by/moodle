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
 * Content provider for course fullname, shortname, and summary fields.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_provider implements content_provider {
    #[\Override]
    public function get_component(): string {
        return 'core_course';
    }

    #[\Override]
    public function get_itemtype(): string {
        return 'course';
    }

    #[\Override]
    public function get_fields(): array {
        return [
            'fullname' => new field_definition(hasformat: false, filearea: null, maxlength: 1333),
            'shortname' => new field_definition(hasformat: false, filearea: null, maxlength: 255),
            'summary' => new field_definition(hasformat: true, filearea: 'summary', maxlength: null),
        ];
    }

    #[\Override]
    public function load(int $itemid): content_item {
        global $DB;

        if ($itemid === (int) SITEID) {
            throw new content_exception('notwritablecourse');
        }

        $course = $DB->get_record('course', ['id' => $itemid], '*', MUST_EXIST);
        $item = new content_item();
        $item->itemid = (int) $course->id;
        $item->courseid = (int) $course->id;
        $item->context = \context_course::instance($course->id);
        $item->viewurl = (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false);
        $item->timemodified = (int) $course->timemodified;
        $item->displayname = (string) $course->fullname;
        return $item;
    }

    #[\Override]
    public function read(content_item $item, string $field): field_value {
        global $DB;

        $course = $DB->get_record('course', ['id' => $item->itemid], '*', MUST_EXIST);
        if ($field === 'summary') {
            return new field_value((string) $course->summary, (int) $course->summaryformat);
        }
        return new field_value((string) $course->$field, 0);
    }

    #[\Override]
    public function validate(content_item $item, string $field, field_value $new): field_value {
        global $DB;

        if ((int) $item->itemid === (int) SITEID) {
            throw new content_exception('notwritablecourse');
        }

        if ($field === 'fullname' || $field === 'shortname') {
            if (trim($new->text) === '') {
                throw new content_exception('invalidvalue', ['field' => $field, 'detail' => 'The value is empty.']);
            }
            if (clean_param($new->text, PARAM_TEXT) !== $new->text) {
                throw new content_exception('invalidvalue', [
                    'field' => $field,
                    'detail' => 'The value contains characters or markup that Moodle removes from names.',
                ]);
            }
            $duplicate = $field === 'shortname' && $DB->record_exists_select(
                'course',
                'shortname = :shortname AND id <> :id',
                ['shortname' => $new->text, 'id' => $item->itemid],
            );
            if ($duplicate) {
                throw new content_exception('invalidvalue', [
                    'field' => $field,
                    'detail' => 'Another course already uses this short name.',
                ]);
            }
        }

        return $new;
    }

    #[\Override]
    public function write(content_item $item, string $field, field_value $new, ?int $draftitemid): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');

        $new = $this->validate($item, $field, $new);
        $update = (object) ['id' => $item->itemid];
        if ($field === 'summary') {
            $update->summary = $new->text;
            if ($draftitemid !== null) {
                $update->summary = file_merger::merge_and_save(
                    $draftitemid,
                    $item->context,
                    'course',
                    'summary',
                    0,
                    $new->text,
                );
            }
            $update->summaryformat = $new->format;
        } else {
            $update->$field = $new->text;
        }

        try {
            update_course($update);
        } catch (\moodle_exception $e) {
            if ($e->errorcode !== 'shortnametaken') {
                throw $e;
            }
            throw new content_exception('invalidvalue', [
                'field' => $field,
                'detail' => 'Another course already uses this short name.',
            ]);
        }
    }

    #[\Override]
    public function get_required_capabilities(string $field): array {
        return [
            'moodle/course:update',
            [
                'fullname' => 'moodle/course:changefullname',
                'shortname' => 'moodle/course:changeshortname',
                'summary' => 'moodle/course:changesummary',
            ][$field],
        ];
    }

    #[\Override]
    public function after_commit(content_item $item, string $field): void {
        // Core's update_course() already purged caches and triggered the event.
    }

    #[\Override]
    public function search_candidates(int $courseid, array $fields, string $like): array {
        global $DB;

        $valid = ['fullname', 'shortname', 'summary'];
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
        $rows = $DB->get_records_sql("SELECT t.id{$select} FROM {course} t WHERE t.id = :courseid AND {$where}", $params);
        $out = [];
        foreach ($rows as $row) {
            $url = (new \moodle_url('/course/view.php', ['id' => $row->id]))->out(false);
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
                        'sort' => [-1, 0, 0, (int) $row->id],
                        'cmid' => 0,
                    ];
                }
            }
        }
        return $out;
    }

    #[\Override]
    public function map_items(int $courseid): array {
        global $DB;

        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course) {
            return [];
        }
        $item = new content_item();
        $item->itemid = (int) $course->id;
        $item->courseid = (int) $course->id;
        $item->context = \context_course::instance($course->id);
        $item->viewurl = (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false);
        $item->timemodified = (int) $course->timemodified;
        $item->displayname = (string) $course->fullname;

        return [[
            'component' => $this->get_component(),
            'itemtype' => $this->get_itemtype(),
            'itemid' => (int) $course->id,
            'parentcmid' => null,
            'cmid' => null,
            'sectionid' => null,
            'displayname' => $item->displayname,
            'item' => $item,
            'values' => [
                'fullname' => new field_value((string) $course->fullname, 0),
                'shortname' => new field_value((string) $course->shortname, 0),
                'summary' => new field_value((string) $course->summary, (int) $course->summaryformat),
            ],
        ]];
    }
}
