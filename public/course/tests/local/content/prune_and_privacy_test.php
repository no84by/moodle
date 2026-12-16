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

use core_course\task\prune_content_revisions;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Tests for revision pruning scheduled task and core_course privacy integration.
 *
 * @package    core_course
 * @category   test
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(prune_content_revisions::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\core_course\privacy\provider::class)]
final class prune_and_privacy_test extends \core_privacy\tests\provider_testcase {
    /**
     * Insert a sample revision row.
     *
     * @param int $courseid Owning course ID (or orphaned ID).
     * @param int $userid Author user ID.
     * @param int $timecreated Timestamp.
     * @return int Inserted revision ID.
     */
    private function insert_revision(int $courseid, int $userid, int $timecreated): int {
        return revision_store::record((object) [
            'batchid' => content_writer::new_batchid(),
            'component' => 'core_course',
            'itemtype' => 'course',
            'itemid' => $courseid,
            'courseid' => $courseid,
            'field' => 'summary',
            'mode' => 'replace',
            'lang' => null,
            'oldtext' => 'old text',
            'oldformat' => FORMAT_HTML,
            'newtext' => 'new text',
            'newformat' => FORMAT_HTML,
            'oldhash' => hash('sha256', 'old'),
            'newhash' => hash('sha256', 'new'),
            'userid' => $userid,
            'timecreated' => $timecreated,
            'reason' => 'test revision',
        ]);
    }

    /**
     * Scheduled pruning deletes only revisions older than contentapiretentiondays.
     */
    public function test_prune_content_revisions_task(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $old = $this->insert_revision((int) $course->id, 2, time() - 45 * DAYSECS);
        $recent = $this->insert_revision((int) $course->id, 2, time() - 5 * DAYSECS);

        set_config('contentapiretentiondays', 0, 'core_course');
        (new prune_content_revisions())->execute();
        $this->assertSame(2, revision_store::count([]));

        set_config('contentapiretentiondays', 30, 'core_course');
        $this->expectOutputRegex('/pruned 1 content revision/');
        (new prune_content_revisions())->execute();

        $this->assertSame(1, revision_store::count([]));
        $this->assertEquals($recent, revision_store::get($recent)->id);

        $this->expectException(content_exception::class);
        revision_store::get($old);
    }

    /**
     * Privacy provider exports and anonymises (userid = 0) across CONTEXT_COURSE and orphaned CONTEXT_SYSTEM.
     */
    public function test_privacy_export_and_anonymisation(): void {
        $this->resetAfterTest();

        $user1 = $this->getDataGenerator()->create_user();
        $user2 = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);
        $syscontext = \context_system::instance();

        $courserevid = $this->insert_revision((int) $course->id, (int) $user1->id, time());
        $orphanrevid = $this->insert_revision(999999, (int) $user1->id, time());
        $otherrevid = $this->insert_revision((int) $course->id, (int) $user2->id, time());

        $contextlist = \core_course\privacy\provider::get_contexts_for_userid((int) $user1->id);
        $ctxids = array_map('intval', $contextlist->get_contextids());
        $this->assertContains((int) $coursecontext->id, $ctxids);
        $this->assertContains((int) $syscontext->id, $ctxids);

        $courseusers = new userlist($coursecontext, 'core_course');
        \core_course\privacy\provider::get_users_in_context($courseusers);
        $this->assertEqualsCanonicalizing([(int) $user1->id, (int) $user2->id], $courseusers->get_userids());

        $sysusers = new userlist($syscontext, 'core_course');
        \core_course\privacy\provider::get_users_in_context($sysusers);
        $this->assertEquals([(int) $user1->id], $sysusers->get_userids());

        // Export covers both contexts.
        $approved = new approved_contextlist($user1, 'core_course', [$coursecontext->id, $syscontext->id]);
        \core_course\privacy\provider::export_user_data($approved);
        $courseexport = writer::with_context($coursecontext)->get_data([get_string('privacy:path:contentrevisions', 'course')]);
        $this->assertCount(1, $courseexport->revisions);
        $sysexport = writer::with_context($syscontext)->get_data([get_string('privacy:path:contentrevisions', 'course')]);
        $this->assertCount(1, $sysexport->revisions);

        // Erasure for user1 sets userid = 0 while preserving rows and leaving user2 intact.
        \core_course\privacy\provider::delete_data_for_user($approved);
        $this->assertEquals(0, revision_store::get($courserevid)->userid);
        $this->assertEquals(0, revision_store::get($orphanrevid)->userid);
        $this->assertEquals((int) $user2->id, revision_store::get($otherrevid)->userid);

        // Bulk userlist erasure in course context anonymises user2.
        $approvedusers = new approved_userlist($coursecontext, 'core_course', [$user2->id]);
        \core_course\privacy\provider::delete_data_for_users($approvedusers);
        $this->assertEquals(0, revision_store::get($otherrevid)->userid);
    }
}
