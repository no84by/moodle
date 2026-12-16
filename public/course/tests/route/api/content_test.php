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

namespace core_course\route\api;

use core\router\apidocs;
use core\router\util;
use core\tests\router\route_testcase;
use core_course\local\content\content_hash;
use core_course\local\content\content_search;
use core_course\local\content\content_writer;
use core_course\local\content\course_provider;
use core_course\local\content\dialect_registry;
use core_course\local\content\provider_registry;
use core_course\local\content\revision_store;
use core_course\local\content\section_provider;
use core_course\local\content\span_multilang_dialect;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for the Core Course Content REST v2 API routes and OpenAPI schemas.
 *
 * @package    core_course
 * @category   test
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(content::class)]
final class content_test extends route_testcase {
    /** @var \stdClass Primary course under test. */
    private \stdClass $course;

    /** @var \stdClass Secondary course used for cross-course IDOR checks. */
    private \stdClass $othercourse;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();

        provider_registry::reset();
        provider_registry::register(new course_provider());
        provider_registry::register(new section_provider());
        dialect_registry::reset();
        dialect_registry::register(new span_multilang_dialect());

        unset_config('coursecontentapiwritablecourses', 'core_course');
        set_config('contentapirequireexpectedhash', 1, 'core_course');
        set_config('contentapimaxbatch', 50, 'core_course');
        set_config('contentapimaxtextbytes', 1048576, 'core_course');

        $this->course = $this->getDataGenerator()->create_course([
            'fullname' => 'Course Alpha',
            'shortname' => 'CALPHA',
            'summary' => '<span lang="en" class="multilang">English summary</span>'
                . '<span lang="de" class="multilang">Deutsche Zusammenfassung</span>',
            'summaryformat' => FORMAT_HTML,
        ]);
        $this->othercourse = $this->getDataGenerator()->create_course([
            'fullname' => 'Course Beta',
            'shortname' => 'CBETA',
            'summary' => 'Secret other course summary',
            'summaryformat' => FORMAT_HTML,
        ]);

        $this->add_class_routes_to_route_loader(content::class);
    }

    protected function tearDown(): void {
        provider_registry::reset();
        dialect_registry::reset();
        parent::tearDown();
    }

    /**
     * Read the primary course from the database (get_course() may return the stale global $COURSE).
     *
     * @return \stdClass
     */
    private function fresh_course(): \stdClass {
        global $DB;
        return $DB->get_record('course', ['id' => $this->course->id], '*', MUST_EXIST);
    }

    /**
     * Every Content API route enforces its exact required OAuth2/PAT scope sets.
     *
     * @param string $method Route method name.
     * @param string[][] $expectedscopesets Expected scope sets.
     */
    #[DataProvider('required_scopes_provider')]
    public function test_required_scopes(string $method, array $expectedscopesets): void {
        $this->assert_route_required_scopes($expectedscopesets, [content::class, $method]);
    }

    /**
     * Data provider mapping route methods to required scope sets.
     *
     * @return array
     */
    public static function required_scopes_provider(): array {
        $read = 'core_course:course:content:read';
        $write = 'core_course:course:content:write';
        $delete = 'core_course:course:content:delete';

        return [
            'get_map' => ['get_map', [[$read]]],
            'get_field' => ['get_field', [[$read]]],
            'get_fields_batch' => ['get_fields_batch', [[$read]]],
            'update_field' => ['update_field', [[$read, $write]]],
            'apply_edits' => ['apply_edits', [[$read, $write]]],
            'search' => ['search', [[$read]]],
            'list_revisions' => ['list_revisions', [[$read]]],
            'get_revision' => ['get_revision', [[$read]]],
            'undo_batch' => ['undo_batch', [[$read, $write]]],
            'rollback_revision' => ['rollback_revision', [[$read, $write]]],
            'purge_revisions' => ['purge_revisions', [[$delete]]],
            'inspect_dialect' => ['inspect_dialect', [[$read]]],
        ];
    }

    /**
     * Write routes require BOTH read and write scopes (write alone is insufficient).
     */
    public function test_write_routes_require_read_and_write_scopes(): void {
        $this->assert_route_not_authorized_with_scopes(
            ['core_course:course:content:write'],
            [content::class, 'update_field'],
        );
        $this->assert_route_not_authorized_with_scopes(
            ['core_course:course:content:read'],
            [content::class, 'apply_edits'],
        );
        $this->assert_route_authorized_with_scopes(
            ['core_course:course:content:read', 'core_course:course:content:write'],
            [content::class, 'update_field'],
        );
        $this->assert_route_not_authorized_with_scopes(
            ['core_course:course:content:write'],
            [content::class, 'purge_revisions'],
        );
    }

    /**
     * Unauthenticated callers and non-enrolled users without course login access are rejected.
     */
    public function test_require_login_enforced(): void {
        $this->setUser();
        $res = $this->process_api_request('GET', "/{$this->course->id}/content/map");
        $this->assertNotSame(200, $res->getStatusCode());

        $inspect = $this->process_api_request(
            'POST',
            '/content/dialects/multilang/inspect',
            body: Utils::streamFor(json_encode(['text' => 'hello'])),
        );
        $this->assertNotSame(200, $inspect->getStatusCode());

        // An authenticated user who is not enrolled in the course cannot pass course login.
        $outsider = $this->getDataGenerator()->create_user();
        $this->setUser($outsider);
        $outsiderres = $this->process_api_request('GET', "/{$this->course->id}/content/map");
        $this->assert_access_denied_response($outsiderres);
    }

    /**
     * Course map and single-field GET return canonical content and honour ETag / If-None-Match.
     */
    public function test_get_map_and_field_etag_conditional_request(): void {
        $mapres = $this->process_api_request('GET', "/{$this->course->id}/content/map");
        $this->assert_valid_response($mapres);
        $map = $this->decode_response($mapres, true);
        $this->assertSame((int) $this->course->id, $map['courseid']);
        $this->assertNotEmpty($map['fields']);
        $this->assertNotEmpty($map['sections']);

        $fieldpath = "/{$this->course->id}/content/fields/core_course/course/{$this->course->id}/summary";
        $res = $this->process_api_request('GET', $fieldpath);
        $this->assert_valid_response($res);
        $etag = $res->getHeaderLine('ETag');
        $this->assertNotEmpty($etag);

        $field = $this->decode_response($res, true);
        $this->assertSame('core_course', $field['component']);
        $this->assertSame('course', $field['itemtype']);
        $this->assertSame((int) $this->course->id, $field['itemid']);
        $this->assertSame('summary', $field['field']);
        $this->assertSame(['de', 'en'], $field['languages']);
        $this->assertCount(2, $field['blocks']);
        $this->assertNotEmpty($field['hash']);

        // Conditional GET with matching If-None-Match yields 304 Not Modified.
        $notmod = $this->process_api_request(
            'GET',
            $fieldpath,
            headers: ['If-None-Match' => $etag],
        );
        $this->assert_valid_response($notmod, 304);
    }

    /**
     * Batch field read respects maxbatch and masks missing, cross-course, and unauthorized items uniformly.
     */
    public function test_batch_field_read_uniform_error_masking(): void {
        $res = $this->process_api_request(
            'POST',
            "/{$this->course->id}/content/fields/batch",
            body: Utils::streamFor(json_encode([
                'items' => [
                    [
                        'component' => 'core_course',
                        'itemtype' => 'course',
                        'itemid' => (int) $this->course->id,
                        'field' => 'summary',
                    ],
                    [
                        'component' => 'core_course',
                        'itemtype' => 'course',
                        'itemid' => (int) $this->othercourse->id,
                        'field' => 'summary',
                    ],
                    [
                        'component' => 'core_course',
                        'itemtype' => 'course',
                        'itemid' => 9999999,
                        'field' => 'summary',
                    ],
                ],
            ])),
        );
        $this->assert_valid_response($res);
        $payload = $this->decode_response($res, true);
        $this->assertCount(3, $payload['results']);
        $this->assertTrue($payload['results'][0]['ok']);
        $this->assertSame('summary', $payload['results'][0]['item']['field']);

        // Cross-course and missing item failures must be indistinguishable.
        $this->assertFalse($payload['results'][1]['ok']);
        $this->assertFalse($payload['results'][2]['ok']);
        $this->assertSame('itemnotfound', $payload['results'][1]['code']);
        $this->assertSame($payload['results'][2]['code'], $payload['results'][1]['code']);
        $this->assertSame($payload['results'][2]['error'], $payload['results'][1]['error']);

        // Exceeding maxbatch returns 400 Bad Request.
        set_config('contentapimaxbatch', 1, 'core_course');
        $courseid = (int) $this->course->id;
        $toomany = $this->process_api_request(
            'POST',
            "/{$this->course->id}/content/fields/batch",
            body: Utils::streamFor(json_encode([
                'items' => [
                    ['component' => 'core_course', 'itemtype' => 'course', 'itemid' => $courseid, 'field' => 'summary'],
                    ['component' => 'core_course', 'itemtype' => 'course', 'itemid' => $courseid, 'field' => 'fullname'],
                ],
            ])),
        );
        $this->assert_invalid_parameter_response($toomany);
    }

    /**
     * PATCH validates If-Match (412) and expectedHash (409) inside the lock and emits a matching post-write ETag.
     */
    public function test_patch_concurrency_and_etag_continuity(): void {
        $fieldpath = "/{$this->course->id}/content/fields/core_course/course/{$this->course->id}/summary";
        $get1 = $this->process_api_request('GET', $fieldpath);
        $this->assert_valid_response($get1);
        $etag1 = $get1->getHeaderLine('ETag');
        $body1 = $this->decode_response($get1, true);

        // Stale If-Match returns HTTP 412 Precondition Failed.
        $staleifmatch = $this->process_api_request(
            'PATCH',
            $fieldpath,
            headers: ['If-Match' => '"0000000000000000000000000000000000000000"'],
            body: Utils::streamFor(json_encode([
                'text' => 'Updated via stale If-Match',
                'reason' => 'test stale etag',
            ])),
        );
        $this->assert_exception_response($staleifmatch, 412);

        // Stale expectedHash returns HTTP 409 Conflict.
        $stalehash = $this->process_api_request(
            'PATCH',
            $fieldpath,
            body: Utils::streamFor(json_encode([
                'text' => 'Updated via stale hash',
                'expectedHash' => str_repeat('0', 64),
                'reason' => 'test stale hash',
            ])),
        );
        $this->assert_exception_response($stalehash, 409);

        // Dry run validates without mutating stored content and matches field_update_result schema.
        $dryrun = $this->process_api_request(
            'PATCH',
            $fieldpath,
            headers: ['If-Match' => $etag1],
            body: Utils::streamFor(json_encode([
                'text' => 'Dry run text',
                'dryRun' => true,
                'reason' => 'dry run test',
            ])),
        );
        $this->assert_valid_response($dryrun);
        $drypayload = $this->decode_response($dryrun, true);
        $this->assertTrue($drypayload['dryRun']);
        $this->assertSame('ok', $drypayload['status']);
        $this->assertNotEmpty($drypayload['batchId']);
        $this->assertNull($drypayload['revisionId']);
        $this->assertNull($drypayload['newHash']);
        $this->assertNull($drypayload['etag']);
        $this->assertNull($drypayload['item']);
        $this->assertSame('Dry run text', $drypayload['newText']);
        $this->assertSame($body1['text'], $this->fresh_course()->summary);

        // Invalid provider values on PATCH (for example empty course fullname or oversized name) return 400.
        $fullnamepath = "/{$this->course->id}/content/fields/core_course/course/{$this->course->id}/fullname";
        $fullnamedata = $this->decode_response($this->process_api_request('GET', $fullnamepath), true);
        $invalidname = $this->process_api_request(
            'PATCH',
            $fullnamepath,
            body: Utils::streamFor(json_encode([
                'text' => '   ',
                'dryRun' => true,
                'expectedHash' => $fullnamedata['hash'],
                'reason' => 'invalid empty fullname dry run',
            ])),
        );
        $this->assert_invalid_parameter_response($invalidname);

        // Real PATCH with valid If-Match updates content (ignoring If-None-Match) and emits post-write ETag.
        $patchres = $this->process_api_request(
            'PATCH',
            $fieldpath,
            headers: ['If-Match' => $etag1, 'If-None-Match' => '*'],
            body: Utils::streamFor(json_encode([
                'text' => 'New course summary',
                'reason' => 'update via PATCH',
            ])),
        );
        $this->assert_valid_response($patchres);
        $patchetag = $patchres->getHeaderLine('ETag');
        $this->assertNotEmpty($patchetag);
        $this->assertNotSame($etag1, $patchetag);

        $patchpayload = $this->decode_response($patchres, true);
        $this->assertFalse($patchpayload['dryRun']);
        $this->assertSame('ok', $patchpayload['status']);
        $this->assertNotEmpty($patchpayload['batchId']);
        $this->assertNotNull($patchpayload['revisionId']);
        $this->assertSame($patchetag, $patchpayload['etag']);
        $this->assertSame('New course summary', $patchpayload['newText']);
        $this->assertSame(content_hash::field('New course summary', FORMAT_HTML), $patchpayload['newHash']);
        $this->assertSame('New course summary', $patchpayload['item']['text']);
        $this->assertSame($patchpayload['newHash'], $patchpayload['item']['hash']);

        // Subsequent GET matches PATCH's ETag identically and honours If-None-Match.
        $get2 = $this->process_api_request('GET', $fieldpath);
        $this->assert_valid_response($get2);
        $this->assertSame($patchetag, $get2->getHeaderLine('ETag'));
        $this->assertSame($patchpayload['item'], $this->decode_response($get2, true));

        $notmod = $this->process_api_request('GET', $fieldpath, headers: ['If-None-Match' => $patchetag]);
        $this->assert_valid_response($notmod, 304);
    }

    /**
     * PATCH refuses users who hold write capabilities without moodle/course:contentread before modifying storage.
     */
    public function test_patch_requires_contentread_capability_before_writing(): void {
        global $DB;

        $fieldpath = "/{$this->course->id}/content/fields/core_course/course/{$this->course->id}/summary";
        $initial = $this->fresh_course()->summary;
        $initialhash = content_hash::field($initial, FORMAT_HTML);

        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        $this->getDataGenerator()->enrol_user($user->id, $this->course->id, $roleid);
        $coursecontext = \core\context\course::instance($this->course->id);

        assign_capability('moodle/course:contentwrite', CAP_ALLOW, $roleid, $coursecontext->id, true);
        assign_capability('moodle/course:update', CAP_ALLOW, $roleid, $coursecontext->id, true);
        assign_capability('moodle/course:changesummary', CAP_ALLOW, $roleid, $coursecontext->id, true);
        assign_capability('moodle/course:contentread', CAP_PROHIBIT, $roleid, $coursecontext->id, true);

        $this->setUser($user);
        $res = $this->process_api_request(
            'PATCH',
            $fieldpath,
            body: Utils::streamFor(json_encode([
                'text' => 'Unauthorized write without read',
                'expectedHash' => $initialhash,
                'reason' => 'write without read cap',
            ])),
        );
        $this->assert_access_denied_response($res);
        $this->assertSame($initial, $this->fresh_course()->summary);
        $this->assertSame(0, $DB->count_records(revision_store::TABLE));
    }

    /**
     * Cross-course IDOR attempts on reads, writes, revisions, undo, rollback, and purge are rejected.
     */
    public function test_cross_course_idor_rejected(): void {
        global $DB;

        // Create a revision owned by othercourse.
        $otherbatch = content_writer::new_batchid();
        $otherwriter = new content_writer($otherbatch, false);
        $req = new \core_course\local\content\write_request();
        $req->component = 'core_course';
        $req->itemtype = 'course';
        $req->itemid = (int) $this->othercourse->id;
        $req->field = 'summary';
        $req->text = 'Other course updated';
        $req->expectedhash = content_hash::field('Secret other course summary', FORMAT_HTML);
        $req->reason = 'other course edit';
        $otherres = $otherwriter->write_or_throw($req, (int) $this->othercourse->id);

        // Course-scoped GET/PATCH on othercourse's item -> 404.
        $this->assert_not_found_response(
            $this->process_api_request(
                'GET',
                "/{$this->course->id}/content/fields/core_course/course/{$this->othercourse->id}/summary",
            ),
        );
        $this->assert_not_found_response(
            $this->process_api_request(
                'PATCH',
                "/{$this->course->id}/content/fields/core_course/course/{$this->othercourse->id}/summary",
                body: Utils::streamFor(json_encode([
                    'text' => 'Hacked',
                    'expectedHash' => $otherres->newhash,
                    'reason' => 'idor attempt',
                ])),
            ),
        );

        // Course-scoped GET revision, undo batch, and rollback on othercourse's revision/batch -> 404.
        $this->assert_not_found_response(
            $this->process_api_request('GET', "/{$this->course->id}/content/revisions/{$otherres->revisionid}"),
        );
        $this->assert_not_found_response(
            $this->process_api_request(
                'POST',
                "/{$this->course->id}/content/batches/{$otherbatch}/undo",
                body: Utils::streamFor(json_encode(['reason' => 'idor undo'])),
            ),
        );
        $this->assert_not_found_response(
            $this->process_api_request(
                'POST',
                "/{$this->course->id}/content/revisions/{$otherres->revisionid}/rollback",
                body: Utils::streamFor(json_encode(['reason' => 'idor rollback'])),
            ),
        );

        // Course-scoped DELETE with othercourse's batchid deletes 0 rows because courseid is forced.
        $purgeres = $this->process_api_request(
            'DELETE',
            "/{$this->course->id}/content/revisions?batchid={$otherbatch}",
        );
        $this->assert_valid_response($purgeres);
        $this->assertSame(0, $this->decode_response($purgeres, true)['deleted']);
        $this->assertSame(1, $DB->count_records(revision_store::TABLE, ['id' => $otherres->revisionid]));
    }

    /**
     * Batch edits honour stopOnError, return correlated batchId, and undo_batch reverses applied writes.
     */
    public function test_batch_edits_stop_on_error_and_undo(): void {
        $summaryhash = content_hash::field($this->fresh_course()->summary, FORMAT_HTML);

        $editres = $this->process_api_request(
            'POST',
            "/{$this->course->id}/content/edits",
            body: Utils::streamFor(json_encode([
                'stopOnError' => true,
                'items' => [
                    [
                        'component' => 'core_course',
                        'itemtype' => 'course',
                        'itemid' => (int) $this->course->id,
                        'field' => 'summary',
                        'text' => 'Batch step 1',
                        'expectedHash' => $summaryhash,
                        'reason' => 'batch 1',
                    ],
                    [
                        'component' => 'core_course',
                        'itemtype' => 'course',
                        'itemid' => (int) $this->course->id,
                        'field' => 'fullname',
                        'text' => 'Bad hash step',
                        'expectedHash' => str_repeat('f', 64),
                        'reason' => 'batch 2',
                    ],
                    [
                        'component' => 'core_course',
                        'itemtype' => 'course',
                        'itemid' => (int) $this->course->id,
                        'field' => 'shortname',
                        'text' => 'SHOULD_NOT_WRITE',
                        'expectedHash' => content_hash::field('CALPHA', 0),
                        'reason' => 'batch 3',
                    ],
                ],
            ])),
        );
        $this->assert_valid_response($editres);
        $payload = $this->decode_response($editres, true);
        $batchid = $payload['batchId'];
        $this->assertNotEmpty($batchid);
        $this->assertCount(3, $payload['results']);
        $this->assertSame('ok', $payload['results'][0]['status']);
        $this->assertSame('conflict', $payload['results'][1]['status']);
        $this->assertSame('skipped', $payload['results'][2]['status']);
        $this->assertSame('Batch step 1', $this->fresh_course()->summary);
        $this->assertSame('CALPHA', $this->fresh_course()->shortname);

        // Undo the batch and verify item 1 is restored.
        $undores = $this->process_api_request(
            'POST',
            "/{$this->course->id}/content/batches/{$batchid}/undo",
            body: Utils::streamFor(json_encode(['reason' => 'revert batch'])),
        );
        $this->assert_valid_response($undores);
        $undopayload = $this->decode_response($undores, true);
        $this->assertSame($batchid, $undopayload['sourceBatchId']);
        $this->assertSame('ok', $undopayload['results'][0]['status']);
        $this->assertStringContainsString('English summary', $this->fresh_course()->summary);
    }

    /**
     * Search, revision list/detail, rollback, and purge work with pagination and filter enforcement.
     */
    public function test_search_revisions_rollback_and_purge(): void {
        // Search for 'English summary' with 1-based pagination.
        $searchres = $this->process_api_request(
            'GET',
            "/{$this->course->id}/content/search?needle=Course&page=1&pageSize=1",
        );
        $this->assert_valid_response($searchres);
        $searchpayload = $this->decode_response($searchres, true);
        $this->assertCount(1, $searchpayload['items']);
        $this->assertSame(1, $searchpayload['pagination']['page']);
        $this->assertSame(1, $searchpayload['pagination']['pageSize']);

        // Perform a PATCH so we have a revision to list, inspect, roll back, and purge.
        $fieldpath = "/{$this->course->id}/content/fields/core_course/course/{$this->course->id}/fullname";
        $cur = $this->decode_response($this->process_api_request('GET', $fieldpath), true);
        $this->assert_valid_response($this->process_api_request(
            'PATCH',
            $fieldpath,
            body: Utils::streamFor(json_encode([
                'text' => 'Course Alpha Renamed',
                'expectedHash' => $cur['hash'],
                'reason' => 'rename course',
            ])),
        ));

        // Revision list returns metadata only (no oldText/newText).
        $listres = $this->process_api_request('GET', "/{$this->course->id}/content/revisions?page=1&pageSize=10");
        $this->assert_valid_response($listres);
        $listpayload = $this->decode_response($listres, true);
        $this->assertCount(1, $listpayload['items']);
        $revmeta = $listpayload['items'][0];
        $this->assertArrayNotHasKey('oldText', $revmeta);
        $this->assertArrayNotHasKey('newText', $revmeta);

        // Single revision GET returns oldText/newText and ETag.
        $revid = $revmeta['id'];
        $revres = $this->process_api_request('GET', "/{$this->course->id}/content/revisions/{$revid}");
        $this->assert_valid_response($revres);
        $this->assertNotEmpty($revres->getHeaderLine('ETag'));
        $revdetail = $this->decode_response($revres, true);
        $this->assertSame('Course Alpha', $revdetail['oldText']);
        $this->assertSame('Course Alpha Renamed', $revdetail['newText']);

        // Rollback restores original fullname.
        $rbres = $this->process_api_request(
            'POST',
            "/{$this->course->id}/content/revisions/{$revid}/rollback",
            body: Utils::streamFor(json_encode(['reason' => 'undo rename'])),
        );
        $this->assert_valid_response($rbres);
        $rbpayload = $this->decode_response($rbres, true);
        $this->assertSame('ok', $rbpayload['status']);
        $this->assertSame('Course Alpha', $this->fresh_course()->fullname);

        // DELETE without any filter parameter is refused with 400.
        $emptydelete = $this->process_api_request('DELETE', "/{$this->course->id}/content/revisions");
        $this->assert_invalid_parameter_response($emptydelete);

        // DELETE with component filter deletes revisions only in this course.
        $purge = $this->process_api_request(
            'DELETE',
            "/{$this->course->id}/content/revisions?component=core_course",
        );
        $this->assert_valid_response($purge);
        $this->assertSame(2, $this->decode_response($purge, true)['deleted']);
    }

    /**
     * Dialect inspection returns parsed structure without any concurrency hashes.
     */
    public function test_inspect_dialect_emits_no_hashes(): void {
        $res = $this->process_api_request(
            'POST',
            '/content/dialects/multilang/inspect',
            body: Utils::streamFor(json_encode([
                'text' => '<span lang="en" class="multilang">Hello</span><span lang="fr" class="multilang">Bonjour</span>',
                'courseId' => (int) $this->course->id,
                'component' => 'core_course',
                'itemType' => 'course',
                'itemId' => (int) $this->course->id,
            ])),
        );
        $this->assert_valid_response($res);
        $payload = $this->decode_response($res, true);
        $this->assertSame(['en', 'fr'], $payload['languages']);
        $this->assertFalse($payload['shared']);
        $this->assertCount(2, $payload['blocks']);
        foreach ($payload['blocks'] as $block) {
            $this->assertArrayNotHasKey('hash', $block);
        }
        $this->assertEmpty($payload['problems']);

        // Omitting courseId when component/itemType/itemId are supplied returns 400 Bad Request.
        $missingcourse = $this->process_api_request(
            'POST',
            '/content/dialects/multilang/inspect',
            body: Utils::streamFor(json_encode([
                'text' => '<span lang="en" class="multilang">Hello</span>',
                'component' => 'core_course',
                'itemType' => 'course',
                'itemId' => (int) $this->othercourse->id,
            ])),
        );
        $this->assert_invalid_parameter_response($missingcourse);

        // Cross-course item with mismatched courseId returns uniform 404 Not Found.
        $crosscourse = $this->process_api_request(
            'POST',
            '/content/dialects/multilang/inspect',
            body: Utils::streamFor(json_encode([
                'text' => '<span lang="en" class="multilang">Hello</span>',
                'courseId' => (int) $this->course->id,
                'component' => 'core_course',
                'itemType' => 'course',
                'itemId' => (int) $this->othercourse->id,
            ])),
        );
        $this->assert_not_found_response($crosscourse);

        // Enforcing read capability on named courseId returns 403, while unauthorized itemId returns uniform 404.
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $denied = $this->process_api_request(
            'POST',
            '/content/dialects/multilang/inspect',
            body: Utils::streamFor(json_encode([
                'text' => '<span lang="en" class="multilang">Hello</span>',
                'courseId' => (int) $this->course->id,
            ])),
        );
        $this->assert_access_denied_response($denied);

        $unauthorizeditem = $this->process_api_request(
            'POST',
            '/content/dialects/multilang/inspect',
            body: Utils::streamFor(json_encode([
                'text' => '<span lang="en" class="multilang">Hello</span>',
                'courseId' => (int) $this->course->id,
                'component' => 'core_course',
                'itemType' => 'course',
                'itemId' => (int) $this->course->id,
            ])),
        );
        $this->assert_not_found_response($unauthorizeditem);
    }

    /**
     * A search capped at content_search::MAXTOTAL reports a null totalItems and still pages through the collected hits.
     */
    public function test_search_truncated_total_is_null(): void {
        global $DB;

        $DB->set_field('course', 'summary', str_repeat('zeta ', content_search::MAXTOTAL + 1), [
            'id' => $this->course->id,
        ]);

        $res = $this->process_api_request('GET', "/{$this->course->id}/content/search?needle=zeta&page=1&pageSize=10");
        $this->assert_valid_response($res);
        $payload = $this->decode_response($res, true);
        $this->assertCount(10, $payload['items']);
        $this->assertNull($payload['pagination']['totalItems']);
        $this->assertTrue($payload['pagination']['hasMore']);

        $DB->set_field('course', 'summary', 'zeta once', ['id' => $this->course->id]);
        $exact = $this->decode_response(
            $this->process_api_request('GET', "/{$this->course->id}/content/search?needle=zeta&page=1&pageSize=10"),
            true,
        );
        $this->assertSame(1, $exact['pagination']['totalItems']);
        $this->assertFalse($exact['pagination']['hasMore']);
    }

    /**
     * OpenAPI specification generation succeeds for all 12 routes with unique operationIds and array schemas.
     */
    public function test_openapi_specification_generation(): void {
        // The published document links the OAuth2 endpoints by route name.
        $this->add_class_routes_to_route_loader(
            \core\route\oauth2::class,
            \core\router\route_loader_interface::ROUTE_GROUP_OAUTH2,
        );
        $result = (new apidocs())->openapi_docs(new Response());
        $schema = json_decode((string) $result->getBody());
        $expectedpaths = [
            '/course/{course}/content/map' => ['get'],
            '/course/{course}/content/fields/{component}/{itemtype}/{itemid}/{field}' => ['get', 'patch'],
            '/course/{course}/content/fields/batch' => ['post'],
            '/course/{course}/content/edits' => ['post'],
            '/course/{course}/content/search' => ['get'],
            '/course/{course}/content/revisions' => ['get', 'delete'],
            '/course/{course}/content/revisions/{revisionid}' => ['get'],
            '/course/{course}/content/batches/{batchid}/undo' => ['post'],
            '/course/{course}/content/revisions/{revisionid}/rollback' => ['post'],
            '/course/content/dialects/{dialect}/inspect' => ['post'],
        ];

        $operationids = [];
        foreach ($expectedpaths as $path => $methods) {
            $this->assertObjectHasProperty($path, $schema->paths);
            foreach ($methods as $httpmethod) {
                $this->assertObjectHasProperty($httpmethod, $schema->paths->$path);
                $op = $schema->paths->$path->$httpmethod;
                $this->assertNotEmpty($op->operationId);
                $this->assertArrayNotHasKey($op->operationId, $operationids);
                $operationids[$op->operationId] = true;
            }
        }
        $this->assertCount(12, $operationids);

        // Verify array_of_items produces OpenAPI 'array' (not 'object') on field_item schemas.
        $fielditemref = util::normalise_component_path('core_course');
        $this->assertSame('course', $fielditemref);
        $fieldschema = $schema->components->schemas->{'core_course--route--schema--field_item'};
        $this->assertSame('array', $fieldschema->properties->blocks->type);
        $this->assertSame('array', $fieldschema->properties->languages->type);
        $this->assertSame('array', $fieldschema->properties->problems->type);
        $this->assertSame('array', $fieldschema->properties->files->type);

        $updateschema = $schema->components->schemas->{'core_course--route--schema--field_update_result'};
        $this->assertObjectHasProperty('dryRun', $updateschema->properties);
        $this->assertObjectHasProperty('batchId', $updateschema->properties);

        // A dry run returns null for the revision, hash, ETag and committed item.
        $this->assertSame(['integer', 'null'], $updateschema->properties->revisionId->type);
        $this->assertSame(['string', 'null'], $updateschema->properties->newHash->type);
        $this->assertSame(['string', 'null'], $updateschema->properties->etag->type);
        $this->assertCount(2, $updateschema->properties->item->oneOf);
        $this->assertSame('null', $updateschema->properties->item->oneOf[1]->type);
    }

    /**
     * Create a user enrolled in the primary course with content write and undo but prohibited content read.
     *
     * @return \stdClass
     */
    private function writer_without_read(): \stdClass {
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        $this->getDataGenerator()->enrol_user($user->id, $this->course->id, $roleid);
        $context = \core\context\course::instance($this->course->id);
        $caps = ['moodle/course:contentwrite', 'moodle/course:contentundo', 'moodle/course:update', 'moodle/course:changesummary'];
        foreach ($caps as $cap) {
            assign_capability($cap, CAP_ALLOW, $roleid, $context->id, true);
        }
        assign_capability('moodle/course:contentread', CAP_PROHIBIT, $roleid, $context->id, true);
        return $user;
    }

    /**
     * Batch edits, undo and rollback return field text, so they refuse users without moodle/course:contentread.
     */
    public function test_edits_undo_and_rollback_require_contentread(): void {
        global $DB;

        $initial = $this->fresh_course()->summary;
        $summaryhash = content_hash::field($initial, FORMAT_HTML);
        $edit = [
            'component' => 'core_course',
            'itemtype' => 'course',
            'itemid' => (int) $this->course->id,
            'field' => 'summary',
            'text' => 'Changed by admin',
            'expectedHash' => $summaryhash,
            'reason' => 'admin edit',
        ];
        $adminedit = $this->decode_response($this->process_api_request(
            'POST',
            "/{$this->course->id}/content/edits",
            body: Utils::streamFor(json_encode(['items' => [$edit]])),
        ), true);
        $revisionid = (int) $DB->get_field(revision_store::TABLE, 'id', ['batchid' => $adminedit['batchId']]);

        $this->setUser($this->writer_without_read());
        $edit['text'] = 'Changed without read';
        $edit['expectedHash'] = content_hash::field('Changed by admin', FORMAT_HTML);
        $res = $this->process_api_request(
            'POST',
            "/{$this->course->id}/content/edits",
            body: Utils::streamFor(json_encode(['items' => [$edit]])),
        );
        $this->assert_valid_response($res);
        $payload = $this->decode_response($res, true);
        $this->assertSame('refused', $payload['results'][0]['status']);
        $this->assertSame('nocapability', $payload['results'][0]['code']);
        $this->assertArrayNotHasKey('newText', array_filter($payload['results'][0], fn($v) => $v !== null));
        $this->assertSame('Changed by admin', $this->fresh_course()->summary);

        $undo = $this->process_api_request(
            'POST',
            "/{$this->course->id}/content/batches/{$adminedit['batchId']}/undo",
            body: Utils::streamFor(json_encode(['reason' => 'undo'])),
        );
        $this->assert_access_denied_response($undo);
        $rollback = $this->process_api_request(
            'POST',
            "/{$this->course->id}/content/revisions/{$revisionid}/rollback",
            body: Utils::streamFor(json_encode(['reason' => 'rollback'])),
        );
        $this->assert_access_denied_response($rollback);
        $this->assertSame('Changed by admin', $this->fresh_course()->summary);
    }

    /**
     * The site course has no content API surface, and batch reads mask it like a missing item.
     */
    public function test_site_course_not_found(): void {
        $this->assert_not_found_response($this->process_api_request('GET', '/' . SITEID . '/content/map'));
        $this->assert_not_found_response($this->process_api_request('GET', '/' . SITEID . '/content/search?needle=a'));

        $res = $this->process_api_request(
            'POST',
            "/{$this->course->id}/content/fields/batch",
            body: Utils::streamFor(json_encode([
                'items' => [['component' => 'core_course', 'itemtype' => 'course', 'itemid' => SITEID, 'field' => 'summary']],
            ])),
        );
        $this->assert_valid_response($res);
        $payload = $this->decode_response($res, true);
        $this->assertFalse($payload['results'][0]['ok']);
        $this->assertSame('itemnotfound', $payload['results'][0]['code']);
    }

    /**
     * PATCH reports post-commit warnings like the batch endpoints.
     */
    public function test_patch_reports_warnings(): void {
        $fieldpath = "/{$this->course->id}/content/fields/core_course/course/{$this->course->id}/fullname";
        $cur = $this->decode_response($this->process_api_request('GET', $fieldpath), true);
        $res = $this->process_api_request(
            'PATCH',
            $fieldpath,
            body: Utils::streamFor(json_encode([
                'text' => 'Course Alpha Prime',
                'expectedHash' => $cur['hash'],
                'reason' => 'rename',
            ])),
        );
        $this->assert_valid_response($res);
        $this->assertSame([], $this->decode_response($res, true)['warnings']);
    }

    /**
     * Revisions of hidden or access-restricted activities are not listed or returned to users who cannot see them.
     */
    public function test_revisions_of_invisible_modules_not_exposed(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        provider_registry::register(new \mod_page\local\content_provider());
        $open = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'name' => 'Open']);
        $hidden = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'name' => 'Hidden']);
        $restricted = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'name' => 'Restricted',
            'availability' => json_encode([
                'op' => '&',
                'c' => [['type' => 'date', 'd' => '>=', 't' => time() + DAYSECS]],
                'showc' => [true],
            ]),
        ]);
        set_coursemodule_visible($hidden->cmid, 0);

        $revisionids = [];
        foreach ([$open, $hidden, $restricted] as $page) {
            $fieldpath = "/{$this->course->id}/content/fields/mod_page/cm/{$page->cmid}/name";
            $cur = $this->decode_response($this->process_api_request('GET', $fieldpath), true);
            $patch = $this->decode_response($this->process_api_request(
                'PATCH',
                $fieldpath,
                body: Utils::streamFor(json_encode([
                    'text' => $page->name . ' renamed',
                    'expectedHash' => $cur['hash'],
                    'reason' => 'rename',
                ])),
            ), true);
            $revisionids[$page->name] = (int) $patch['revisionId'];
        }

        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        $this->getDataGenerator()->enrol_user($user->id, $this->course->id, $roleid);
        $context = \core\context\course::instance($this->course->id);
        foreach (['moodle/course:contentread', 'moodle/course:contentviewrevisions'] as $cap) {
            assign_capability($cap, CAP_ALLOW, $roleid, $context->id, true);
        }
        $this->setUser($user);

        $list = $this->decode_response(
            $this->process_api_request('GET', "/{$this->course->id}/content/revisions?page=1&pageSize=10"),
            true,
        );
        $this->assertSame([$revisionids['Open']], array_column($list['items'], 'id'));
        $this->assertSame(1, $list['pagination']['totalItems']);

        $this->assert_valid_response(
            $this->process_api_request('GET', "/{$this->course->id}/content/revisions/{$revisionids['Open']}"),
        );
        foreach (['Hidden', 'Restricted'] as $name) {
            $this->assert_not_found_response(
                $this->process_api_request('GET', "/{$this->course->id}/content/revisions/{$revisionids[$name]}"),
            );
        }

        // A teacher who can see hidden and restricted activities still gets all of them.
        $this->setAdminUser();
        $all = $this->decode_response(
            $this->process_api_request('GET', "/{$this->course->id}/content/revisions?page=1&pageSize=10"),
            true,
        );
        $this->assertSame(3, $all['pagination']['totalItems']);
    }
}
