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

use core\exception\precondition_failed_exception;
use core\router\conditional_request;

/**
 * Tests for the Content API write door (content_writer).
 *
 * @package    core_course
 * @category   test
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(content_writer::class)]
final class content_writer_test extends \advanced_testcase {
    /** @var \stdClass Primary test course. */
    private \stdClass $course;

    /** @var \stdClass Secondary test course for IDOR checks. */
    private \stdClass $othercourse;

    /** @var object In-memory fake provider state. */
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
                1 => ['courseid' => (int) $this->course->id, 'text' => 'old text', 'format' => FORMAT_HTML],
                2 => ['courseid' => (int) $this->othercourse->id, 'text' => 'other text', 'format' => FORMAT_HTML],
            ],
            'cap' => 'moodle/course:update',
            'commits' => 0,
            'throwonwrite' => false,
            'rebuildcache' => false,
            'throwoncommit' => false,
            'rejectinvalid' => false,
            'normalize' => false,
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
                return [
                    'body' => new field_definition(hasformat: true, filearea: null, maxlength: 1333),
                ];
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
                $item->timemodified = 1700000000;
                $item->displayname = 'Fake ' . $itemid;
                return $item;
            }

            #[\Override]
            public function read(content_item $item, string $field): field_value {
                $row = $this->state->items[$item->itemid];
                return new field_value($row['text'], $row['format']);
            }

            #[\Override]
            public function validate(content_item $item, string $field, field_value $new): field_value {
                if ($this->state->rejectinvalid && trim($new->text) === 'INVALID') {
                    throw new content_exception('invalidvalue', ['field' => $field, 'detail' => 'Rejected by provider.']);
                }
                if ($this->state->normalize) {
                    return new field_value(trim($new->text), $new->format);
                }
                return $new;
            }

            #[\Override]
            public function write(content_item $item, string $field, field_value $new, ?int $draftitemid): void {
                if ($this->state->rebuildcache) {
                    // Like core update APIs: bump the course cache revision inside the write transaction.
                    rebuild_course_cache($this->state->items[$item->itemid]['courseid'], true);
                }
                if ($this->state->throwonwrite) {
                    throw new \RuntimeException('boom');
                }
                $this->state->items[$item->itemid]['text'] = $new->text;
                $this->state->items[$item->itemid]['format'] = $new->format;
            }

            #[\Override]
            public function get_required_capabilities(string $field): array {
                return [$this->state->cap];
            }

            #[\Override]
            public function after_commit(content_item $item, string $field): void {
                if ($this->state->throwoncommit) {
                    throw new \RuntimeException('commit hook boom');
                }
                $this->state->commits++;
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

        content_writer::$locktimeout = 10;
        unset_config('coursecontentapiwritablecourses', 'core_course');
        set_config('contentapirequireexpectedhash', 1, 'core_course');
        set_config('contentapimaxtextbytes', 1048576, 'core_course');
    }

    protected function tearDown(): void {
        content_writer::$locktimeout = 10;
        provider_registry::reset();
        dialect_registry::reset();
        parent::tearDown();
    }

    /**
     * Build a write_request with sensible defaults.
     *
     * @param array $overrides Property overrides.
     * @return write_request
     */
    private function req(array $overrides = []): write_request {
        $r = new write_request();
        $r->component = 'core_course';
        $r->itemtype = 'fake';
        $r->itemid = 1;
        $r->field = 'body';
        $r->mode = 'replace';
        $r->text = 'new text';
        $r->reason = 'test';
        $r->expectedhash = content_hash::field('old text', FORMAT_HTML);
        foreach ($overrides as $k => $v) {
            $r->$k = $v;
        }
        return $r;
    }

    /**
     * Replace write records revision, updates value, and emits post-write ETag.
     */
    public function test_replace_writes_revision_and_post_write_etag(): void {
        global $DB;

        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($this->req(), (int) $this->course->id);
        $this->assertSame('ok', $res->status);
        $this->assertSame('new text', $this->providerstate->items[1]['text']);
        $this->assertSame(content_hash::field('new text', FORMAT_HTML), $res->newhash);
        $this->assertNotEmpty($res->etag);

        $canonical = content_reader::field('core_course', 'fake', 1, 'body', (int) $this->course->id);
        $this->assertSame($canonical, $res->fielditem);
        $this->assertSame(conditional_request::generate_etag($canonical), $res->etag);

        $rev = revision_store::get($res->revisionid);
        $this->assertSame('old text', $rev->oldtext);
        $this->assertSame('new text', $rev->newtext);
        $this->assertSame(1, $DB->count_records(revision_store::TABLE));
        $this->assertSame(1, $this->providerstate->commits);
    }

    /**
     * Cross-course IDOR attempts are rejected with itemnotfound (HTTP 404).
     */
    public function test_cross_course_idor_is_rejected(): void {
        $writer = new content_writer(content_writer::new_batchid(), false);
        $res = $writer->write($this->req(['itemid' => 2]), (int) $this->course->id);
        $this->assertSame('refused', $res->status);
        $this->assertSame('itemnotfound', $res->code);
        $this->assertSame('other text', $this->providerstate->items[2]['text']);

        $this->expectException(content_exception::class);
        $writer->write_or_throw($this->req(['itemid' => 2]), (int) $this->course->id);
    }

    /**
     * If-Match ETag validation inside the lock accepts matching ETags and throws HTTP 412 on mismatch.
     */
    public function test_if_match_validation(): void {
        $canonical = content_reader::field('core_course', 'fake', 1, 'body', (int) $this->course->id);
        $etag = conditional_request::generate_etag($canonical);

        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw(
            $this->req(['expectedhash' => null]),
            (int) $this->course->id,
            $etag,
        );
        $this->assertSame('ok', $res->status);

        $this->expectException(precondition_failed_exception::class);
        (new content_writer(content_writer::new_batchid(), false))->write_or_throw(
            $this->req(['expectedhash' => null]),
            (int) $this->course->id,
            $etag,
        );
    }

    /**
     * Language mode validates block hash and updates only the targeted block.
     */
    public function test_lang_mode_updates_single_block(): void {
        $this->providerstate->items[1]['text'] = '<span lang="en" class="multilang">Hello</span>'
            . '<span lang="ro" class="multilang">Salut</span>';

        $res = (new content_writer(content_writer::new_batchid(), false))->write($this->req([
            'mode' => 'lang',
            'lang' => 'ro',
            'text' => 'Buna',
            'expectedhash' => content_hash::block('Salut'),
        ]));
        $this->assertSame('ok', $res->status);
        $this->assertSame(
            '<span lang="en" class="multilang">Hello</span><span lang="ro" class="multilang">Buna</span>',
            $this->providerstate->items[1]['text'],
        );
        $this->assertSame(content_hash::block('Buna'), $res->newhash);

        $conflict = (new content_writer(content_writer::new_batchid(), false))->write($this->req([
            'mode' => 'lang',
            'lang' => 'en',
            'text' => 'Hi',
            'expectedhash' => content_hash::field($this->providerstate->items[1]['text'], FORMAT_HTML),
        ]));
        $this->assertSame('conflict', $conflict->status);
        $this->assertSame('conflict', $conflict->code);
    }

    /**
     * Dry run returns no hash and no revision ID.
     */
    public function test_dry_run_makes_no_changes_and_emits_no_hash(): void {
        global $DB;

        $res = (new content_writer(content_writer::new_batchid(), true))->write($this->req());
        $this->assertSame('ok', $res->status);
        $this->assertNull($res->newhash);
        $this->assertNull($res->revisionid);
        $this->assertNull($res->etag);
        $this->assertSame('old text', $this->providerstate->items[1]['text']);
        $this->assertSame(0, $DB->count_records(revision_store::TABLE));
    }

    /**
     * A draftItemId that is zero or negative is refused before anything is loaded or written.
     */
    public function test_non_positive_draftitemid_refused(): void {
        foreach ([0, -5] as $draftitemid) {
            $res = (new content_writer(content_writer::new_batchid(), false))->write($this->req(['draftitemid' => $draftitemid]));
            $this->assertSame('refused', $res->status);
            $this->assertSame('invalidrequest', $res->code);
            $this->assertStringContainsString('draftItemId', $res->message);
        }
        $this->assertSame('old text', $this->providerstate->items[1]['text']);
    }

    /**
     * Items that belong to the site course (SITEID) are never writable.
     */
    public function test_site_course_items_not_writable(): void {
        global $DB;

        $this->providerstate->items[3] = ['courseid' => (int) SITEID, 'text' => 'site text', 'format' => FORMAT_HTML];
        $res = (new content_writer(content_writer::new_batchid(), false))->write($this->req([
            'itemid' => 3,
            'expectedhash' => content_hash::field('site text', FORMAT_HTML),
        ]));
        $this->assertSame('refused', $res->status);
        $this->assertSame('notwritablecourse', $res->code);
        $this->assertSame('site text', $this->providerstate->items[3]['text']);
        $this->assertSame(0, $DB->count_records(revision_store::TABLE));
    }

    /**
     * Token patterns in new text are refused.
     */
    public function test_token_in_text_refused(): void {
        $texts = ['see x/pluginfile.php?token=abc', 'a wstoken=1', 'https://example.invalid/webservice/pluginfile.php/1'];
        foreach ($texts as $text) {
            $res = (new content_writer(content_writer::new_batchid(), false))->write($this->req(['text' => $text]));
            $this->assertSame('refused', $res->status);
            $this->assertSame('tokenintext', $res->code);
        }
    }

    /**
     * Optional coursecontentapiwritablecourses restricts writes only when non-empty.
     */
    public function test_writablecourses_allowlist_restricts_only_when_non_empty(): void {
        set_config('coursecontentapiwritablecourses', (string) ($this->course->id + 999), 'core_course');
        $refused = (new content_writer(content_writer::new_batchid(), false))->write($this->req());
        $this->assertSame('refused', $refused->status);
        $this->assertSame('notwritablecourse', $refused->code);

        set_config('coursecontentapiwritablecourses', '', 'core_course');
        $allowed = (new content_writer(content_writer::new_batchid(), false))->write($this->req());
        $this->assertSame('ok', $allowed->status);
    }

    /**
     * Dual capability check requires both moodle/course:contentwrite and native capability.
     */
    public function test_dual_capability_enforcement(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $this->course->id, 'editingteacher');
        $role = $DB->get_record('role', ['shortname' => 'editingteacher'], '*', MUST_EXIST);
        assign_capability('moodle/course:contentwrite', CAP_ALLOW, $role->id, \context_system::instance()->id, true);

        $this->providerstate->cap = 'moodle/site:config';
        $this->setUser($user);
        $refused = (new content_writer(content_writer::new_batchid(), false))->write($this->req());
        $this->assertSame('refused', $refused->status);
        $this->assertSame('nocapability', $refused->code);

        $this->providerstate->cap = 'moodle/course:update';
        $ok = (new content_writer(content_writer::new_batchid(), false))->write($this->req());
        $this->assertSame('ok', $ok->status);
    }

    /**
     * Provider exception rolls back the revision row cleanly.
     */
    public function test_provider_exception_rolls_back_revision(): void {
        global $DB;
        $this->providerstate->throwonwrite = true;

        $res = (new content_writer(content_writer::new_batchid(), false))->write($this->req());
        $this->assertSame('error', $res->status);
        $this->assertNull($res->revisionid);
        $this->assertSame(0, $DB->count_records(revision_store::TABLE));
        $this->assertSame('old text', $this->providerstate->items[1]['text']);
        $this->assertDebuggingCalled();
    }

    /**
     * Lock timeout returns conflict / locktimeout without modifying content.
     */
    public function test_lock_timeout_conflicts(): void {
        global $CFG;
        if (!empty($CFG->preventfilelocking)) {
            $this->markTestSkipped('File locking is disabled on this site.');
        }
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        $factory = \core\lock\lock_config::get_lock_factory('core_course_content');
        $held = $factory->get_lock(content_writer::lock_key($this->req()), 1);
        $this->assertNotFalse($held);

        content_writer::$locktimeout = 1;
        try {
            $res = (new content_writer(content_writer::new_batchid(), false))->write($this->req());
        } finally {
            $held->release();
        }

        $this->assertSame('conflict', $res->status);
        $this->assertSame('locktimeout', $res->code);
        $this->assertSame('old text', $this->providerstate->items[1]['text']);
    }

    /**
     * Dry run invokes provider::validate() and returns normalised text or throws validation errors.
     */
    public function test_dry_run_runs_provider_validation_and_normalization(): void {
        global $DB;

        $this->providerstate->normalize = true;
        $ok = (new content_writer(content_writer::new_batchid(), true))->write_or_throw(
            $this->req(['text' => '  padded  ']),
            (int) $this->course->id,
        );
        $this->assertSame('ok', $ok->status);
        $this->assertSame('padded', $ok->newtext);
        $this->assertNull($ok->fielditem);
        $this->assertSame(0, $DB->count_records(revision_store::TABLE));

        $this->providerstate->rejectinvalid = true;
        $this->expectException(content_exception::class);
        (new content_writer(content_writer::new_batchid(), true))->write_or_throw(
            $this->req(['text' => 'INVALID']),
            (int) $this->course->id,
        );
    }

    /**
     * Language codes longer than 30 bytes are rejected before locking or DB writes.
     */
    public function test_lang_over_30_chars_rejected(): void {
        $res = (new content_writer(content_writer::new_batchid(), false))->write($this->req([
            'mode' => 'lang',
            'lang' => str_repeat('a', 31),
            'text' => 'hi',
        ]));
        $this->assertSame('refused', $res->status);
        $this->assertSame('invalidrequest', $res->code);
    }

    /**
     * When requireread is true, missing moodle/course:contentread refuses the write before lock or DB mutation.
     */
    public function test_requireread_rejects_before_db_mutation(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $this->course->id, 'editingteacher');
        $role = $DB->get_record('role', ['shortname' => 'editingteacher'], '*', MUST_EXIST);
        $syscontextid = \context_system::instance()->id;
        assign_capability('moodle/course:contentwrite', CAP_ALLOW, $role->id, $syscontextid, true);
        assign_capability('moodle/course:contentread', CAP_PROHIBIT, $role->id, $syscontextid, true);

        $this->setUser($user);
        $res = (new content_writer(content_writer::new_batchid(), false))->write(
            $this->req(),
            (int) $this->course->id,
            null,
            true,
        );
        $this->assertSame('refused', $res->status);
        $this->assertSame('nocapability', $res->code);
        $this->assertSame(0, $DB->count_records(revision_store::TABLE));
        $this->assertSame('old text', $this->providerstate->items[1]['text']);

        $this->expectException(content_exception::class);
        (new content_writer(content_writer::new_batchid(), false))->write_or_throw(
            $this->req(),
            (int) $this->course->id,
            null,
            true,
        );
    }

    /**
     * A failed write invalidates the course caches that were rebuilt inside the rolled-back transaction.
     */
    public function test_rollback_invalidates_course_caches(): void {
        global $DB;

        $before = (int) $DB->get_field('course', 'cacherev', ['id' => $this->course->id]);
        $this->providerstate->rebuildcache = true;
        $this->providerstate->throwonwrite = true;

        $res = (new content_writer(content_writer::new_batchid(), false))->write($this->req());
        $this->assertDebuggingCalled();
        $this->assertSame('error', $res->status);
        $this->assertSame('old text', $this->providerstate->items[1]['text']);
        $this->assertGreaterThan($before, (int) $DB->get_field('course', 'cacherev', ['id' => $this->course->id]));
    }

    /**
     * A forced overwrite skips the hash comparison under the lock; without it a stale hash conflicts.
     */
    public function test_overwrite_skips_hash_comparison(): void {
        $stale = $this->req(['expectedhash' => str_repeat('0', 64)]);
        $conflict = (new content_writer(content_writer::new_batchid(), false))->write($stale);
        $this->assertSame('conflict', $conflict->status);

        $forced = (new content_writer(content_writer::new_batchid(), false))->write($this->req([
            'expectedhash' => str_repeat('0', 64),
            'overwrite' => true,
        ]));
        $this->assertSame('ok', $forced->status);
        $this->assertSame('new text', $this->providerstate->items[1]['text']);
    }
}
