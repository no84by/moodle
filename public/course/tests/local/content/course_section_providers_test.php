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
 * Tests for course_provider, section_provider, and file_merger.
 *
 * @package    core_course
 * @category   test
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(course_provider::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(section_provider::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(file_merger::class)]
final class course_section_providers_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        provider_registry::reset();
        dialect_registry::reset();
    }

    protected function tearDown(): void {
        provider_registry::reset();
        dialect_registry::reset();
        parent::tearDown();
    }

    /**
     * Writing to SITEID via course_provider is refused as notwritablecourse.
     */
    public function test_course_provider_refuses_siteid(): void {
        $req = new write_request();
        $req->component = 'core_course';
        $req->itemtype = 'course';
        $req->itemid = (int) SITEID;
        $req->field = 'fullname';
        $req->text = 'Changed site';
        $req->reason = 'test';

        $res = (new content_writer(content_writer::new_batchid(), false))->write($req);
        $this->assertSame('refused', $res->status);
        $this->assertSame('notwritablecourse', $res->code);
    }

    /**
     * Duplicate course shortname is refused on both dryRun and live write.
     */
    public function test_course_provider_rejects_duplicate_shortname(): void {
        $course1 = $this->getDataGenerator()->create_course(['shortname' => 'C_ONE']);
        $course2 = $this->getDataGenerator()->create_course(['shortname' => 'C_TWO']);

        $current = content_reader::field('core_course', 'course', (int) $course2->id, 'shortname');
        $req = new write_request();
        $req->component = 'core_course';
        $req->itemtype = 'course';
        $req->itemid = (int) $course2->id;
        $req->field = 'shortname';
        $req->text = 'C_ONE';
        $req->reason = 'conflict shortname';
        $req->expectedhash = $current['hash'];

        $dry = (new content_writer(content_writer::new_batchid(), true))->write($req, (int) $course2->id);
        $this->assertSame('refused', $dry->status);
        $this->assertSame('invalidvalue', $dry->code);

        $live = (new content_writer(content_writer::new_batchid(), false))->write($req, (int) $course2->id);
        $this->assertSame('refused', $live->status);
        $this->assertSame('invalidvalue', $live->code);
    }

    /**
     * Writing an empty string to section_provider name stores NULL in course_sections.
     */
    public function test_section_provider_empty_name_stores_null(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);
        $DB->set_field('course_sections', 'name', 'Custom topic', ['id' => $section->id]);

        $current = content_reader::field('core_course', 'section', (int) $section->id, 'name', (int) $course->id);
        $req = new write_request();
        $req->component = 'core_course';
        $req->itemtype = 'section';
        $req->itemid = (int) $section->id;
        $req->field = 'name';
        $req->text = '';
        $req->reason = 'reset default section name';
        $req->expectedhash = $current['hash'];

        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('ok', $res->status);
        $updated = $DB->get_record('course_sections', ['id' => $section->id], '*', MUST_EXIST);
        $this->assertNull($updated->name);
    }

    /**
     * file_merger::merge_and_save() preserves existing area files alongside new draft uploads.
     */
    public function test_file_merger_preserves_existing_files_and_rewrites_draft_urls(): void {
        global $USER;

        $course = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($course->id);
        $fs = get_file_storage();

        $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'course',
            'filearea' => 'summary',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'existing.txt',
        ], 'existing bytes');

        $draftitemid = file_get_unused_draft_itemid();
        $usercontext = \context_user::instance($USER->id);
        $fs->create_file_from_string([
            'contextid' => $usercontext->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => 'added.txt',
        ], 'new bytes');

        $drafturl = (new \moodle_url("/draftfile.php/{$usercontext->id}/user/draft/{$draftitemid}/added.txt"))->out(false);
        $html = '<p>Keep @@PLUGINFILE@@/existing.txt and <a href="' . $drafturl . '">added</a></p>';

        $current = content_reader::field('core_course', 'course', (int) $course->id, 'summary', (int) $course->id);
        $req = new write_request();
        $req->component = 'core_course';
        $req->itemtype = 'course';
        $req->itemid = (int) $course->id;
        $req->field = 'summary';
        $req->text = $html;
        $req->format = FORMAT_HTML;
        $req->draftitemid = $draftitemid;
        $req->reason = 'attach file';
        $req->expectedhash = $current['hash'];

        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('ok', $res->status);
        $this->assertStringContainsString('@@PLUGINFILE@@/added.txt', (string) $res->newtext);
        $this->assertTrue($fs->file_exists($context->id, 'course', 'summary', 0, '/', 'existing.txt'));
        $this->assertTrue($fs->file_exists($context->id, 'course', 'summary', 0, '/', 'added.txt'));
    }

    /**
     * file_merger::merge_and_save() refuses a draft area over the file area limit instead of failing with a TypeError.
     */
    public function test_file_merger_refuses_draft_area_over_limit(): void {
        global $USER;

        $course = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($course->id);
        $fs = get_file_storage();
        $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'course',
            'filearea' => 'summary',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'existing.txt',
        ], str_repeat('e', 100));

        $draftitemid = file_get_unused_draft_itemid();
        $fs->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => 'large.txt',
        ], str_repeat('l', 100));

        try {
            file_merger::merge_and_save($draftitemid, $context, 'course', 'summary', 0, '<p>text</p>', 150);
            $this->fail('Expected content_exception for a draft area over the limit.');
        } catch (content_exception $e) {
            $this->assertSame('invalidrequest', $e->contentcode);
        }
        $this->assertTrue($fs->file_exists($context->id, 'course', 'summary', 0, '/', 'existing.txt'));
        $this->assertFalse($fs->file_exists($context->id, 'course', 'summary', 0, '/', 'large.txt'));
    }

    /**
     * The course map reports hasfiles per field from one bulk lookup of the course file areas.
     */
    public function test_course_map_reports_hasfiles(): void {
        $course = $this->getDataGenerator()->create_course(['summary' => '<p>@@PLUGINFILE@@/course.txt</p>']);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $fs = get_file_storage();
        $fs->create_file_from_string([
            'contextid' => \context_course::instance($course->id)->id,
            'component' => 'course',
            'filearea' => 'summary',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'course.txt',
        ], 'course file');
        $fs->create_file_from_string([
            'contextid' => \context_module::instance($page->cmid)->id,
            'component' => 'mod_page',
            'filearea' => 'intro',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'intro.txt',
        ], 'intro file');

        $map = content_reader::course_map((int) $course->id);

        $coursefiles = array_column($map['fields'], 'hasfiles', 'field');
        $this->assertTrue($coursefiles['summary']);
        $this->assertFalse($coursefiles['fullname']);

        $modules = array_merge(...array_column($map['sections'], 'modules'));
        $this->assertCount(2, $modules);
        foreach ($modules as $module) {
            $modfiles = array_column($module['fields'], 'hasfiles', 'field');
            $this->assertSame((int) $module['cmid'] === (int) $page->cmid, $modfiles['intro']);
            $this->assertFalse($modfiles['name']);
        }
    }

    /**
     * Hidden activities and sections are invisible to readers without the matching viewhidden capabilities.
     */
    public function test_hidden_items_invisible_without_viewhidden_capabilities(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        $course = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $visible = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Open zeta']);
        $hidden = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Hidden zeta']);
        set_coursemodule_visible($hidden->cmid, 0);
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 2], '*', MUST_EXIST);
        $DB->update_record('course_sections', (object) ['id' => $section->id, 'name' => 'Secret zeta', 'visible' => 0]);
        rebuild_course_cache($course->id, true);

        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, $roleid);
        $context = \context_course::instance($course->id);
        assign_capability('moodle/course:contentread', CAP_ALLOW, $roleid, $context->id, true);
        $this->setUser($user);

        $read = content_reader::field('mod_page', 'cm', (int) $visible->cmid, 'name', (int) $course->id);
        $this->assertSame('Open zeta', $read['text']);
        foreach ([['mod_page', 'cm', (int) $hidden->cmid], ['core_course', 'section', (int) $section->id]] as [$comp, $type, $id]) {
            try {
                content_reader::field($comp, $type, $id, 'name', (int) $course->id);
                $this->fail("Expected itemnotfound for hidden {$type}");
            } catch (content_exception $e) {
                $this->assertSame('itemnotfound', $e->contentcode);
            }
        }

        $map = content_reader::course_map((int) $course->id);
        $this->assertNotContains((int) $section->id, array_column($map['sections'], 'sectionid'));
        $cmids = array_column(array_merge(...array_column($map['sections'], 'modules')), 'cmid');
        $this->assertContains((int) $visible->cmid, $cmids);
        $this->assertNotContains((int) $hidden->cmid, $cmids);

        $hits = content_search::run((int) $course->id, 'zeta')['hits'];
        $this->assertSame([(int) $visible->cmid], array_values(array_unique(array_column($hits, 'itemid'))));

        // A teacher who can see hidden content still reads it.
        $this->setAdminUser();
        $read = content_reader::field('mod_page', 'cm', (int) $hidden->cmid, 'name', (int) $course->id);
        $this->assertSame('Hidden zeta', $read['text']);
    }

    /**
     * Activities queued for asynchronous deletion cannot be read or written.
     */
    public function test_module_pending_deletion_not_found(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $page->cmid]);

        $this->expectException(content_exception::class);
        $this->expectExceptionMessage(get_string('contentapi_itemnotfound', 'core_course'));
        content_reader::field('mod_page', 'cm', (int) $page->cmid, 'name', (int) $course->id);
    }

    /**
     * Writing an activity field bumps the course cache revision so the course page shows the new text.
     */
    public function test_activity_write_bumps_course_cacherev(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Before']);
        $before = (int) $DB->get_field('course', 'cacherev', ['id' => $course->id]);
        get_fast_modinfo($course->id);

        $current = content_reader::field('mod_page', 'cm', (int) $page->cmid, 'name', (int) $course->id);
        $req = new write_request();
        $req->component = 'mod_page';
        $req->itemtype = 'cm';
        $req->itemid = (int) $page->cmid;
        $req->field = 'name';
        $req->text = 'After';
        $req->reason = 'rename';
        $req->expectedhash = $current['hash'];
        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);

        $this->assertSame('ok', $res->status);
        $this->assertGreaterThan($before, (int) $DB->get_field('course', 'cacherev', ['id' => $course->id]));
        $this->assertSame('After', get_fast_modinfo($course->id)->get_cm($page->cmid)->name);
    }

    /**
     * A text format sent for a field without a format (course full name) is refused.
     */
    public function test_format_refused_for_formatless_field(): void {
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Plain name']);
        $current = content_reader::field('core_course', 'course', (int) $course->id, 'fullname', (int) $course->id);

        $req = new write_request();
        $req->component = 'core_course';
        $req->itemtype = 'course';
        $req->itemid = (int) $course->id;
        $req->field = 'fullname';
        $req->text = 'New name';
        $req->format = FORMAT_HTML;
        $req->reason = 'rename';
        $req->expectedhash = $current['hash'];
        $res = (new content_writer(content_writer::new_batchid(), false))->write($req, (int) $course->id);
        $this->assertSame('refused', $res->status);
        $this->assertSame('invalidrequest', $res->code);

        $req->format = null;
        $this->assertSame('ok', (new content_writer(content_writer::new_batchid(), false))->write($req, (int) $course->id)->status);
    }
}
