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

namespace mod_page\local;

use core_course\local\content\content_reader;
use core_course\local\content\content_writer;
use core_course\local\content\dialect_registry;
use core_course\local\content\provider_registry;
use core_course\local\content\write_request;

/**
 * Tests for the mod_page content provider.
 *
 * @package    mod_page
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
     * Verify hook discovery and field definitions for mod_page.
     */
    public function test_hook_registration_and_fields(): void {
        $provider = provider_registry::get('mod_page', 'cm');
        $this->assertInstanceOf(content_provider::class, $provider);

        $fields = $provider->get_fields();
        $this->assertSame(['name', 'intro', 'content'], array_keys($fields));
        $this->assertFalse($fields['name']->hasformat);
        $this->assertSame(1333, $fields['name']->maxlength);
        $this->assertTrue($fields['intro']->hasformat);
        $this->assertSame('intro', $fields['intro']->filearea);
        $this->assertTrue($fields['content']->hasformat);
        $this->assertSame('content', $fields['content']->filearea);
    }

    /**
     * Writing page content increments revision and preserves name and intro.
     */
    public function test_write_content_increments_revision_and_preserves_name_intro(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'Original Page',
            'intro' => '<p>Keep this intro</p>',
            'introformat' => FORMAT_HTML,
            'content' => '<p>Initial body</p>',
            'contentformat' => FORMAT_HTML,
        ]);

        $initialrev = (int) $DB->get_field('page', 'revision', ['id' => $page->id], MUST_EXIST);
        $current = content_reader::field('mod_page', 'cm', (int) $page->cmid, 'content', (int) $course->id);

        $req = new write_request();
        $req->component = 'mod_page';
        $req->itemtype = 'cm';
        $req->itemid = (int) $page->cmid;
        $req->field = 'content';
        $req->mode = 'replace';
        $req->text = '<p>Updated body</p>';
        $req->format = FORMAT_HTML;
        $req->expectedhash = $current['hash'];
        $req->reason = 'Update page body';

        // Dry run must leave revision and content unchanged.
        $dry = (new content_writer(content_writer::new_batchid(), true))->write_or_throw($req, (int) $course->id);
        $this->assertSame('ok', $dry->status);
        $this->assertSame($initialrev, (int) $DB->get_field('page', 'revision', ['id' => $page->id], MUST_EXIST));

        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('ok', $res->status);

        $row = $DB->get_record('page', ['id' => $page->id], '*', MUST_EXIST);
        $this->assertSame('<p>Updated body</p>', $row->content);
        $this->assertSame($initialrev + 1, (int) $row->revision);
        $this->assertSame('Original Page', $row->name);
        $this->assertSame('<p>Keep this intro</p>', $row->intro);

        $provider = provider_registry::get('mod_page', 'cm');
        $candidates = $provider->search_candidates((int) $course->id, ['content'], 'Updated body');
        $this->assertCount(1, $candidates);
        $this->assertSame((int) $page->cmid, $candidates[0]['itemid']);
    }
}
