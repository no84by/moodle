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

namespace mod_lesson\local;

use core_course\hook\register_content_providers;
use core_course\local\content\content_exception;
use core_course\local\content\content_item;
use core_course\local\content\content_provider;
use core_course\local\content\field_definition;
use core_course\local\content\field_value;

/**
 * Content provider for lesson page titles and contents.
 *
 * @package    mod_lesson
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class page_content_provider implements content_provider {
    use lesson_support;

    /**
     * Register this content provider with the Course Content API.
     *
     * @param register_content_providers $hook Registration hook.
     */
    public static function register(register_content_providers $hook): void {
        $hook->add_provider(new self());
    }

    #[\Override]
    public function get_component(): string {
        return 'mod_lesson';
    }

    #[\Override]
    public function get_itemtype(): string {
        return 'page';
    }

    #[\Override]
    public function get_fields(): array {
        return [
            'title' => new field_definition(hasformat: false, filearea: null, maxlength: 255),
            'contents' => new field_definition(
                hasformat: true,
                filearea: 'page_contents',
                maxlength: null,
                fileareaperitem: true,
            ),
        ];
    }

    #[\Override]
    public function load(int $itemid): content_item {
        global $DB;

        $page = $DB->get_record('lesson_pages', ['id' => $itemid], '*', MUST_EXIST);
        return $this->build_item($page, (int) $page->id, (string) $page->title);
    }

    #[\Override]
    public function read(content_item $item, string $field): field_value {
        global $DB;

        $page = $DB->get_record('lesson_pages', ['id' => $item->itemid], '*', MUST_EXIST);
        if ($field === 'title') {
            return new field_value((string) $page->title, 0);
        }
        return new field_value((string) $page->contents, (int) $page->contentsformat);
    }

    #[\Override]
    public function validate(content_item $item, string $field, field_value $new): field_value {
        if ($field === 'title') {
            if (trim($new->text) === '') {
                throw new content_exception('invalidvalue', ['field' => $field, 'detail' => 'The title is empty.']);
            }
            if (clean_param($new->text, PARAM_TEXT) !== $new->text) {
                throw new content_exception('invalidvalue', [
                    'field' => $field,
                    'detail' => 'The title contains characters or markup that Moodle removes from names.',
                ]);
            }
        }
        return $new;
    }

    #[\Override]
    public function write(content_item $item, string $field, field_value $new, ?int $draftitemid): void {
        global $DB;

        $validated = $this->validate($item, $field, $new);
        $update = (object) [
            'id' => $item->itemid,
            'timemodified' => time(),
        ];

        if ($field === 'title') {
            $update->title = $validated->text;
        } else {
            $update->contents = $this->save_files($item, 'page_contents', $validated->text, $draftitemid);
            $update->contentsformat = $validated->format;
        }

        $DB->update_record('lesson_pages', $update);
    }

    #[\Override]
    public function get_required_capabilities(string $field): array {
        return ['mod/lesson:edit'];
    }

    #[\Override]
    public function after_commit(content_item $item, string $field): void {
        $this->announce_page_update($item, $item->itemid);
    }

    #[\Override]
    public function search_candidates(int $courseid, array $fields, string $like): array {
        global $DB;

        $valid = ['title', 'contents'];
        $params = [
            'courseid' => $courseid,
            'modname' => 'lesson',
        ];
        $pattern = '%' . $DB->sql_like_escape($like) . '%';
        $conds = [];
        $select = '';
        $used = [];

        foreach ($fields as $i => $field) {
            if (!in_array($field, $valid, true)) {
                continue;
            }
            $params['like' . $i] = $pattern;
            $conds[] = $DB->sql_like("p.{$field}", ':like' . $i, false);
            $select .= ", p.{$field} AS f_{$field}";
            $used[] = $field;
        }

        if (!$conds) {
            return [];
        }

        $where = '(' . implode(' OR ', $conds) . ')';
        $sql = "SELECT p.id AS rowid, cm.id AS cmid, cs.section AS secnum, cs.sequence{$select}
                  FROM {lesson_pages} p
                  JOIN {lesson} l ON l.id = p.lessonid
                  JOIN {course_modules} cm ON cm.instance = l.id AND cm.deletioninprogress = 0
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {course_sections} cs ON cs.id = cm.section
                 WHERE cm.course = :courseid AND {$where}";

        $out = [];
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $row) {
            $position = array_search((string) $row->cmid, explode(',', (string) $row->sequence), true);
            $position = $position === false ? 0 : (int) $position;
            $pageid = (int) $row->rowid;
            $cmid = (int) $row->cmid;
            $url = (new \moodle_url('/mod/lesson/view.php', ['id' => $cmid, 'pageid' => $pageid]))->out(false);
            foreach ($used as $field) {
                $col = 'f_' . $field;
                if (isset($row->$col) && (string) $row->$col !== '') {
                    $out[] = [
                        'component' => $this->get_component(),
                        'itemtype' => $this->get_itemtype(),
                        'itemid' => $pageid,
                        'field' => $field,
                        'text' => (string) $row->$col,
                        'viewurl' => $url,
                        'sort' => [(int) $row->secnum, $position, 1, $pageid],
                        'cmid' => $cmid,
                    ];
                }
            }
        }
        $rs->close();

        return $out;
    }

    #[\Override]
    public function map_items(int $courseid): array {
        global $DB;

        $sql = "SELECT cm.id AS cmid, cm.instance AS lessonid, cm.section AS sectionid
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                 WHERE cm.course = :courseid AND cm.deletioninprogress = 0";
        $cms = $DB->get_records_sql($sql, ['courseid' => $courseid, 'modname' => 'lesson']);

        $out = [];
        foreach ($cms as $cm) {
            $cmid = (int) $cm->cmid;
            $sectionid = (int) $cm->sectionid;
            $context = \context_module::instance($cmid);
            foreach ($this->ordered_pages((int) $cm->lessonid) as $page) {
                $pageid = (int) $page->id;
                $item = new content_item();
                $item->itemid = $pageid;
                $item->courseid = $courseid;
                $item->context = $context;
                $item->cmid = $cmid;
                $item->sectionid = $sectionid;
                $item->viewurl = (new \moodle_url('/mod/lesson/view.php', ['id' => $cmid, 'pageid' => $pageid]))->out(false);
                $item->timemodified = (int) $page->timemodified;
                $item->displayname = (string) $page->title;

                $out[] = [
                    'component' => $this->get_component(),
                    'itemtype' => $this->get_itemtype(),
                    'itemid' => $pageid,
                    'parentcmid' => $cmid,
                    'cmid' => $cmid,
                    'sectionid' => $sectionid,
                    'displayname' => $item->displayname,
                    'item' => $item,
                    'values' => [
                        'title' => new field_value((string) $page->title, 0),
                        'contents' => new field_value((string) $page->contents, (int) $page->contentsformat),
                    ],
                ];
            }
        }

        return $out;
    }
}
