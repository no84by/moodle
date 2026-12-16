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

use core\exception\invalid_parameter_exception;
use core\exception\not_found_exception;
use core\exception\require_login_exception;
use core\param;
use core\router\conditional_request;
use core\router\pagination_request;
use core\router\parameters\path_course;
use core\router\require_login;
use core\router\response\access_denied_response;
use core\router\response\conflict_response;
use core\router\response\not_found_response;
use core\router\route;
use core\router\schema\collection;
use core\router\schema\etag;
use core\router\schema\objects\array_of_items;
use core\router\schema\objects\scalar_type;
use core\router\schema\objects\schema_object;
use core\router\schema\parameters\path_parameter;
use core\router\schema\parameters\query_parameter;
use core\router\schema\request_body;
use core\router\schema\response\collection_response;
use core\router\schema\response\content\payload_response_type;
use core\router\schema\response\payload_response;
use core\router\scope\scopeset;
use core_course\local\content\content_exception;
use core_course\local\content\content_reader;
use core_course\local\content\content_search;
use core_course\local\content\content_writer;
use core_course\local\content\dialect_registry;
use core_course\local\content\limits;
use core_course\local\content\revision_store;
use core_course\local\content\undo_service;
use core_course\local\content\write_request;
use core_course\local\content\write_result;
use core_course\route\responses\course_content_map_response;
use core_course\route\responses\dialect_inspect_response;
use core_course\route\responses\field_batch_response;
use core_course\route\responses\field_response;
use core_course\route\responses\field_update_response;
use core_course\route\responses\purge_revisions_response;
use core_course\route\responses\revision_collection_response;
use core_course\route\responses\revision_response;
use core_course\route\responses\search_collection_response;
use core_course\route\responses\write_batch_response;
use core_course\route\responses\write_result_response;
use core_course\route\schema\batch_edit_item;
use core_course\route\schema\field_selector_item;
use core_course\route\schema\field_update_request;
use core_course\route\scope\course\content\delete;
use core_course\route\scope\course\content\read;
use core_course\route\scope\course\content\write;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST v2 API routes for discovering, reading, searching, updating, undoing, and auditing course content.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[route(
    requirelogin: new require_login(autologinguest: false),
)]
class content {
    /**
     * Require login for the course (or the site when null) without redirecting.
     *
     * A refused course login (not enrolled, hidden course, maintenance) is reported as 403 Forbidden through
     * content_exception instead of surfacing require_login_exception as an internal server error.
     *
     * @param \stdClass|null $course Course record, or null for a site-level check.
     * @throws content_exception When the course is the site course (404) or the user cannot access it (403).
     */
    private static function require_access(?\stdClass $course): void {
        if ($course !== null && (int) $course->id === (int) SITEID) {
            throw new content_exception('itemnotfound');
        }
        try {
            require_login($course, false, null, false, true);
        } catch (require_login_exception) {
            throw new content_exception('nocapability');
        }
    }

    /**
     * Get the course structure and editable content field summaries.
     *
     * @param ResponseInterface $response HTTP response.
     * @param ServerRequestInterface $request HTTP request.
     * @param \stdClass $course Resolved course record.
     * @return payload_response
     */
    #[route(
        path: '/{course}/content/map',
        method: ['GET'],
        title: 'Get course content map',
        description: 'Discover editable course, section, and activity content fields with hashes and language summaries.',
        pathtypes: [
            new path_course(),
        ],
        queryparams: [
            new query_parameter(
                name: 'includeHidden',
                type: param::BOOL,
                default: true,
                description: 'Whether to include hidden sections and modules.',
            ),
            new query_parameter(
                name: 'dialect',
                type: param::ALPHANUMEXT,
                default: 'multilang',
                description: 'Multilingual dialect used to summarise languages.',
            ),
        ],
        responses: [
            new course_content_map_response(),
            new access_denied_response(),
        ],
    )]
    #[scopeset(
        new read(),
    )]
    public function get_map(
        ResponseInterface $response,
        ServerRequestInterface $request,
        \stdClass $course,
    ): payload_response {
        self::require_access($course);

        $params = $request->getQueryParams();
        $includehidden = (bool) ($params['includeHidden'] ?? true);
        $dialect = (string) ($params['dialect'] ?? 'multilang');

        $map = content_reader::course_map((int) $course->id, $includehidden, $dialect);

        return new payload_response($map, $request, $response);
    }

    /**
     * Read a single addressable content field with ETag conditional request support.
     *
     * @param ResponseInterface $response HTTP response.
     * @param ServerRequestInterface $request HTTP request.
     * @param \stdClass $course Resolved course record.
     * @param string $component Component frankenstyle name.
     * @param string $itemtype Item type within the component.
     * @param string $itemid Item identifier.
     * @param string $field Field name.
     * @return payload_response
     */
    #[route(
        path: '/{course}/content/fields/{component}/{itemtype}/{itemid}/{field}',
        method: ['GET'],
        title: 'Get a content field',
        description: 'Read one course content field with keyed concurrency hashes, multilingual blocks, and area files.',
        pathtypes: [
            new path_course(),
            new path_parameter(
                name: 'component',
                type: param::COMPONENT,
                description: 'Component frankenstyle name (for example core_course or mod_page).',
            ),
            new path_parameter(
                name: 'itemtype',
                type: param::ALPHANUMEXT,
                description: 'Item type within the component (for example course, section, or cm).',
            ),
            new path_parameter(
                name: 'itemid',
                type: param::INT,
                description: 'Item identifier.',
            ),
            new path_parameter(
                name: 'field',
                type: param::ALPHANUMEXT,
                description: 'Addressable field name.',
            ),
        ],
        queryparams: [
            new query_parameter(
                name: 'dialect',
                type: param::ALPHANUMEXT,
                default: 'multilang',
                description: 'Multilingual dialect used to parse language blocks.',
            ),
        ],
        responses: [
            new field_response(),
            new access_denied_response(),
        ],
    )]
    #[etag]
    #[scopeset(
        new read(),
    )]
    public function get_field(
        ResponseInterface $response,
        ServerRequestInterface $request,
        \stdClass $course,
        string $component,
        string $itemtype,
        string $itemid,
        string $field,
    ): payload_response {
        self::require_access($course);

        $dialect = (string) ($request->getQueryParams()['dialect'] ?? 'multilang');
        $item = content_reader::field(
            $component,
            $itemtype,
            (int) $itemid,
            $field,
            (int) $course->id,
            $dialect,
        );

        return conditional_request::respond($request, $response, $item);
    }

    /**
     * Read multiple content fields in one course-scoped batch request.
     *
     * @param ResponseInterface $response HTTP response.
     * @param ServerRequestInterface $request HTTP request.
     * @param \stdClass $course Resolved course record.
     * @return payload_response
     */
    #[route(
        path: '/{course}/content/fields/batch',
        method: ['POST'],
        title: 'Batch read content fields',
        description: 'Read multiple content fields within a course in a single request, bounded by the configured batch limit.',
        pathtypes: [
            new path_course(),
        ],
        requestbody: new request_body(
            required: true,
            description: 'List of content field selectors to read.',
            content: new payload_response_type(
                schema: new schema_object(
                    content: [
                        'items' => new array_of_items(
                            itemtype: new field_selector_item(),
                            description: 'Ordered list of field selectors.',
                        ),
                        'dialect' => new scalar_type(
                            param::ALPHANUMEXT,
                            description: "Multilingual dialect name (default 'multilang').",
                        ),
                    ],
                ),
            ),
        ),
        responses: [
            new field_batch_response(),
            new access_denied_response(),
        ],
    )]
    #[scopeset(
        new read(),
    )]
    public function get_fields_batch(
        ResponseInterface $response,
        ServerRequestInterface $request,
        \stdClass $course,
    ): payload_response {
        self::require_access($course);

        $coursecontext = \core\context\course::instance($course->id);
        if (!has_capability('moodle/course:contentread', $coursecontext)) {
            throw new content_exception('nocapability');
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $items = $body['items'] ?? null;
        if (!is_array($items) || $items === []) {
            throw new content_exception('invalidrequest', ['what' => 'items']);
        }
        limits::assert_batch(count($items));

        $dialect = isset($body['dialect']) && $body['dialect'] !== '' ? (string) $body['dialect'] : 'multilang';
        dialect_registry::get($dialect);

        $results = [];
        foreach ($items as $entry) {
            if (!is_array($entry)) {
                throw new content_exception('invalidrequest', ['what' => 'items']);
            }
            $component = (string) ($entry['component'] ?? '');
            $itemtype = (string) ($entry['itemtype'] ?? '');
            $itemid = (int) ($entry['itemid'] ?? 0);
            $field = (string) ($entry['field'] ?? '');

            if ($component === '' || $itemtype === '' || $itemid <= 0 || $field === '') {
                $results[] = [
                    'ok' => false,
                    'component' => $component,
                    'itemtype' => $itemtype,
                    'itemid' => $itemid,
                    'field' => $field,
                    'code' => 'itemnotfound',
                    'error' => get_string('contentapi_itemnotfound', 'core_course'),
                ];
                continue;
            }

            try {
                $item = content_reader::field(
                    $component,
                    $itemtype,
                    $itemid,
                    $field,
                    (int) $course->id,
                    $dialect,
                );
                $results[] = [
                    'ok' => true,
                    'component' => $component,
                    'itemtype' => $itemtype,
                    'itemid' => $itemid,
                    'field' => $field,
                    'item' => $item,
                ];
            } catch (content_exception $e) {
                if (in_array($e->contentcode, ['itemnotfound', 'nocapability', 'notwritablecourse'], true)) {
                    // Uniform error masking prevents probing cross-course or restricted items.
                    $results[] = [
                        'ok' => false,
                        'component' => $component,
                        'itemtype' => $itemtype,
                        'itemid' => $itemid,
                        'field' => $field,
                        'code' => 'itemnotfound',
                        'error' => get_string('contentapi_itemnotfound', 'core_course'),
                    ];
                } else {
                    $results[] = [
                        'ok' => false,
                        'component' => $component,
                        'itemtype' => $itemtype,
                        'itemid' => $itemid,
                        'field' => $field,
                        'code' => $e->contentcode,
                        'error' => $e->getMessage(),
                    ];
                }
            }
        }

        return new payload_response(['results' => $results], $request, $response);
    }

    /**
     * Update a single content field with lock-scoped ETag and expectedHash concurrency checks.
     *
     * @param ResponseInterface $response HTTP response.
     * @param ServerRequestInterface $request HTTP request.
     * @param \stdClass $course Resolved course record.
     * @param string $component Component frankenstyle name.
     * @param string $itemtype Item type within the component.
     * @param string $itemid Item identifier.
     * @param string $field Field name.
     * @return payload_response
     */
    #[route(
        path: '/{course}/content/fields/{component}/{itemtype}/{itemid}/{field}',
        method: ['PATCH'],
        title: 'Update a content field',
        description: 'Update a single content field or one multilingual block inside it, with optimistic concurrency checks.',
        pathtypes: [
            new path_course(),
            new path_parameter(
                name: 'component',
                type: param::COMPONENT,
                description: 'Component frankenstyle name.',
            ),
            new path_parameter(
                name: 'itemtype',
                type: param::ALPHANUMEXT,
                description: 'Item type within the component.',
            ),
            new path_parameter(
                name: 'itemid',
                type: param::INT,
                description: 'Item identifier.',
            ),
            new path_parameter(
                name: 'field',
                type: param::ALPHANUMEXT,
                description: 'Addressable field name.',
            ),
        ],
        requestbody: new request_body(
            required: true,
            description: 'Field update payload.',
            content: new payload_response_type(
                schema: new field_update_request(),
            ),
        ),
        responses: [
            new field_update_response(),
            new access_denied_response(),
            new conflict_response(),
        ],
    )]
    #[etag]
    #[scopeset(
        new read(),
        new write(),
    )]
    public function update_field(
        ResponseInterface $response,
        ServerRequestInterface $request,
        \stdClass $course,
        string $component,
        string $itemtype,
        string $itemid,
        string $field,
    ): payload_response {
        self::require_access($course);

        $body = (array) ($request->getParsedBody() ?? []);
        $req = $this->build_write_request($body, $component, $itemtype, (int) $itemid, $field);
        $dryrun = !empty($body['dryRun']);
        $ifmatch = $request->hasHeader('If-Match') ? $request->getHeaderLine('If-Match') : null;

        $batchid = content_writer::new_batchid();
        $writer = new content_writer($batchid, $dryrun);
        $result = $writer->write_or_throw($req, (int) $course->id, $ifmatch, true);

        if (!$dryrun && $result->etag !== null) {
            $response = $response->withHeader('ETag', $result->etag);
        }

        return new payload_response([
            'dryRun' => $dryrun,
            'status' => $result->status,
            'message' => $result->message,
            'batchId' => $batchid,
            'revisionId' => $dryrun ? null : $result->revisionid,
            'newHash' => $dryrun ? null : $result->newhash,
            'newText' => $result->newtext,
            'etag' => $dryrun ? null : $result->etag,
            'item' => $dryrun ? null : $result->fielditem,
            'warnings' => $result->warnings,
        ], $request, $response);
    }

    /**
     * Apply a batch of content edits under one correlated batch ID.
     *
     * @param ResponseInterface $response HTTP response.
     * @param ServerRequestInterface $request HTTP request.
     * @param \stdClass $course Resolved course record.
     * @return payload_response
     */
    #[route(
        path: '/{course}/content/edits',
        method: ['POST'],
        title: 'Batch edit content fields',
        description: 'Apply multiple field edits under a single batchId with optional dryRun and stopOnError semantics.',
        pathtypes: [
            new path_course(),
        ],
        requestbody: new request_body(
            required: true,
            description: 'Batch edit instructions.',
            content: new payload_response_type(
                schema: new schema_object(
                    content: [
                        'items' => new array_of_items(
                            itemtype: new batch_edit_item(),
                            description: 'Ordered list of field writes.',
                        ),
                        'dryRun' => new scalar_type(
                            param::BOOL,
                            description: 'Validate all writes without modifying storage.',
                        ),
                        'stopOnError' => new scalar_type(
                            param::BOOL,
                            description: 'Skip remaining items after the first failure (default true).',
                        ),
                    ],
                ),
            ),
        ),
        responses: [
            new write_batch_response(),
            new access_denied_response(),
        ],
    )]
    #[scopeset(
        new read(),
        new write(),
    )]
    public function apply_edits(
        ResponseInterface $response,
        ServerRequestInterface $request,
        \stdClass $course,
    ): payload_response {
        self::require_access($course);

        $body = (array) ($request->getParsedBody() ?? []);
        $items = $body['items'] ?? null;
        if (!is_array($items) || $items === []) {
            throw new content_exception('invalidrequest', ['what' => 'items']);
        }
        limits::assert_batch(count($items));

        $dryrun = !empty($body['dryRun']);
        $stoponerror = !array_key_exists('stopOnError', $body) || !empty($body['stopOnError']);

        $batchid = content_writer::new_batchid();
        $writer = new content_writer($batchid, $dryrun);

        $results = [];
        $failed = false;
        foreach ($items as $entry) {
            if (!is_array($entry)) {
                throw new content_exception('invalidrequest', ['what' => 'items']);
            }
            $component = (string) ($entry['component'] ?? '');
            $itemtype = (string) ($entry['itemtype'] ?? '');
            $itemid = (int) ($entry['itemid'] ?? 0);
            $field = (string) ($entry['field'] ?? '');

            if ($failed) {
                $skipped = new write_result();
                $skipped->status = 'skipped';
                $skipped->message = 'Not attempted because an earlier item in the batch failed.';
                $results[] = $this->format_write_result($skipped, $component, $itemtype, $itemid, $field);
                continue;
            }

            $req = $this->build_write_request($entry, $component, $itemtype, $itemid, $field);
            $res = $writer->write($req, (int) $course->id, null, true);
            $results[] = $this->format_write_result($res, $component, $itemtype, $itemid, $field);

            if ($stoponerror && !in_array($res->status, ['ok', 'skipped'], true)) {
                $failed = true;
            }
        }

        return new payload_response([
            'batchId' => $batchid,
            'results' => $results,
        ], $request, $response);
    }

    /**
     * Search editable course content fields within a course.
     *
     * @param ResponseInterface $response HTTP response.
     * @param ServerRequestInterface $request HTTP request.
     * @param \stdClass $course Resolved course record.
     * @return collection_response
     */
    #[route(
        path: '/{course}/content/search',
        method: ['GET'],
        title: 'Search course content',
        description: 'Search text across course, section, and module fields with optional regex and language filtering.',
        pathtypes: [
            new path_course(),
        ],
        queryparams: [
            new query_parameter(
                name: 'needle',
                type: param::RAW,
                description: 'Plain substring or PCRE regular expression body when regex=true.',
            ),
            new query_parameter(
                name: 'regex',
                type: param::BOOL,
                default: false,
                description: 'Treat needle as a PCRE regular expression body.',
            ),
            new query_parameter(
                name: 'prefilter',
                type: param::RAW,
                description: 'Required plain substring for SQL prefiltering when regex=true.',
            ),
            new query_parameter(
                name: 'lang',
                type: param::ALPHANUMEXT,
                description: 'Restrict search to blocks of this language under the selected dialect.',
            ),
            new query_parameter(
                name: 'dialect',
                type: param::ALPHANUMEXT,
                default: 'multilang',
                description: 'Multilingual dialect name used when lang is set.',
            ),
            new query_parameter(
                name: 'itemTypes',
                type: param::RAW,
                description: 'Comma-separated list of item types to search.',
            ),
        ],
        responses: [
            new search_collection_response(),
            new access_denied_response(),
        ],
    )]
    #[collection]
    #[scopeset(
        new read(),
    )]
    public function search(
        ResponseInterface $response,
        ServerRequestInterface $request,
        \stdClass $course,
    ): collection_response {
        self::require_access($course);

        $params = $request->getQueryParams();
        $pagination = pagination_request::from_request($request);

        $needle = (string) ($params['needle'] ?? '');
        $regex = !empty($params['regex']);
        $prefilter = isset($params['prefilter']) && $params['prefilter'] !== '' ? (string) $params['prefilter'] : null;
        $lang = isset($params['lang']) && $params['lang'] !== '' ? (string) $params['lang'] : null;
        $dialect = isset($params['dialect']) && $params['dialect'] !== '' ? (string) $params['dialect'] : 'multilang';

        $itemtypes = [];
        if (!empty($params['itemTypes'])) {
            $itemtypes = array_values(array_filter(array_map('trim', explode(',', (string) $params['itemTypes']))));
        }

        $res = content_search::run(
            courseid: (int) $course->id,
            needle: $needle,
            regex: $regex,
            prefilter: $prefilter,
            lang: $lang,
            itemtypes: $itemtypes,
            page: $pagination->page - 1,
            perpage: $pagination->pagesize,
            dialect: $dialect,
        );

        $total = (int) $res['total'];
        $hasmore = ($pagination->get_offset() + count($res['hits'])) < $total;

        return new collection_response(
            items: $res['hits'],
            // A capped search does not know the real number of matches.
            totalitems: $res['truncated'] ? null : $total,
            hasmore: $hasmore,
            request: $request,
            response: $response,
        );
    }

    /**
     * List content revision metadata scoped to a course.
     *
     * @param ResponseInterface $response HTTP response.
     * @param ServerRequestInterface $request HTTP request.
     * @param \stdClass $course Resolved course record.
     * @return collection_response
     */
    #[route(
        path: '/{course}/content/revisions',
        method: ['GET'],
        title: 'List content revisions',
        description: 'List content revision metadata within a course (without old or new text bodies).',
        pathtypes: [
            new path_course(),
        ],
        queryparams: [
            new query_parameter(
                name: 'component',
                type: param::COMPONENT,
                description: 'Filter by component frankenstyle name.',
            ),
            new query_parameter(
                name: 'itemtype',
                type: param::ALPHANUMEXT,
                description: 'Filter by item type.',
            ),
            new query_parameter(
                name: 'itemid',
                type: param::INT,
                description: 'Filter by item ID.',
            ),
            new query_parameter(
                name: 'batchid',
                type: param::ALPHANUMEXT,
                description: 'Filter by batch UUID.',
            ),
        ],
        responses: [
            new revision_collection_response(),
            new access_denied_response(),
        ],
    )]
    #[collection]
    #[scopeset(
        new read(),
    )]
    public function list_revisions(
        ResponseInterface $response,
        ServerRequestInterface $request,
        \stdClass $course,
    ): collection_response {
        self::require_access($course);

        $coursecontext = \core\context\course::instance($course->id);
        if (!has_capability('moodle/course:contentviewrevisions', $coursecontext)) {
            throw new content_exception('nocapability');
        }

        $params = $request->getQueryParams();
        $filter = ['courseid' => (int) $course->id];
        if (!empty($params['component'])) {
            $filter['component'] = (string) $params['component'];
        }
        if (!empty($params['itemtype'])) {
            $filter['itemtype'] = (string) $params['itemtype'];
        }
        if (isset($params['itemid']) && $params['itemid'] !== '') {
            $filter['itemid'] = (int) $params['itemid'];
        }
        if (!empty($params['batchid'])) {
            $filter['batchid'] = (string) $params['batchid'];
        }

        // Leave out revisions of items the user cannot read (hidden or restricted sections and activities).
        $hidden = array_filter(
            revision_store::items($filter),
            fn(\stdClass $key): bool => !content_reader::can_read_item_revisions(
                $key->component,
                $key->itemtype,
                (int) $key->itemid,
                (int) $course->id,
            ),
        );
        if ($hidden) {
            $filter['exclude'] = $hidden;
        }

        $pagination = pagination_request::from_request($request);
        $total = revision_store::count($filter);
        $rows = revision_store::query($filter, $pagination->page - 1, $pagination->pagesize);

        $items = array_map(
            fn(\stdClass $rev): array => $this->format_revision($rev, false),
            array_values($rows),
        );

        $hasmore = ($pagination->get_offset() + count($items)) < $total;

        return new collection_response(
            items: $items,
            totalitems: $total,
            hasmore: $hasmore,
            request: $request,
            response: $response,
        );
    }

    /**
     * Fetch a single content revision including its oldText and newText.
     *
     * @param ResponseInterface $response HTTP response.
     * @param ServerRequestInterface $request HTTP request.
     * @param \stdClass $course Resolved course record.
     * @param string $revisionid Revision ID.
     * @return payload_response
     */
    #[route(
        path: '/{course}/content/revisions/{revisionid}',
        method: ['GET'],
        title: 'Get a content revision',
        description: 'Fetch full details of a single content revision owned by this course.',
        pathtypes: [
            new path_course(),
            new path_parameter(
                name: 'revisionid',
                type: param::INT,
                description: 'Revision ID.',
            ),
        ],
        responses: [
            new revision_response(),
            new access_denied_response(),
        ],
    )]
    #[etag]
    #[scopeset(
        new read(),
    )]
    public function get_revision(
        ResponseInterface $response,
        ServerRequestInterface $request,
        \stdClass $course,
        string $revisionid,
    ): payload_response {
        self::require_access($course);

        $coursecontext = \core\context\course::instance($course->id);
        if (!has_capability('moodle/course:contentviewrevisions', $coursecontext)) {
            throw new content_exception('nocapability');
        }

        $rev = revision_store::get((int) $revisionid);
        if ((int) $rev->courseid !== (int) $course->id) {
            throw new content_exception('revisionnotfound');
        }
        if (!content_reader::can_read_item_revisions($rev->component, $rev->itemtype, (int) $rev->itemid, (int) $course->id)) {
            throw new content_exception('revisionnotfound');
        }

        return conditional_request::respond($request, $response, $this->format_revision($rev, true));
    }

    /**
     * Undo all revisions in a course-owned batch in reverse order.
     *
     * @param ResponseInterface $response HTTP response.
     * @param ServerRequestInterface $request HTTP request.
     * @param \stdClass $course Resolved course record.
     * @param string $batchid Batch UUID to undo.
     * @return payload_response
     */
    #[route(
        path: '/{course}/content/batches/{batchid}/undo',
        method: ['POST'],
        title: 'Undo a content batch',
        description: 'Reverse all revisions recorded under a batch UUID in newest-first order within this course.',
        pathtypes: [
            new path_course(),
            new path_parameter(
                name: 'batchid',
                type: param::ALPHANUMEXT,
                description: 'Batch UUID to undo.',
            ),
        ],
        requestbody: new request_body(
            required: false,
            description: 'Optional undo reason and force flag.',
            content: new payload_response_type(
                schema: new schema_object(
                    content: [
                        'reason' => new scalar_type(
                            param::RAW,
                            description: 'Audit reason recorded on the undo revisions.',
                        ),
                        'force' => new scalar_type(
                            param::BOOL,
                            description: 'Force overwrite even if fields changed since the original batch.',
                        ),
                    ],
                ),
            ),
        ),
        responses: [
            new write_batch_response(),
            new access_denied_response(),
            new not_found_response(),
        ],
    )]
    #[scopeset(
        new read(),
        new write(),
    )]
    public function undo_batch(
        ResponseInterface $response,
        ServerRequestInterface $request,
        \stdClass $course,
        string $batchid,
    ): payload_response {
        self::require_access($course);

        $coursecontext = \core\context\course::instance($course->id);
        $canundo = has_capability('moodle/course:contentundo', $coursecontext)
            && has_capability('moodle/course:contentwrite', $coursecontext)
            && has_capability('moodle/course:contentread', $coursecontext);
        if (!$canundo) {
            throw new content_exception('nocapability');
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $reason = trim((string) ($body['reason'] ?? 'Undo batch'));
        if ($reason === '' || strlen($reason) > 255) {
            throw new content_exception('invalidrequest', ['what' => 'reason (1 to 255 bytes)']);
        }
        $force = !empty($body['force']);

        $newbatchid = content_writer::new_batchid();
        $outcomes = undo_service::undo_batch(
            batchid: $batchid,
            reason: $reason,
            expectedcourseid: (int) $course->id,
            force: $force,
            newbatchid: $newbatchid,
        );

        $results = [];
        foreach ($outcomes as $o) {
            $rev = $o->rev;
            $results[] = $this->format_write_result(
                $o->result,
                (string) $rev->component,
                (string) $rev->itemtype,
                (int) $rev->itemid,
                (string) $rev->field,
                $o->sourcerevisionid,
            );
        }

        return new payload_response([
            'batchId' => $newbatchid,
            'sourceBatchId' => $batchid,
            'results' => $results,
        ], $request, $response);
    }

    /**
     * Roll back a single course-owned content revision.
     *
     * @param ResponseInterface $response HTTP response.
     * @param ServerRequestInterface $request HTTP request.
     * @param \stdClass $course Resolved course record.
     * @param string $revisionid Revision ID to roll back.
     * @return payload_response
     */
    #[route(
        path: '/{course}/content/revisions/{revisionid}/rollback',
        method: ['POST'],
        title: 'Roll back a content revision',
        description: 'Restore a single content revision to its prior text within this course.',
        pathtypes: [
            new path_course(),
            new path_parameter(
                name: 'revisionid',
                type: param::INT,
                description: 'Revision ID to roll back.',
            ),
        ],
        requestbody: new request_body(
            required: false,
            description: 'Optional rollback reason and force flag.',
            content: new payload_response_type(
                schema: new schema_object(
                    content: [
                        'reason' => new scalar_type(
                            param::RAW,
                            description: 'Audit reason recorded on the rollback revision.',
                        ),
                        'force' => new scalar_type(
                            param::BOOL,
                            description: 'Force overwrite even if the field changed since the revision.',
                        ),
                    ],
                ),
            ),
        ),
        responses: [
            new write_result_response(),
            new access_denied_response(),
            new not_found_response(),
        ],
    )]
    #[scopeset(
        new read(),
        new write(),
    )]
    public function rollback_revision(
        ResponseInterface $response,
        ServerRequestInterface $request,
        \stdClass $course,
        string $revisionid,
    ): payload_response {
        self::require_access($course);

        $coursecontext = \core\context\course::instance($course->id);
        $canundo = has_capability('moodle/course:contentundo', $coursecontext)
            && has_capability('moodle/course:contentwrite', $coursecontext)
            && has_capability('moodle/course:contentread', $coursecontext);
        if (!$canundo) {
            throw new content_exception('nocapability');
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $reason = trim((string) ($body['reason'] ?? 'Rollback revision'));
        if ($reason === '' || strlen($reason) > 255) {
            throw new content_exception('invalidrequest', ['what' => 'reason (1 to 255 bytes)']);
        }
        $force = !empty($body['force']);

        $rev = revision_store::get((int) $revisionid);
        if ((int) $rev->courseid !== (int) $course->id) {
            throw new content_exception('revisionnotfound');
        }

        $newbatchid = content_writer::new_batchid();
        $res = undo_service::rollback(
            revisionid: (int) $revisionid,
            reason: $reason,
            expectedcourseid: (int) $course->id,
            force: $force,
            batchid: $newbatchid,
        );

        $payload = $this->format_write_result(
            $res,
            (string) $rev->component,
            (string) $rev->itemtype,
            (int) $rev->itemid,
            (string) $rev->field,
            (int) $rev->id,
        );
        $payload['batchId'] = $newbatchid;

        return new payload_response($payload, $request, $response);
    }

    /**
     * Purge content revisions matching query filters within a course.
     *
     * @param ResponseInterface $response HTTP response.
     * @param ServerRequestInterface $request HTTP request.
     * @param \stdClass $course Resolved course record.
     * @return payload_response
     */
    #[route(
        path: '/{course}/content/revisions',
        method: ['DELETE'],
        title: 'Purge content revisions',
        description: 'Delete course-owned revision rows matching at least one query filter parameter.',
        pathtypes: [
            new path_course(),
        ],
        queryparams: [
            new query_parameter(
                name: 'component',
                type: param::COMPONENT,
                description: 'Filter by component frankenstyle name.',
            ),
            new query_parameter(
                name: 'itemtype',
                type: param::ALPHANUMEXT,
                description: 'Filter by item type.',
            ),
            new query_parameter(
                name: 'itemid',
                type: param::INT,
                description: 'Filter by item ID.',
            ),
            new query_parameter(
                name: 'batchid',
                type: param::ALPHANUMEXT,
                description: 'Filter by batch UUID.',
            ),
            new query_parameter(
                name: 'olderthan',
                type: param::INT,
                description: 'Unix timestamp; delete revisions created before this time.',
            ),
        ],
        responses: [
            new purge_revisions_response(),
            new access_denied_response(),
        ],
    )]
    #[scopeset(
        new delete(),
    )]
    public function purge_revisions(
        ResponseInterface $response,
        ServerRequestInterface $request,
        \stdClass $course,
    ): payload_response {
        self::require_access($course);

        $coursecontext = \core\context\course::instance($course->id);
        if (!has_capability('moodle/course:contentpurgerevisions', $coursecontext)) {
            throw new content_exception('nocapability');
        }

        $params = $request->getQueryParams();
        $filter = [];
        if (isset($params['component']) && $params['component'] !== '') {
            $filter['component'] = (string) $params['component'];
        }
        if (isset($params['itemtype']) && $params['itemtype'] !== '') {
            $filter['itemtype'] = (string) $params['itemtype'];
        }
        if (isset($params['itemid']) && $params['itemid'] !== '') {
            $filter['itemid'] = (int) $params['itemid'];
        }
        if (isset($params['batchid']) && $params['batchid'] !== '') {
            $filter['batchid'] = (string) $params['batchid'];
        }
        if (isset($params['olderthan']) && $params['olderthan'] !== '') {
            $filter['olderthan'] = (int) $params['olderthan'];
        }

        if ($filter === []) {
            throw new content_exception('invalidrequest', [
                'what' => 'at least one filter parameter (component, itemtype, itemid, batchid, olderthan)',
            ]);
        }

        $filter['courseid'] = (int) $course->id;
        $deleted = revision_store::purge($filter);

        return new payload_response(['deleted' => $deleted], $request, $response);
    }

    /**
     * Parse text under a registered multilingual dialect without emitting concurrency hashes.
     *
     * @param ResponseInterface $response HTTP response.
     * @param ServerRequestInterface $request HTTP request.
     * @param string $dialect Multilingual dialect name.
     * @return payload_response
     */
    #[route(
        path: '/content/dialects/{dialect}/inspect',
        method: ['POST'],
        title: 'Inspect multilingual dialect structure',
        description: 'Parse supplied text under a registered multilingual dialect and return blocks, languages, '
            . 'and problems without hashes.',
        pathtypes: [
            new path_parameter(
                name: 'dialect',
                type: param::ALPHANUMEXT,
                description: 'Registered multilingual dialect name (for example multilang).',
            ),
        ],
        requestbody: new request_body(
            required: true,
            description: 'Text to inspect and optional item/course context for read permission checks.',
            content: new payload_response_type(
                schema: new schema_object(
                    content: [
                        'text' => new scalar_type(
                            param::RAW,
                            required: true,
                            description: 'Text to parse.',
                        ),
                        'courseId' => new scalar_type(
                            param::INT,
                            description: 'Optional course ID for read permission check.',
                        ),
                        'component' => new scalar_type(
                            param::COMPONENT,
                            description: 'Optional component frankenstyle name for item read check.',
                        ),
                        'itemType' => new scalar_type(
                            param::ALPHANUMEXT,
                            description: 'Optional item type for item read check.',
                        ),
                        'itemId' => new scalar_type(
                            param::INT,
                            description: 'Optional item ID for item read check.',
                        ),
                    ],
                ),
            ),
        ),
        responses: [
            new dialect_inspect_response(),
            new access_denied_response(),
        ],
    )]
    #[scopeset(
        new read(),
    )]
    public function inspect_dialect(
        ResponseInterface $response,
        ServerRequestInterface $request,
        string $dialect,
    ): payload_response {
        global $DB, $PAGE;

        self::require_access(null);
        dialect_registry::get($dialect);

        $body = (array) ($request->getParsedBody() ?? []);
        if (!array_key_exists('text', $body) || $body['text'] === null) {
            throw new content_exception('invalidrequest', ['what' => 'text']);
        }
        $text = (string) $body['text'];

        $itemfieldspresent = array_key_exists('component', $body)
            || array_key_exists('itemType', $body)
            || array_key_exists('itemId', $body);
        $courseid = isset($body['courseId']) ? (int) $body['courseId'] : null;
        $component = isset($body['component']) && $body['component'] !== '' ? (string) $body['component'] : null;
        $itemtype = isset($body['itemType']) && $body['itemType'] !== '' ? (string) $body['itemType'] : null;
        $itemid = isset($body['itemId']) ? (int) $body['itemId'] : null;

        if ($itemfieldspresent) {
            $complete = $courseid !== null && $courseid > 0 && $component !== null && $itemtype !== null
                && $itemid !== null && $itemid > 0;
            if (!$complete) {
                throw new invalid_parameter_exception(
                    'courseId, component, itemType, and itemId must all be supplied together.',
                );
            }
        }

        if ($courseid !== null) {
            $course = $DB->get_record('course', ['id' => $courseid]);
            if (!$course) {
                throw new not_found_exception('course', (string) $courseid);
            }
            self::require_access($course);
            if (!$itemfieldspresent) {
                $coursecontext = \core\context\course::instance($course->id);
                if (!has_capability('moodle/course:contentread', $coursecontext)) {
                    throw new content_exception('nocapability');
                }
            }
        } else {
            $PAGE->set_context(\core\context\system::instance());
        }

        if ($itemfieldspresent) {
            $provider = content_reader::provider($component, $itemtype);
            try {
                $item = $provider->load($itemid);
            } catch (\dml_missing_record_exception) {
                throw new not_found_exception('item', (string) $itemid);
            }
            if ((int) $item->courseid !== $courseid || !has_capability('moodle/course:contentread', $item->context)) {
                throw new not_found_exception('item', (string) $itemid);
            }
        }

        $max = limits::maxtextbytes();
        if ($max > 0 && strlen($text) > $max) {
            throw new content_exception('toolarge', [
                'max' => $max,
                'size' => strlen($text),
                'unit' => get_string('contentapi_unitbytes', 'core_course'),
            ]);
        }

        $info = content_reader::multilang_info($text, false, $dialect);

        return new payload_response([
            'languages' => $info['languages'],
            'shared' => $info['shared'],
            'blocks' => $info['blocks'],
            'problems' => $info['problems'],
        ], $request, $response);
    }

    /**
     * Build a write_request value object from a decoded JSON request body.
     *
     * @param array $body Decoded request body.
     * @param string $component Component frankenstyle name.
     * @param string $itemtype Item type within the component.
     * @param int $itemid Item ID.
     * @param string $field Field name.
     * @return write_request
     */
    private function build_write_request(
        array $body,
        string $component,
        string $itemtype,
        int $itemid,
        string $field,
    ): write_request {
        $req = new write_request();
        $req->component = $component;
        $req->itemtype = $itemtype;
        $req->itemid = $itemid;
        $req->field = $field;
        $req->mode = isset($body['mode']) ? (string) $body['mode'] : 'replace';
        $req->text = array_key_exists('text', $body) && $body['text'] !== null ? (string) $body['text'] : null;
        $req->format = isset($body['format']) ? (int) $body['format'] : null;
        $req->lang = isset($body['lang']) ? (string) $body['lang'] : null;
        $req->dialect = isset($body['dialect']) && $body['dialect'] !== '' ? (string) $body['dialect'] : 'multilang';
        $req->createfallback = !empty($body['createFallback']);
        $req->draftitemid = isset($body['draftItemId']) ? (int) $body['draftItemId'] : null;
        $req->expectedhash = isset($body['expectedHash']) ? (string) $body['expectedHash'] : null;
        $req->force = !empty($body['force']);
        $req->reason = trim((string) ($body['reason'] ?? ''));
        return $req;
    }

    /**
     * Format a write_result value object for REST v2 JSON responses.
     *
     * @param write_result $res Write outcome.
     * @param string $component Component name.
     * @param string $itemtype Item type.
     * @param int $itemid Item ID.
     * @param string $field Field name.
     * @param int|null $sourcerevisionid Optional source revision ID for undo/rollback responses.
     * @return array
     */
    private function format_write_result(
        write_result $res,
        string $component,
        string $itemtype,
        int $itemid,
        string $field,
        ?int $sourcerevisionid = null,
    ): array {
        $out = [
            'component' => $component,
            'itemType' => $itemtype,
            'itemId' => $itemid,
            'field' => $field,
            'status' => $res->status,
            'code' => $res->code,
            'currentHash' => $res->currenthash,
            'revisionId' => $res->revisionid,
            'newHash' => $res->newhash,
            'newText' => $res->newtext,
            'etag' => $res->etag,
            'viewUrl' => $res->viewurl !== '' ? $res->viewurl : null,
            'courseId' => $res->courseid,
            'courseName' => $res->coursename !== '' ? $res->coursename : null,
            'displayName' => $res->displayname !== '' ? $res->displayname : null,
            'message' => $res->message,
            'warnings' => $res->warnings,
        ];
        if ($sourcerevisionid !== null) {
            $out['sourceRevisionId'] = $sourcerevisionid;
        }
        return $out;
    }

    /**
     * Format a revision row for REST v2 list or detail responses.
     *
     * @param \stdClass $rev Database record from course_content_revision.
     * @param bool $includetext True to include oldText/newText and format columns.
     * @return array
     */
    private function format_revision(\stdClass $rev, bool $includetext): array {
        $out = [
            'id' => (int) $rev->id,
            'batchId' => (string) $rev->batchid,
            'component' => (string) $rev->component,
            'itemType' => (string) $rev->itemtype,
            'itemId' => (int) $rev->itemid,
            'courseId' => (int) $rev->courseid,
            'field' => (string) $rev->field,
            'mode' => (string) $rev->mode,
            'lang' => $rev->lang === null ? null : (string) $rev->lang,
            'oldHash' => (string) $rev->oldhash,
            'newHash' => (string) $rev->newhash,
            'userId' => (int) $rev->userid,
            'timeCreated' => (int) $rev->timecreated,
            'reason' => (string) $rev->reason,
            'undoneBy' => $rev->undoneby === null ? null : (int) $rev->undoneby,
        ];

        if ($includetext) {
            $out['oldText'] = $rev->oldtext === null ? null : (string) $rev->oldtext;
            $out['oldFormat'] = (int) $rev->oldformat;
            $out['newText'] = $rev->newtext === null ? null : (string) $rev->newtext;
            $out['newFormat'] = (int) $rev->newformat;
        }

        return $out;
    }
}
