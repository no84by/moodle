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

namespace mod_assign\local;

use core_course\local\content\content_reader;
use core_course\local\content\content_writer;
use core_course\local\content\dialect_registry;
use core_course\local\content\provider_registry;
use core_course\local\content\write_request;

/**
 * Tests for the mod_assign content provider.
 *
 * @package    mod_assign
 * @category   test
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(content_provider::class)]
final class content_provider_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        provider_registry::reset();
        dialect_registry::reset();
    }

    #[\Override]
    protected function tearDown(): void {
        provider_registry::reset();
        dialect_registry::reset();
        parent::tearDown();
    }

    /**
     * Verify hook discovery and field definitions for mod_assign.
     */
    public function test_hook_registration_and_fields(): void {
        $provider = provider_registry::get('mod_assign', 'cm');
        $this->assertInstanceOf(content_provider::class, $provider);

        $fields = $provider->get_fields();
        $this->assertSame(['name', 'intro', 'activity'], array_keys($fields));
        $this->assertTrue($fields['activity']->hasformat);
        $this->assertSame('activityattachment', $fields['activity']->filearea);
    }

    /**
     * Writing assignment activity updates activity, activityformat, and activityattachment files.
     */
    public function test_activity_read_write_and_filearea(): void {
        global $DB, $USER;

        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', [
            'course' => $course->id,
            'activityeditor' => ['text' => '<p>Old instructions</p>', 'format' => FORMAT_HTML],
        ]);

        $current = content_reader::field('mod_assign', 'cm', (int) $assign->cmid, 'activity', (int) $course->id);
        $this->assertSame('<p>Old instructions</p>', $current['text']);

        $draftitemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => 'rubric.txt',
        ], 'Assignment rubric');

        $drafturl = \moodle_url::make_draftfile_url($draftitemid, '/', 'rubric.txt')->out(false);

        $req = new write_request();
        $req->component = 'mod_assign';
        $req->itemtype = 'cm';
        $req->itemid = (int) $assign->cmid;
        $req->field = 'activity';
        $req->mode = 'replace';
        $req->text = '<p>Updated instructions <a href="' . $drafturl . '">rubric</a></p>';
        $req->format = FORMAT_HTML;
        $req->draftitemid = $draftitemid;
        $req->expectedhash = $current['hash'];
        $req->reason = 'Update assignment activity instructions';

        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('ok', $res->status);
        $this->assertStringContainsString('@@PLUGINFILE@@/rubric.txt', $res->newtext);

        $row = $DB->get_record('assign', ['id' => $assign->id], '*', MUST_EXIST);
        $this->assertSame($res->newtext, $row->activity);
        $this->assertSame((int) FORMAT_HTML, (int) $row->activityformat);

        $after = content_reader::field('mod_assign', 'cm', (int) $assign->cmid, 'activity', (int) $course->id);
        $this->assertCount(1, $after['files']);
        $this->assertSame('rubric.txt', $after['files'][0]['filename']);
        $this->assertSame('activityattachment', $after['files'][0]['filearea']);
    }
}
