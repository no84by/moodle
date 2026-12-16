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
 * Base content provider for activity modules (name, intro, and module-specific fields).
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class cm_content_provider implements content_provider {
    /**
     * Return the activity module directory/table name (for example 'page', 'label', 'url').
     *
     * @return string
     */
    abstract protected function modname(): string;

    /**
     * Return module-specific content fields beyond standard name and intro.
     *
     * @return array<string, array{
     *     column: string,
     *     formatcolumn: ?string,
     *     filearea: ?string,
     *     maxlength: ?int,
     *     revision: bool,
     *     fileareaperitem?: bool
     * }>
     */
    protected function content_fields(): array {
        return [];
    }

    /**
     * Full field specification map keyed by field name.
     *
     * @return array<string, array{
     *     column: string,
     *     formatcolumn: ?string,
     *     filearea: ?string,
     *     maxlength: ?int,
     *     revision: bool,
     *     fileareaperitem?: bool
     * }>
     */
    private function specs(): array {
        return [
            'name' => [
                'column' => 'name',
                'formatcolumn' => null,
                'filearea' => null,
                'maxlength' => 1333,
                'revision' => false,
            ],
            'intro' => [
                'column' => 'intro',
                'formatcolumn' => 'introformat',
                'filearea' => 'intro',
                'maxlength' => null,
                'revision' => false,
            ],
        ] + $this->content_fields();
    }

    #[\Override]
    public function get_component(): string {
        return 'mod_' . $this->modname();
    }

    #[\Override]
    public function get_itemtype(): string {
        return 'cm';
    }

    #[\Override]
    public function get_fields(): array {
        $out = [];
        foreach ($this->specs() as $field => $spec) {
            $out[$field] = new field_definition(
                hasformat: $spec['formatcolumn'] !== null,
                filearea: $spec['filearea'],
                maxlength: $spec['maxlength'],
                fileareaperitem: (bool) ($spec['fileareaperitem'] ?? false),
            );
        }
        return $out;
    }

    #[\Override]
    public function load(int $itemid): content_item {
        global $DB;

        $cm = get_coursemodule_from_id($this->modname(), $itemid, 0, false, MUST_EXIST);
        if (!empty($cm->deletioninprogress)) {
            throw new content_exception('itemnotfound');
        }
        $item = new content_item();
        $item->itemid = (int) $cm->id;
        $item->courseid = (int) $cm->course;
        $item->context = \context_module::instance($cm->id);
        $item->cmid = (int) $cm->id;
        $item->sectionid = (int) $cm->section;
        $item->viewurl = (new \moodle_url('/mod/' . $this->modname() . '/view.php', ['id' => $cm->id]))->out(false);
        $item->timemodified = (int) $DB->get_field($this->modname(), 'timemodified', ['id' => $cm->instance]);
        $item->displayname = (string) $cm->name;
        return $item;
    }

    /**
     * Fetch the backing module instance record for a loaded item.
     *
     * @param content_item $item Loaded item.
     * @return \stdClass
     */
    protected function instance_row(content_item $item): \stdClass {
        global $DB;
        $instanceid = $DB->get_field('course_modules', 'instance', ['id' => $item->cmid], MUST_EXIST);
        return $DB->get_record($this->modname(), ['id' => $instanceid], '*', MUST_EXIST);
    }

    #[\Override]
    public function read(content_item $item, string $field): field_value {
        $spec = $this->specs()[$field];
        $row = $this->instance_row($item);
        $format = $spec['formatcolumn'] === null ? 0 : (int) $row->{$spec['formatcolumn']};
        return new field_value((string) $row->{$spec['column']}, $format);
    }

    #[\Override]
    public function validate(content_item $item, string $field, field_value $new): field_value {
        if ($field === 'name') {
            if (trim($new->text) === '') {
                throw new content_exception('invalidvalue', ['field' => $field, 'detail' => 'The name is empty.']);
            }
            if (clean_param($new->text, PARAM_TEXT) !== $new->text) {
                throw new content_exception('invalidvalue', [
                    'field' => $field,
                    'detail' => 'The name contains characters or markup that Moodle removes from names.',
                ]);
            }
        }
        return $this->validate_and_normalize_value($item, $field, $new);
    }

    #[\Override]
    public function write(content_item $item, string $field, field_value $new, ?int $draftitemid): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        $spec = $this->specs()[$field];
        $normalized = $this->validate($item, $field, $new);
        $text = $normalized->text;

        if ($field === 'name') {
            set_coursemodule_name($item->cmid, $text);
            return;
        }

        if ($draftitemid !== null && $spec['filearea'] !== null) {
            $areaitemid = !empty($spec['fileareaperitem']) ? $item->itemid : 0;
            $text = file_merger::merge_and_save(
                $draftitemid,
                $item->context,
                $this->get_component(),
                $spec['filearea'],
                $areaitemid,
                $text,
            );
        }

        $row = $this->instance_row($item);
        $update = (object) [
            'id' => $row->id,
            $spec['column'] => $text,
            'timemodified' => time(),
        ];
        if ($spec['formatcolumn'] !== null) {
            $update->{$spec['formatcolumn']} = $normalized->format;
        }
        if (!empty($spec['revision'])) {
            $changed = (string) $row->{$spec['column']} !== $text
                || ($spec['formatcolumn'] !== null && (int) $row->{$spec['formatcolumn']} !== $normalized->format);
            if ($changed) {
                $update->revision = (int) $row->revision + 1;
            }
        }

        $update = $this->prepare_instance_update($item, $field, $row, $update, new field_value($text, $normalized->format));
        $DB->update_record($this->modname(), $update);
    }

    /**
     * Validate and normalise a field value before persistence.
     *
     * Subclasses may override this hook to apply module-specific normalisation or validation.
     *
     * @param content_item $item Loaded item.
     * @param string $field Field name.
     * @param field_value $new Candidate value.
     * @return field_value Normalised value.
     * @throws content_exception When the value is invalid.
     */
    protected function validate_and_normalize_value(content_item $item, string $field, field_value $new): field_value {
        return $new;
    }

    /**
     * Adjust the database update object before updating the module instance table.
     *
     * Subclasses may override this hook to keep derived columns in sync.
     *
     * @param content_item $item Loaded item.
     * @param string $field Field name.
     * @param \stdClass $row Existing module instance record.
     * @param \stdClass $update Pending update record.
     * @param field_value $new Normalised field value being saved.
     * @return \stdClass Adjusted update record.
     */
    protected function prepare_instance_update(
        content_item $item,
        string $field,
        \stdClass $row,
        \stdClass $update,
        field_value $new,
    ): \stdClass {
        return $update;
    }

    #[\Override]
    public function get_required_capabilities(string $field): array {
        return ['moodle/course:manageactivities'];
    }

    #[\Override]
    public function after_commit(content_item $item, string $field): void {
        \course_modinfo::purge_course_module_cache($item->courseid, $item->cmid);
        rebuild_course_cache($item->courseid, true, true);
        if ($field === 'name') {
            return;
        }
        $cm = get_coursemodule_from_id($this->modname(), $item->cmid, 0, false, MUST_EXIST);
        \core\event\course_module_updated::create_from_cm($cm, $item->context)->trigger();
    }

    #[\Override]
    public function search_candidates(int $courseid, array $fields, string $like): array {
        global $DB;

        $specs = $this->specs();
        $params = [
            'courseid' => $courseid,
            'modname' => $this->modname(),
        ];
        $pattern = '%' . $DB->sql_like_escape($like) . '%';
        $conds = [];
        $select = '';
        $validfields = [];

        foreach ($fields as $i => $field) {
            if (!isset($specs[$field])) {
                continue;
            }
            $col = $specs[$field]['column'];
            $params['like' . $i] = $pattern;
            $conds[] = $DB->sql_like("t.{$col}", ':like' . $i, false);
            $select .= ", t.{$col} AS f_{$field}";
            $validfields[] = $field;
        }

        if (!$conds) {
            return [];
        }

        $where = '(' . implode(' OR ', $conds) . ')';
        $modtable = $this->modname();
        $sql = "SELECT cm.id AS cmid, cs.section AS secnum, cs.sequence{$select}
                  FROM {{$modtable}} t
                  JOIN {course_modules} cm ON cm.instance = t.id AND cm.deletioninprogress = 0
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {course_sections} cs ON cs.id = cm.section
                 WHERE cm.course = :courseid AND {$where}";

        $out = [];
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $row) {
            $position = array_search((string) $row->cmid, explode(',', (string) $row->sequence), true);
            $position = $position === false ? 0 : (int) $position;
            $cmid = (int) $row->cmid;
            $url = (new \moodle_url('/mod/' . $modtable . '/view.php', ['id' => $cmid]))->out(false);
            foreach ($validfields as $field) {
                $col = 'f_' . $field;
                if (isset($row->$col) && (string) $row->$col !== '') {
                    $out[] = [
                        'component' => $this->get_component(),
                        'itemtype' => $this->get_itemtype(),
                        'itemid' => $cmid,
                        'field' => $field,
                        'text' => (string) $row->$col,
                        'viewurl' => $url,
                        'sort' => [(int) $row->secnum, $position, 0, $cmid],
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

        $specs = $this->specs();
        $modtable = $this->modname();
        $selectcols = ['cm.id AS cmid', 'cm.section AS sectionid', 't.timemodified', 't.name'];
        $seen = ['timemodified' => true, 'name' => true];
        foreach ($specs as $spec) {
            if (!isset($seen[$spec['column']])) {
                $selectcols[] = 't.' . $spec['column'];
                $seen[$spec['column']] = true;
            }
            if ($spec['formatcolumn'] !== null && !isset($seen[$spec['formatcolumn']])) {
                $selectcols[] = 't.' . $spec['formatcolumn'];
                $seen[$spec['formatcolumn']] = true;
            }
        }

        $sql = "SELECT " . implode(', ', $selectcols) . "
                  FROM {{$modtable}} t
                  JOIN {course_modules} cm ON cm.instance = t.id AND cm.deletioninprogress = 0
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                 WHERE cm.course = :courseid";

        $out = [];
        $rs = $DB->get_recordset_sql($sql, ['courseid' => $courseid, 'modname' => $modtable]);
        foreach ($rs as $row) {
            $cmid = (int) $row->cmid;
            $item = new content_item();
            $item->itemid = $cmid;
            $item->courseid = $courseid;
            $item->context = \context_module::instance($cmid);
            $item->cmid = $cmid;
            $item->sectionid = (int) $row->sectionid;
            $item->viewurl = (new \moodle_url('/mod/' . $modtable . '/view.php', ['id' => $cmid]))->out(false);
            $item->timemodified = (int) $row->timemodified;
            $item->displayname = (string) $row->name;

            $values = [];
            foreach ($specs as $field => $spec) {
                $format = $spec['formatcolumn'] === null ? 0 : (int) $row->{$spec['formatcolumn']};
                $values[$field] = new field_value((string) $row->{$spec['column']}, $format);
            }

            $out[] = [
                'component' => $this->get_component(),
                'itemtype' => $this->get_itemtype(),
                'itemid' => $cmid,
                'parentcmid' => null,
                'cmid' => $cmid,
                'sectionid' => (int) $row->sectionid,
                'displayname' => $item->displayname,
                'item' => $item,
                'values' => $values,
            ];
        }
        $rs->close();

        return $out;
    }
}
