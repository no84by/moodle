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

namespace mod_label\local;

use core_course\local\content\content_reader;
use core_course\local\content\content_writer;
use core_course\local\content\dialect_registry;
use core_course\local\content\provider_registry;
use core_course\local\content\write_request;

/**
 * Tests for the mod_label content provider.
 *
 * @package    mod_label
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
     * Verify hook discovery and field definitions for mod_label.
     */
    public function test_hook_registration_and_fields(): void {
        $provider = provider_registry::get('mod_label', 'cm');
        $this->assertInstanceOf(content_provider::class, $provider);
        $this->assertSame(['name', 'intro'], array_keys($provider->get_fields()));
    }

    /**
     * Writing label intro keeps label.name synced via get_label_name().
     */
    public function test_intro_write_syncs_label_name(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/label/lib.php');

        $course = $this->getDataGenerator()->create_course();
        $label = $this->getDataGenerator()->create_module('label', [
            'course' => $course->id,
            'intro' => '<p>Old label text</p>',
            'introformat' => FORMAT_HTML,
        ]);

        $current = content_reader::field('mod_label', 'cm', (int) $label->cmid, 'intro', (int) $course->id);

        $req = new write_request();
        $req->component = 'mod_label';
        $req->itemtype = 'cm';
        $req->itemid = (int) $label->cmid;
        $req->field = 'intro';
        $req->mode = 'replace';
        $req->text = '<p>Updated label summary text for students</p>';
        $req->format = FORMAT_HTML;
        $req->expectedhash = $current['hash'];
        $req->reason = 'Update label intro';

        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('ok', $res->status);

        $row = $DB->get_record('label', ['id' => $label->id], '*', MUST_EXIST);
        $expectedname = get_label_name((object) [
            'coursemodule' => (int) $label->cmid,
            'name' => '',
            'intro' => '<p>Updated label summary text for students</p>',
            'introformat' => FORMAT_HTML,
        ]);
        $this->assertSame('<p>Updated label summary text for students</p>', $row->intro);
        $this->assertSame($expectedname, $row->name);
        $this->assertSame('Updated label summary text for students', $row->name);
    }
}
