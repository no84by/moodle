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
 * Tests for batch undo and single-revision rollback via undo_service.
 *
 * @package    core_course
 * @category   test
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(undo_service::class)]
final class undo_service_test extends \advanced_testcase {
    /** @var \stdClass Primary course. */
    private \stdClass $course;

    /** @var \stdClass Secondary course for isolation checks. */
    private \stdClass $othercourse;

    /** @var object Mutable provider state. */
    private object $providerstate;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();

        $this->course = $this->getDataGenerator()->create_course();
        $this->othercourse = $this->getDataGenerator()->create_course();

        $this->providerstate = (object) [
            'items' => [
                1 => ['courseid' => (int) $this->course->id, 'text' => 'v0', 'format' => FORMAT_HTML],
                2 => ['courseid' => (int) $this->course->id, 'text' => 'w0', 'format' => FORMAT_HTML],
            ],
        ];

        $state = $this->providerstate;
        $provider = new class ($state) implements content_provider {
            /**
             * Constructor.
             *
             * @param object $state Shared mutable state.
             */
            public function __construct(
                /** @var object Shared mutable state. */
                private object $state,
            ) {
            }

            #[\Override]
            public function get_component(): string {
                return 'core_course';
            }

            #[\Override]
            public function get_itemtype(): string {
                return 'fake';
            }

            #[\Override]
            public function get_fields(): array {
                return ['body' => new field_definition(hasformat: true)];
            }

            #[\Override]
            public function load(int $itemid): content_item {
                if (!isset($this->state->items[$itemid])) {
                    throw new \dml_missing_record_exception('fake', null, ['id' => $itemid]);
                }
                $row = $this->state->items[$itemid];
                $item = new content_item();
                $item->itemid = $itemid;
                $item->courseid = $row['courseid'];
                $item->context = \context_course::instance($row['courseid']);
                $item->viewurl = 'https://example.invalid/view/' . $itemid;
                $item->displayname = 'Item ' . $itemid;
                return $item;
            }

            #[\Override]
            public function read(content_item $item, string $field): field_value {
                $row = $this->state->items[$item->itemid];
                return new field_value($row['text'], $row['format']);
            }

            #[\Override]
            public function validate(content_item $item, string $field, field_value $new): field_value {
                return $new;
            }

            #[\Override]
            public function write(content_item $item, string $field, field_value $new, ?int $draftitemid): void {
                $this->state->items[$item->itemid]['text'] = $new->text;
                $this->state->items[$item->itemid]['format'] = $new->format;
            }

            #[\Override]
            public function get_required_capabilities(string $field): array {
                return ['moodle/course:update'];
            }

            #[\Override]
            public function after_commit(content_item $item, string $field): void {
            }

            #[\Override]
            public function search_candidates(int $courseid, array $fields, string $like): array {
                return [];
            }

            #[\Override]
            public function map_items(int $courseid): array {
                return [];
            }
        };

        provider_registry::reset();
        provider_registry::register($provider);
        dialect_registry::reset();
        dialect_registry::register(new span_multilang_dialect());
    }

    protected function tearDown(): void {
        provider_registry::reset();
        dialect_registry::reset();
        parent::tearDown();
    }

    /**
     * Batch undo executes in reverse order and skips already-undone rows on repeat.
     */
    public function test_undo_batch_reverse_order_and_idempotency(): void {
        $batchid = content_writer::new_batchid();
        $writer = new content_writer($batchid, false);

        $r1 = new write_request();
        $r1->component = 'core_course';
        $r1->itemtype = 'fake';
        $r1->itemid = 1;
        $r1->field = 'body';
        $r1->text = 'v1';
        $r1->reason = 'step 1';
        $r1->expectedhash = content_hash::field('v0', FORMAT_HTML);
        $w1 = $writer->write_or_throw($r1, (int) $this->course->id);

        $r2 = clone $r1;
        $r2->itemid = 2;
        $r2->text = 'w1';
        $r2->expectedhash = content_hash::field('w0', FORMAT_HTML);
        $w2 = $writer->write_or_throw($r2, (int) $this->course->id);

        $r3 = clone $r1;
        $r3->text = 'v2';
        $r3->expectedhash = $w1->newhash;
        $w3 = $writer->write_or_throw($r3, (int) $this->course->id);

        $results = undo_service::undo_batch($batchid, 'revert', (int) $this->course->id);
        $this->assertCount(3, $results);
        $this->assertSame([$w3->revisionid, $w2->revisionid, $w1->revisionid], array_column($results, 'sourcerevisionid'));
        $this->assertSame('v0', $this->providerstate->items[1]['text']);
        $this->assertSame('w0', $this->providerstate->items[2]['text']);

        $again = undo_service::undo_batch($batchid, 'revert again', (int) $this->course->id);
        foreach ($again as $entry) {
            $this->assertSame('skipped', $entry->result->status);
        }
    }

    /**
     * Rollback detects concurrent edits and succeeds when forced.
     */
    public function test_rollback_conflict_and_force(): void {
        $batchid = content_writer::new_batchid();
        $writer = new content_writer($batchid, false);

        $r = new write_request();
        $r->component = 'core_course';
        $r->itemtype = 'fake';
        $r->itemid = 1;
        $r->field = 'body';
        $r->text = 'v1';
        $r->reason = 'edit';
        $r->expectedhash = content_hash::field('v0', FORMAT_HTML);
        $w = $writer->write_or_throw($r, (int) $this->course->id);

        $this->providerstate->items[1]['text'] = 'edited manually';
        $conflict = undo_service::rollback($w->revisionid, 'undo', (int) $this->course->id, false);
        $this->assertSame('conflict', $conflict->status);
        $this->assertSame('edited manually', $this->providerstate->items[1]['text']);

        $forced = undo_service::rollback($w->revisionid, 'undo', (int) $this->course->id, true);
        $this->assertSame('ok', $forced->status);
        $this->assertSame('v0', $this->providerstate->items[1]['text']);
        $this->assertEquals($forced->revisionid, revision_store::get($w->revisionid)->undoneby);
    }

    /**
     * Cross-course batch undo or rollback is rejected with not-found.
     */
    public function test_cross_course_undo_and_rollback_rejected(): void {
        $batchid = content_writer::new_batchid();
        $writer = new content_writer($batchid, false);

        $r = new write_request();
        $r->component = 'core_course';
        $r->itemtype = 'fake';
        $r->itemid = 1;
        $r->field = 'body';
        $r->text = 'v1';
        $r->reason = 'edit';
        $r->expectedhash = content_hash::field('v0', FORMAT_HTML);
        $w = $writer->write_or_throw($r, (int) $this->course->id);

        try {
            undo_service::undo_batch($batchid, 'cross course', (int) $this->othercourse->id);
            $this->fail('Expected batchnotfound exception');
        } catch (content_exception $e) {
            $this->assertSame('batchnotfound', $e->contentcode);
        }

        $this->expectException(content_exception::class);
        undo_service::rollback($w->revisionid, 'cross course', (int) $this->othercourse->id);
    }

    /**
     * Missing undo capability refuses the operation.
     */
    public function test_undo_without_capability_refused(): void {
        $batchid = content_writer::new_batchid();
        $writer = new content_writer($batchid, false);

        $r = new write_request();
        $r->component = 'core_course';
        $r->itemtype = 'fake';
        $r->itemid = 1;
        $r->field = 'body';
        $r->text = 'v1';
        $r->reason = 'edit';
        $r->expectedhash = content_hash::field('v0', FORMAT_HTML);
        $w = $writer->write_or_throw($r, (int) $this->course->id);

        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);

        $this->expectException(content_exception::class);
        undo_service::rollback($w->revisionid, 'nope', (int) $this->course->id);
    }

    /**
     * A write that undoes an already-undone revision is refused under the field lock, so concurrent undos cannot
     * both apply.
     */
    public function test_undo_of_undone_revision_refused_under_lock(): void {
        global $DB;

        $r = new write_request();
        $r->component = 'core_course';
        $r->itemtype = 'fake';
        $r->itemid = 1;
        $r->field = 'body';
        $r->text = 'v1';
        $r->reason = 'edit';
        $r->expectedhash = content_hash::field('v0', FORMAT_HTML);
        $w = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($r, (int) $this->course->id);

        // A competing undo loaded the revision before this one was marked undone.
        $stale = revision_store::get($w->revisionid);
        $first = undo_service::rollback($w->revisionid, 'undo', (int) $this->course->id);
        $this->assertSame('ok', $first->status);
        $this->assertNotEmpty(revision_store::get($w->revisionid)->undoneby);

        $u = new write_request();
        $u->component = 'core_course';
        $u->itemtype = 'fake';
        $u->itemid = 1;
        $u->field = 'body';
        $u->text = $stale->oldtext;
        $u->reason = 'second undo';
        $u->overwrite = true;
        $u->undoesrevisionid = (int) $stale->id;
        $second = (new content_writer(content_writer::new_batchid(), false))->write($u, (int) $this->course->id);
        $this->assertSame('refused', $second->status);
        $this->assertSame('undoalreadydone', $second->code);
        $this->assertSame(2, $DB->count_records(revision_store::TABLE));
    }

    /**
     * Undo and rollback need moodle/course:contentread because they return the restored text.
     */
    public function test_undo_requires_contentread(): void {
        global $DB;

        $r = new write_request();
        $r->component = 'core_course';
        $r->itemtype = 'fake';
        $r->itemid = 1;
        $r->field = 'body';
        $r->text = 'v1';
        $r->reason = 'edit';
        $r->expectedhash = content_hash::field('v0', FORMAT_HTML);
        $w = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($r, (int) $this->course->id);

        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        $this->getDataGenerator()->enrol_user($user->id, $this->course->id, $roleid);
        $context = \context_course::instance($this->course->id);
        foreach (['moodle/course:contentundo', 'moodle/course:contentwrite', 'moodle/course:update'] as $cap) {
            assign_capability($cap, CAP_ALLOW, $roleid, $context->id, true);
        }
        assign_capability('moodle/course:contentread', CAP_PROHIBIT, $roleid, $context->id, true);
        $this->setUser($user);

        $res = undo_service::rollback($w->revisionid, 'undo', (int) $this->course->id);
        $this->assertSame('refused', $res->status);
        $this->assertSame('nocapability', $res->code);
        $this->assertSame('v1', $this->providerstate->items[1]['text']);
        $this->assertEmpty($DB->get_field(revision_store::TABLE, 'undoneby', ['id' => $w->revisionid]));
    }
}
