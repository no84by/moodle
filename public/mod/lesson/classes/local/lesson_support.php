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

use core_course\local\content\content_exception;
use core_course\local\content\content_item;
use core_course\local\content\file_merger;

/**
 * Shared helpers for lesson page and answer content providers.
 *
 * @package    mod_lesson
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait lesson_support {
    /**
     * Populate a content_item from a lesson page or answer record.
     *
     * @param \stdClass $record Lesson page or answer database row (carrying lessonid).
     * @param int $pageid Lesson page ID.
     * @param string $displayname Human-readable display name.
     * @return content_item
     */
    private function build_item(\stdClass $record, int $pageid, string $displayname): content_item {
        $cm = get_coursemodule_from_instance('lesson', $record->lessonid, 0, false, MUST_EXIST);
        if (!empty($cm->deletioninprogress)) {
            throw new content_exception('itemnotfound');
        }
        $item = new content_item();
        $item->itemid = (int) $record->id;
        $item->courseid = (int) $cm->course;
        $item->context = \context_module::instance($cm->id);
        $item->cmid = (int) $cm->id;
        $item->sectionid = (int) $cm->section;
        $item->viewurl = (new \moodle_url('/mod/lesson/view.php', ['id' => $cm->id, 'pageid' => $pageid]))->out(false);
        $item->timemodified = (int) $record->timemodified;
        $item->displayname = $displayname;
        return $item;
    }

    /**
     * Merge and persist draft files into a lesson item-scoped file area.
     *
     * @param content_item $item Loaded content item.
     * @param string $filearea Lesson file area name.
     * @param string $text Candidate field text.
     * @param int|null $draftitemid Draft area ID, or null.
     * @return string Rewritten field text.
     */
    private function save_files(content_item $item, string $filearea, string $text, ?int $draftitemid): string {
        if ($draftitemid === null) {
            return $text;
        }
        return file_merger::merge_and_save($draftitemid, $item->context, 'mod_lesson', $filearea, $item->itemid, $text);
    }

    /**
     * Purge the course module cache and trigger the lesson page updated event.
     *
     * @param content_item $item Loaded content item.
     * @param int $pageid Lesson page ID.
     */
    private function announce_page_update(content_item $item, int $pageid): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/lesson/locallib.php');

        \course_modinfo::purge_course_module_cache($item->courseid, $item->cmid);
        rebuild_course_cache($item->courseid, true, true);
        $lessonid = $DB->get_field('lesson_pages', 'lessonid', ['id' => $pageid], MUST_EXIST);
        $lessonrecord = $DB->get_record('lesson', ['id' => $lessonid], '*', MUST_EXIST);
        $lesson = new \lesson($lessonrecord);
        \mod_lesson\event\page_updated::create_from_lesson_page($lesson->load_page($pageid), $item->context)->trigger();
    }

    /**
     * Return pages of a lesson in display order (walking prevpageid/nextpageid).
     *
     * @param int $lessonid Lesson instance ID.
     * @return \stdClass[] Ordered lesson_pages rows.
     */
    private function ordered_pages(int $lessonid): array {
        global $DB;

        $pages = $DB->get_records('lesson_pages', ['lessonid' => $lessonid], 'id ASC');
        $ordered = [];
        $next = 0;
        foreach ($pages as $page) {
            if ((int) $page->prevpageid === 0) {
                $next = (int) $page->id;
                break;
            }
        }
        while ($next && isset($pages[$next]) && !isset($ordered[$next])) {
            $ordered[$next] = $pages[$next];
            $next = (int) $pages[$next]->nextpageid;
        }

        return array_values($ordered + $pages);
    }
}
