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

namespace mod_quiz\local;

use core\di;
use core\hook\manager;
use core_course\local\content\content_reader;
use core_course\local\content\content_writer;
use core_course\local\content\dialect_registry;
use core_course\local\content\provider_registry;
use core_course\local\content\write_request;

/**
 * Tests for the mod_quiz content provider and hook registration.
 *
 * @package    mod_quiz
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
     * Verify mod_quiz registers its content provider while preserving existing override_manager hooks.
     */
    public function test_hook_registration_preserves_existing_callbacks(): void {
        $provider = provider_registry::get('mod_quiz', 'cm');
        $this->assertInstanceOf(content_provider::class, $provider);
        $this->assertSame(['name', 'intro'], array_keys($provider->get_fields()));

        $hookmanager = di::get(manager::class);
        $addedcallbacks = array_column(
            $hookmanager->get_callbacks_for_hook(\core_group\hook\after_group_membership_added::class),
            'callback',
        );
        $removedcallbacks = array_column(
            $hookmanager->get_callbacks_for_hook(\core_group\hook\after_group_membership_removed::class),
            'callback',
        );
        $this->assertContains(override_manager::class . '::after_group_membership_added', $addedcallbacks);
        $this->assertContains(override_manager::class . '::after_group_membership_removed', $removedcallbacks);
    }

    /**
     * Reading and writing quiz name and intro updates database records cleanly.
     */
    public function test_name_and_intro_read_write(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', [
            'course' => $course->id,
            'name' => 'Initial Quiz',
            'intro' => '<p>Initial quiz intro</p>',
            'introformat' => FORMAT_HTML,
        ]);

        $namefield = content_reader::field('mod_quiz', 'cm', (int) $quiz->cmid, 'name', (int) $course->id);
        $req = new write_request();
        $req->component = 'mod_quiz';
        $req->itemtype = 'cm';
        $req->itemid = (int) $quiz->cmid;
        $req->field = 'name';
        $req->mode = 'replace';
        $req->text = 'Renamed Quiz';
        $req->expectedhash = $namefield['hash'];
        $req->reason = 'Rename quiz';

        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('ok', $res->status);
        $this->assertSame('Renamed Quiz', $DB->get_field('quiz', 'name', ['id' => $quiz->id]));

        $introfield = content_reader::field('mod_quiz', 'cm', (int) $quiz->cmid, 'intro', (int) $course->id);
        $req->field = 'intro';
        $req->text = '<p>Updated quiz instructions</p>';
        $req->format = FORMAT_HTML;
        $req->expectedhash = $introfield['hash'];
        $req->reason = 'Update quiz intro';

        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('ok', $res->status);
        $this->assertSame('<p>Updated quiz instructions</p>', $DB->get_field('quiz', 'intro', ['id' => $quiz->id]));
    }
}
