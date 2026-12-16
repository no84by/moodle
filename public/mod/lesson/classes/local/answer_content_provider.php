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
 * Content provider for lesson page answers, responses, jumps, and scores.
 *
 * @package    mod_lesson
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class answer_content_provider implements content_provider {
    use lesson_support;

    /** @var array<string, array{0: string, 1: ?string, 2: ?string}> Field to [column, format column, file area] mapping. */
    private const COLUMNS = [
        'answer' => ['answer', 'answerformat', 'page_answers'],
        'response' => ['response', 'responseformat', 'page_responses'],
        'jumpto' => ['jumpto', null, null],
        'score' => ['score', null, null],
    ];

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
        return 'answer';
    }

    #[\Override]
    public function get_fields(): array {
        $out = [];
        foreach (self::COLUMNS as $field => [$col, $fmtcol, $area]) {
            $out[$field] = new field_definition(
                hasformat: $fmtcol !== null,
                filearea: $area,
                maxlength: null,
                fileareaperitem: $area !== null,
            );
        }
        return $out;
    }

    #[\Override]
    public function load(int $itemid): content_item {
        global $DB;

        $answer = $DB->get_record('lesson_answers', ['id' => $itemid], '*', MUST_EXIST);
        return $this->build_item($answer, (int) $answer->pageid, strip_tags((string) $answer->answer));
    }

    #[\Override]
    public function read(content_item $item, string $field): field_value {
        global $DB;

        [$col, $fmtcol] = self::COLUMNS[$field];
        $answer = $DB->get_record('lesson_answers', ['id' => $item->itemid], '*', MUST_EXIST);
        return new field_value((string) $answer->$col, $fmtcol === null ? 0 : (int) $answer->$fmtcol);
    }

    #[\Override]
    public function validate(content_item $item, string $field, field_value $new): field_value {
        if ($field === 'jumpto') {
            $jump = $this->check_jumpto($item, $new->text);
            return new field_value((string) $jump, $new->format);
        }
        if ($field === 'score') {
            $score = $this->check_int($field, $new->text);
            return new field_value((string) $score, $new->format);
        }
        return $new;
    }

    #[\Override]
    public function write(content_item $item, string $field, field_value $new, ?int $draftitemid): void {
        global $DB;

        $validated = $this->validate($item, $field, $new);
        [$col, $fmtcol, $area] = self::COLUMNS[$field];
        $update = (object) [
            'id' => $item->itemid,
            'timemodified' => time(),
        ];

        if ($fmtcol === null) {
            $update->$col = (int) $validated->text;
        } else {
            $update->$col = $this->save_files($item, $area, $validated->text, $draftitemid);
            $update->$fmtcol = $validated->format;
        }

        $DB->update_record('lesson_answers', $update);
    }

    /**
     * Parse and validate a whole-number integer string.
     *
     * @param string $field Field name.
     * @param string $text Candidate integer text.
     * @return int
     * @throws content_exception When the value is not a whole number.
     */
    private function check_int(string $field, string $text): int {
        // The lesson_answers integer columns hold at most 10 digits.
        $limits = ['options' => ['min_range' => -9999999999, 'max_range' => 9999999999]];
        $value = filter_var(trim($text), FILTER_VALIDATE_INT, $limits);
        if ($value === false) {
            throw new content_exception('invalidvalue', ['field' => $field, 'detail' => 'This must be a whole number.']);
        }
        return $value;
    }

    /**
     * Validate a lesson jump target: a lesson jump constant or a page ID belonging to the same lesson.
     *
     * @param content_item $item Loaded answer item.
     * @param string $text Candidate jump target text.
     * @return int
     * @throws content_exception When the jump target is invalid.
     */
    private function check_jumpto(content_item $item, string $text): int {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/lesson/locallib.php');

        $jump = $this->check_int('jumpto', $text);
        $codes = [
            LESSON_THISPAGE,
            LESSON_NEXTPAGE,
            LESSON_PREVIOUSPAGE,
            LESSON_EOL,
            LESSON_UNSEENBRANCHPAGE,
            LESSON_RANDOMPAGE,
            LESSON_RANDOMBRANCH,
            LESSON_CLUSTERJUMP,
        ];
        if (in_array($jump, $codes, true)) {
            return $jump;
        }

        $lessonid = $DB->get_field('lesson_answers', 'lessonid', ['id' => $item->itemid], MUST_EXIST);
        if ($jump > 0 && $DB->record_exists('lesson_pages', ['id' => $jump, 'lessonid' => $lessonid])) {
            return $jump;
        }

        throw new content_exception('invalidvalue', [
            'field' => 'jumpto',
            'detail' => 'This is not a page of this lesson or a lesson jump code.',
        ]);
    }

    #[\Override]
    public function get_required_capabilities(string $field): array {
        return ['mod/lesson:edit'];
    }

    #[\Override]
    public function after_commit(content_item $item, string $field): void {
        global $DB;
        $pageid = (int) $DB->get_field('lesson_answers', 'pageid', ['id' => $item->itemid], MUST_EXIST);
        $this->announce_page_update($item, $pageid);
    }

    #[\Override]
    public function search_candidates(int $courseid, array $fields, string $like): array {
        global $DB;

        // Only text columns are searchable via SQL LIKE; integer columns (jumpto, score) are excluded.
        $searchable = ['answer', 'response'];
        $params = [
            'courseid' => $courseid,
            'modname' => 'lesson',
        ];
        $pattern = '%' . $DB->sql_like_escape($like) . '%';
        $conds = [];
        $select = '';
        $used = [];

        foreach ($fields as $i => $field) {
            if (!in_array($field, $searchable, true)) {
                continue;
            }
            $params['like' . $i] = $pattern;
            $conds[] = $DB->sql_like("a.{$field}", ':like' . $i, false);
            $select .= ", a.{$field} AS f_{$field}";
            $used[] = $field;
        }

        if (!$conds) {
            return [];
        }

        $where = '(' . implode(' OR ', $conds) . ')';
        $sql = "SELECT a.id AS rowid, a.pageid, cm.id AS cmid, cs.section AS secnum, cs.sequence{$select}
                  FROM {lesson_answers} a
                  JOIN {lesson_pages} p ON p.id = a.pageid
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
            $answerid = (int) $row->rowid;
            $cmid = (int) $row->cmid;
            $url = (new \moodle_url('/mod/lesson/view.php', ['id' => $cmid, 'pageid' => (int) $row->pageid]))->out(false);
            foreach ($used as $field) {
                $col = 'f_' . $field;
                if (isset($row->$col) && (string) $row->$col !== '') {
                    $out[] = [
                        'component' => $this->get_component(),
                        'itemtype' => $this->get_itemtype(),
                        'itemid' => $answerid,
                        'field' => $field,
                        'text' => (string) $row->$col,
                        'viewurl' => $url,
                        'sort' => [(int) $row->secnum, $position, 2, $answerid],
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
            $lessonid = (int) $cm->lessonid;
            $context = \context_module::instance($cmid);

            $answersbypage = [];
            foreach ($DB->get_records('lesson_answers', ['lessonid' => $lessonid], 'id ASC') as $answer) {
                $answersbypage[(int) $answer->pageid][] = $answer;
            }

            foreach ($this->ordered_pages($lessonid) as $page) {
                $pageid = (int) $page->id;
                foreach ($answersbypage[$pageid] ?? [] as $answer) {
                    $answerid = (int) $answer->id;
                    $item = new content_item();
                    $item->itemid = $answerid;
                    $item->courseid = $courseid;
                    $item->context = $context;
                    $item->cmid = $cmid;
                    $item->sectionid = $sectionid;
                    $item->viewurl = (new \moodle_url('/mod/lesson/view.php', ['id' => $cmid, 'pageid' => $pageid]))->out(false);
                    $item->timemodified = (int) $answer->timemodified;
                    $item->displayname = strip_tags((string) $answer->answer);

                    $out[] = [
                        'component' => $this->get_component(),
                        'itemtype' => $this->get_itemtype(),
                        'itemid' => $answerid,
                        'parentcmid' => $cmid,
                        'cmid' => $cmid,
                        'sectionid' => $sectionid,
                        'displayname' => $item->displayname,
                        'item' => $item,
                        'values' => [
                            'answer' => new field_value((string) $answer->answer, (int) $answer->answerformat),
                            'response' => new field_value((string) $answer->response, (int) $answer->responseformat),
                            'jumpto' => new field_value((string) $answer->jumpto, 0),
                            'score' => new field_value((string) $answer->score, 0),
                        ],
                    ];
                }
            }
        }

        return $out;
    }
}
