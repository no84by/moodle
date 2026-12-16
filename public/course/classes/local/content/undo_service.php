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
 * Reverses Content API revisions in batch or individually with strict course scoping.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class undo_service {
    /**
     * Undo all revisions in a batch within the expected course, newest revision first.
     *
     * @param string $batchid Batch UUID to reverse.
     * @param string $reason Reason recorded on the undo revisions.
     * @param int $expectedcourseid Course ID that must own every revision in the batch.
     * @param bool $force Override concurrency check when the field changed since the original write.
     * @param string|null $newbatchid Batch ID for the undo writes, or null to generate one.
     * @return \stdClass[] List of objects with sourcerevisionid, rev, and result (write_result).
     * @throws content_exception When the batch is missing/cross-course or capabilities are missing.
     */
    public static function undo_batch(
        string $batchid,
        string $reason,
        int $expectedcourseid,
        bool $force = false,
        ?string $newbatchid = null,
    ): array {
        $revs = array_reverse(revision_store::for_batch($batchid), true);
        if (!$revs) {
            throw new content_exception('batchnotfound');
        }
        foreach ($revs as $rev) {
            if ((int) $rev->courseid !== $expectedcourseid) {
                throw new content_exception('batchnotfound');
            }
        }

        self::require_undo_capabilities($expectedcourseid);

        $writer = new content_writer($newbatchid ?? content_writer::new_batchid(), false);
        $out = [];
        foreach ($revs as $rev) {
            $out[] = (object) [
                'sourcerevisionid' => (int) $rev->id,
                'rev' => $rev,
                'result' => self::one($rev, $writer, $reason, $expectedcourseid, $force),
            ];
        }
        return $out;
    }

    /**
     * Roll back a single revision within the expected course.
     *
     * @param int $revisionid Revision ID to roll back.
     * @param string $reason Reason recorded on the rollback revision.
     * @param int $expectedcourseid Course ID that must own the revision.
     * @param bool $force Override concurrency check when the field changed since the revision.
     * @param string|null $batchid Batch ID for the rollback write, or null to generate one.
     * @return write_result
     * @throws content_exception When the revision is missing/cross-course or capabilities are missing.
     */
    public static function rollback(
        int $revisionid,
        string $reason,
        int $expectedcourseid,
        bool $force = false,
        ?string $batchid = null,
    ): write_result {
        $rev = revision_store::get($revisionid);
        if ((int) $rev->courseid !== $expectedcourseid) {
            throw new content_exception('revisionnotfound');
        }

        self::require_undo_capabilities($expectedcourseid);

        $writer = new content_writer($batchid ?? content_writer::new_batchid(), false);
        return self::one($rev, $writer, $reason, $expectedcourseid, $force);
    }

    /**
     * Verify course-level undo and write capabilities.
     *
     * @param int $courseid Owning course ID.
     * @throws content_exception When context is missing or required capabilities are absent.
     */
    private static function require_undo_capabilities(int $courseid): void {
        if ($courseid <= 0) {
            throw new content_exception('nocapability');
        }
        try {
            $context = \context_course::instance($courseid);
        } catch (\Throwable) {
            throw new content_exception('nocapability');
        }
        $canundo = has_capability('moodle/course:contentundo', $context)
            && has_capability('moodle/course:contentwrite', $context);
        if (!$canundo) {
            throw new content_exception('nocapability');
        }
    }

    /**
     * Restore a single revision row through content_writer.
     *
     * @param \stdClass $rev Revision record.
     * @param content_writer $writer Writer instance.
     * @param string $reason Undo reason.
     * @param int $expectedcourseid Owning course ID.
     * @param bool $force Force overwrite if field changed since revision.
     * @return write_result
     */
    private static function one(
        \stdClass $rev,
        content_writer $writer,
        string $reason,
        int $expectedcourseid,
        bool $force,
    ): write_result {
        if (!empty($rev->undoneby)) {
            $result = new write_result();
            $result->status = 'skipped';
            $result->message = get_string('contentapi_undoalreadydone', 'core_course');
            return $result;
        }
        if ($rev->oldtext === null) {
            $result = new write_result();
            $result->status = 'skipped';
            $result->message = get_string('contentapi_undonotext', 'core_course');
            return $result;
        }

        $r = new write_request();
        $r->component = $rev->component;
        $r->itemtype = $rev->itemtype;
        $r->itemid = (int) $rev->itemid;
        $r->field = $rev->field;
        $r->mode = 'replace';
        $r->text = $rev->oldtext;
        $r->format = (int) $rev->oldformat;
        $r->reason = $reason;
        $r->expectedhash = $rev->newhash;
        $r->force = true;
        $r->overwrite = $force;
        $r->undoesrevisionid = (int) $rev->id;

        $result = $writer->write($r, $expectedcourseid, null, true);
        if ($result->code === 'undoalreadydone') {
            $result->status = 'skipped';
        }
        return $result;
    }
}
