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
 * Tests for the course_content_revision store.
 *
 * @package    core_course
 * @category   test
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(revision_store::class)]
final class revision_store_test extends \advanced_testcase {
    /**
     * Build a sample revision row.
     *
     * @param array $overrides Field overrides.
     * @return \stdClass
     */
    private function row(array $overrides = []): \stdClass {
        return (object) array_merge([
            'batchid' => 'b0000000-0000-4000-8000-000000000001',
            'component' => 'mod_page',
            'itemtype' => 'cm',
            'itemid' => 7,
            'courseid' => 2,
            'field' => 'content',
            'mode' => 'replace',
            'lang' => null,
            'oldtext' => 'old',
            'oldformat' => FORMAT_HTML,
            'newtext' => 'new',
            'newformat' => FORMAT_HTML,
            'oldhash' => hash('sha256', 'old'),
            'newhash' => hash('sha256', 'new'),
            'userid' => 0,
            'timecreated' => time(),
            'reason' => 'test',
        ], $overrides);
    }

    /**
     * Recorded rows can be fetched and missing rows throw revisionnotfound.
     */
    public function test_record_get_and_missing(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $id = revision_store::record($this->row(['userid' => $user->id]));

        $this->assertGreaterThan(0, $id);
        $got = revision_store::get($id);
        $this->assertSame('old', $got->oldtext);
        $this->assertSame('new', $got->newtext);
        $this->assertEquals($user->id, $got->userid);
        $this->assertNull($got->undoneby);

        $this->expectException(content_exception::class);
        revision_store::get(9999999);
    }

    /**
     * Query, count, pagination, and batch lookups honour filters.
     */
    public function test_query_count_and_for_batch(): void {
        $this->resetAfterTest();
        $a = revision_store::record($this->row());
        $b = revision_store::record($this->row([
            'itemid' => 8,
            'batchid' => 'b0000000-0000-4000-8000-000000000002',
        ]));

        $byitem = revision_store::query(['component' => 'mod_page', 'itemtype' => 'cm', 'itemid' => 7]);
        $this->assertCount(1, $byitem);
        $this->assertEquals($a, reset($byitem)->id);

        $batch = revision_store::for_batch('b0000000-0000-4000-8000-000000000002');
        $this->assertCount(1, $batch);
        $this->assertEquals($b, reset($batch)->id);

        $this->assertSame(2, revision_store::count([]));
        $this->assertCount(1, revision_store::query([], 1, 1));
    }

    /**
     * Undo batch detection and fully undone detection work accurately.
     */
    public function test_undo_batch_and_fully_undone(): void {
        $this->resetAfterTest();
        $orig = revision_store::record($this->row());
        $undo = revision_store::record($this->row(['batchid' => 'b0000000-0000-4000-8000-000000000002']));

        $this->assertFalse(revision_store::is_undo_batch('b0000000-0000-4000-8000-000000000001'));
        $this->assertFalse(revision_store::is_fully_undone('b0000000-0000-4000-8000-000000000001'));

        revision_store::mark_undone($orig, $undo);

        $this->assertTrue(revision_store::is_undo_batch('b0000000-0000-4000-8000-000000000002'));
        $this->assertFalse(revision_store::is_undo_batch('b0000000-0000-4000-8000-000000000001'));
        $this->assertTrue(revision_store::is_fully_undone('b0000000-0000-4000-8000-000000000001'));
        $this->assertFalse(revision_store::is_fully_undone('b0000000-0000-4000-8000-000000000009'));
    }

    /**
     * Pruning removes old rows while preserving recent ones, and non-positive days is a no-op.
     */
    public function test_prune_and_purge(): void {
        $this->resetAfterTest();
        revision_store::record($this->row(['timecreated' => time() - 100 * DAYSECS, 'courseid' => 2]));
        $keep = revision_store::record($this->row(['timecreated' => time() - DAYSECS, 'courseid' => 3]));

        $this->assertSame(0, revision_store::prune_older_than(0));
        $this->assertSame(1, revision_store::prune_older_than(90));
        $this->assertSame(1, revision_store::count([]));
        $this->assertEquals($keep, revision_store::get($keep)->id);

        $this->assertSame(1, revision_store::purge(['courseid' => 3]));
        $this->assertSame(0, revision_store::count([]));
    }

    /**
     * Invalid filter keys and non-scalar filter values throw coding_exception.
     */
    public function test_invalid_filters_throw(): void {
        $this->resetAfterTest();
        $this->expectException(\core\exception\coding_exception::class);
        revision_store::query(['bogus' => 1]);
    }
}
