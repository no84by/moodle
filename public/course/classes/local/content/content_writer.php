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

use core\exception\invalid_parameter_exception;
use core\exception\precondition_failed_exception;
use core\router\conditional_request;
use core\uuid;
use GuzzleHttp\Psr7\ServerRequest;

/**
 * Transactional content write gateway enforcing scope, capabilities, locking, optimistic concurrency, and revision history.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class content_writer {
    /** @var int Seconds to wait for the per-field lock. */
    public static int $locktimeout = 10;

    /**
     * Constructor.
     *
     * @param string $batchid UUID v4 identifying all writes in this request batch.
     * @param bool $dryrun When true, validate and report without mutating storage or returning hashes.
     */
    public function __construct(
        /** @var string Batch UUID. */
        private readonly string $batchid,
        /** @var bool Whether this run is a dry run. */
        private readonly bool $dryrun = false,
    ) {
    }

    /**
     * Per-field lock resource key (hashed so long component, item type or field names fit the lock table).
     *
     * @param write_request $r Write request.
     * @return string
     */
    public static function lock_key(write_request $r): string {
        return sha1("{$r->component}:{$r->itemtype}:{$r->itemid}:{$r->field}");
    }

    /**
     * Generate a new UUID v4 batch identifier.
     *
     * @return string
     */
    public static function new_batchid(): string {
        return uuid::generate();
    }

    /**
     * Execute one write and throw response-aware exceptions directly (for single-item endpoints).
     *
     * @param write_request $r Write request.
     * @param int|null $expectedcourseid Owning course ID to enforce against cross-course IDOR, or null.
     * @param string|null $ifmatch Optional raw HTTP If-Match header value.
     * @param bool $requireread Also enforce moodle/course:contentread before locking or mutating.
     * @return write_result
     * @throws content_exception
     * @throws precondition_failed_exception
     * @throws invalid_parameter_exception
     */
    public function write_or_throw(
        write_request $r,
        ?int $expectedcourseid = null,
        ?string $ifmatch = null,
        bool $requireread = false,
    ): write_result {
        $result = new write_result();
        $this->run($r, $result, $expectedcourseid, $ifmatch, $requireread);
        return $result;
    }

    /**
     * Execute one write and capture refusals or conflicts into a write_result (for batch endpoints and undo).
     *
     * @param write_request $r Write request.
     * @param int|null $expectedcourseid Owning course ID to enforce against cross-course IDOR, or null.
     * @param string|null $ifmatch Optional raw HTTP If-Match header value.
     * @param bool $requireread Also enforce moodle/course:contentread before locking or mutating.
     * @return write_result
     */
    public function write(
        write_request $r,
        ?int $expectedcourseid = null,
        ?string $ifmatch = null,
        bool $requireread = false,
    ): write_result {
        $result = new write_result();
        try {
            $this->run($r, $result, $expectedcourseid, $ifmatch, $requireread);
        } catch (content_exception $e) {
            $result->status = in_array($e->contentcode, ['conflict', 'locktimeout'], true) ? 'conflict' : 'refused';
            $result->code = $e->contentcode;
            $result->message = $e->getMessage();
            $result->revisionid = null;
            $result->newhash = null;
            $result->newtext = null;
            $result->etag = null;
            $result->fielditem = null;
            if ($e->contentcode === 'conflict') {
                $result->currenthash = $e->currenthash;
            }
        } catch (precondition_failed_exception $e) {
            $result->status = 'conflict';
            $result->code = 'preconditionfailed';
            $result->message = $e->getMessage();
            $result->revisionid = null;
            $result->newhash = null;
            $result->newtext = null;
            $result->etag = null;
            $result->fielditem = null;
        } catch (invalid_parameter_exception $e) {
            $result->status = 'refused';
            $result->code = 'invalidrequest';
            $result->message = $e->getMessage();
            $result->revisionid = null;
            $result->newhash = null;
            $result->newtext = null;
            $result->etag = null;
            $result->fielditem = null;
        } catch (\Throwable $e) {
            debugging('core_course content write failed: ' . $e->getMessage() . ' ' . $e->getTraceAsString(), DEBUG_DEVELOPER);
            $result->status = 'error';
            $result->code = 'writefailed';
            $result->message = get_string('contentapi_writefailed', 'core_course');
            $result->revisionid = null;
            $result->newhash = null;
            $result->newtext = null;
            $result->etag = null;
            $result->fielditem = null;
        }
        return $result;
    }

    /**
     * Execute all steps of the write door.
     *
     * @param write_request $r Request.
     * @param write_result $result Result populated in place.
     * @param int|null $expectedcourseid Expected course ID, or null.
     * @param string|null $ifmatch Optional If-Match header value.
     * @param bool $requireread Also require moodle/course:contentread in item context.
     */
    private function run(
        write_request $r,
        write_result $result,
        ?int $expectedcourseid,
        ?string $ifmatch,
        bool $requireread,
    ): void {
        $provider = provider_registry::get($r->component, $r->itemtype);
        $fields = $provider->get_fields();
        if (!isset($fields[$r->field])) {
            throw new content_exception('invalidfield', ['what' => $r->field]);
        }
        $fielddef = $fields[$r->field];
        $this->check_request($r, $fielddef);

        try {
            $item = $provider->load($r->itemid);
        } catch (\dml_missing_record_exception) {
            throw new content_exception('itemnotfound');
        }

        if ($expectedcourseid !== null && (int) $item->courseid !== $expectedcourseid) {
            throw new content_exception('itemnotfound');
        }

        // Site home content (sections and activities of SITEID) is never writable through the Content API.
        if ((int) $item->courseid === (int) SITEID) {
            throw new content_exception('notwritablecourse');
        }

        $writableraw = trim((string) get_config('core_course', 'coursecontentapiwritablecourses'));
        if ($writableraw !== '') {
            $writable = array_filter(array_map('intval', explode(',', $writableraw)));
            if ($item->courseid <= 0 || !in_array((int) $item->courseid, $writable, true)) {
                throw new content_exception('notwritablecourse');
            }
        } else if ($item->courseid <= 0) {
            throw new content_exception('notwritablecourse');
        }

        if ($requireread && !has_capability('moodle/course:contentread', $item->context)) {
            throw new content_exception('nocapability');
        }
        if (!content_reader::is_visible($item)) {
            throw new content_exception('itemnotfound');
        }
        if (!has_capability('moodle/course:contentwrite', $item->context)) {
            throw new content_exception('nocapability');
        }
        foreach ($provider->get_required_capabilities($r->field) as $cap) {
            if (!has_capability($cap, $item->context)) {
                throw new content_exception('nocapability');
            }
        }

        $result->viewurl = $item->viewurl;
        $result->courseid = (int) $item->courseid;
        $result->displayname = $item->displayname;
        $result->coursename = format_string(get_course($item->courseid)->fullname, true, ['context' => $item->context]);

        $lock = \core\lock\lock_config::get_lock_factory('core_course_content')->get_lock(
            self::lock_key($r),
            self::$locktimeout,
        );
        if (!$lock) {
            throw new content_exception('locktimeout');
        }

        try {
            $this->locked($r, $result, $provider, $item, $fielddef, $ifmatch);
        } finally {
            $lock->release();
        }

        if ($result->status === 'ok' && !$this->dryrun) {
            try {
                $provider->after_commit($item, $r->field);
            } catch (\Throwable $e) {
                debugging('core_course content after_commit failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
                $result->warnings[] = get_string('contentapi_writewarnaftercommit', 'core_course', $e->getMessage());
            }
        }
    }

    /**
     * Critical section executed under the per-field lock.
     *
     * @param write_request $r Request.
     * @param write_result $result Result populated in place.
     * @param content_provider $provider Provider.
     * @param content_item $item Loaded item.
     * @param field_definition $fielddef Field metadata.
     * @param string|null $ifmatch Optional If-Match header value.
     */
    private function locked(
        write_request $r,
        write_result $result,
        content_provider $provider,
        content_item $item,
        field_definition $fielddef,
        ?string $ifmatch,
    ): void {
        global $DB, $USER;

        $dialectname = strtolower($r->dialect);
        $dialect = dialect_registry::get($dialectname);

        $current = $provider->read($item, $r->field);
        $curhash = $current->hash();
        $canonical = content_reader::field_item($provider, $item, $r->field, $current, $dialectname);

        $trimmedifmatch = $ifmatch !== null ? trim($ifmatch) : '';
        $hasconcreteifmatch = false;
        if ($trimmedifmatch !== '') {
            $syntheticrequest = (new ServerRequest('PATCH', '/'))->withHeader('If-Match', $trimmedifmatch);
            conditional_request::assert_if_match($syntheticrequest, $canonical);
            $hasconcreteifmatch = ($trimmedifmatch !== '*');
        }

        $parse = null;
        if ($r->mode === 'lang') {
            $parse = $dialect->parse($current->text);
            if ($parse->problems) {
                $problem = $parse->problems[0];
                throw new content_exception('multilang_' . $problem['code'], ['offset' => $problem['offset']]);
            }
            $comparehash = $parse->block_hash($r->lang) ?? $curhash;
        } else {
            $comparehash = $curhash;
        }

        // A forced undo (overwrite) accepts whatever the field holds now, so there is nothing to compare.
        $hasexpectedhash = !$r->overwrite && $r->expectedhash !== null && $r->expectedhash !== '';
        if ($hasexpectedhash) {
            if (!hash_equals($comparehash, strtolower($r->expectedhash))) {
                throw new content_exception('conflict', ['hash' => $comparehash], $comparehash);
            }
        } else if (!$r->overwrite && $this->requires_concurrency_precondition()) {
            if ($r->mode !== 'replace' || !$hasconcreteifmatch) {
                throw new content_exception('hashrequired');
            }
        }

        $this->check_token((string) $r->text);
        if ($r->mode === 'replace') {
            $newtext = (string) $r->text;
            $format = $r->format ?? $current->format;
        } else {
            $newtext = $dialect->replace_block($parse, (string) $r->lang, (string) $r->text, $r->createfallback);
            $format = $current->format;
        }

        $new = $provider->validate($item, $r->field, new field_value($newtext, $format));
        $newtext = $new->text;
        $format = $new->format;

        $this->check_size($newtext, $fielddef);
        $resultparse = $dialect->parse($newtext);
        if ($resultparse->problems && !($r->mode === 'replace' && $r->force)) {
            $problem = $resultparse->problems[0];
            throw new content_exception('multilang_' . $problem['code'], ['offset' => $problem['offset']]);
        }

        $result->newtext = $newtext;

        if ($this->dryrun) {
            $result->newhash = null;
            $result->revisionid = null;
            $result->etag = null;
            $result->fielditem = null;
            $result->message = get_string('contentapi_writedryrun', 'core_course');
            return;
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            if ($r->undoesrevisionid !== null && revision_store::get($r->undoesrevisionid)->undoneby) {
                throw new content_exception('undoalreadydone');
            }
            $result->revisionid = revision_store::record((object) [
                'batchid' => $this->batchid,
                'component' => $r->component,
                'itemtype' => $r->itemtype,
                'itemid' => $r->itemid,
                'courseid' => $item->courseid,
                'field' => $r->field,
                'mode' => $r->mode,
                'lang' => $r->mode === 'lang' ? str_replace('-', '_', strtolower((string) $r->lang)) : null,
                'oldtext' => $current->text,
                'oldformat' => $current->format,
                'newtext' => $newtext,
                'newformat' => $format,
                'oldhash' => $curhash,
                'newhash' => $new->hash(),
                'userid' => (int) ($USER->id ?? 0),
                'timecreated' => time(),
                'reason' => \core_text::substr($r->reason, 0, 255),
            ]);

            $provider->write($item, $r->field, $new, $r->draftitemid);
            if ($r->undoesrevisionid !== null) {
                revision_store::mark_undone($r->undoesrevisionid, $result->revisionid);
            }

            $stored = $provider->read($item, $r->field);
            $storedhash = $stored->hash();
            if ($storedhash !== $new->hash()) {
                revision_store::set_new($result->revisionid, $stored->text, $stored->format, $storedhash);
                $newtext = $stored->text;
            }

            $result->newtext = $newtext;
            $result->newhash = $r->mode === 'lang'
                ? ($dialect->parse($stored->text)->block_hash((string) $r->lang) ?? content_hash::block((string) $r->text))
                : $storedhash;

            $transaction->allow_commit();
        } catch (\Throwable $e) {
            try {
                $transaction->rollback($e);
            } catch (\Throwable $rethrown) {
                $result->revisionid = null;
                // Provider writes go through core APIs that rebuild course caches before the commit; drop them.
                rebuild_course_cache($item->courseid, true);
                throw $rethrown;
            }
        }

        $updateditem = $provider->load($item->itemid);
        $postcanonical = content_reader::field_item($provider, $updateditem, $r->field, $stored, $dialectname);
        $result->fielditem = $postcanonical;
        $result->etag = conditional_request::generate_etag($postcanonical);
        $result->displayname = $updateditem->displayname;
        $result->message = get_string('contentapi_writeok', 'core_course');
    }

    /**
     * Return whether optimistic concurrency preconditions are enforced by config (default true).
     *
     * @return bool
     */
    private function requires_concurrency_precondition(): bool {
        $cfg = get_config('core_course', 'contentapirequireexpectedhash');
        if ($cfg === false || $cfg === '') {
            return true;
        }
        return (bool) (int) $cfg;
    }

    /**
     * Validate request structure before locking or loading items.
     *
     * @param write_request $r Request.
     * @param field_definition $fielddef Field metadata.
     * @throws content_exception When a request parameter is invalid.
     */
    private function check_request(write_request $r, field_definition $fielddef): void {
        $formats = [(int) FORMAT_MOODLE, (int) FORMAT_HTML, (int) FORMAT_PLAIN, (int) FORMAT_MARKDOWN];
        if ($r->format !== null && !in_array((int) $r->format, $formats, true)) {
            throw new content_exception('invalidrequest', ['what' => 'format']);
        }
        if ($r->format !== null && (int) $r->format !== 0 && !$fielddef->hasformat) {
            throw new content_exception('invalidrequest', ['what' => 'format (this field has no text format)']);
        }
        if ($r->draftitemid !== null && $r->draftitemid <= 0) {
            throw new content_exception('invalidrequest', ['what' => 'draftItemId (must be a positive draft item ID)']);
        }
        if ($r->draftitemid !== null && $fielddef->filearea === null) {
            throw new content_exception('invalidrequest', ['what' => 'draftitemid (this field has no file area)']);
        }
        if ($r->reason === '' || strlen($r->reason) > 255) {
            throw new content_exception('invalidrequest', ['what' => 'reason (1 to 255 bytes)']);
        }
        if (!in_array($r->mode, ['replace', 'lang'], true)) {
            throw new content_exception('invalidrequest', ['what' => 'mode']);
        }
        if ($r->text === null) {
            throw new content_exception('invalidrequest', ['what' => 'text']);
        }
        dialect_registry::get($r->dialect);
        if ($r->mode === 'lang') {
            $r->lang = str_replace('-', '_', strtolower((string) $r->lang));
            if (strlen($r->lang) > 30 || ($r->lang !== 'other' && !preg_match('/^[a-z]{2,8}(_[a-z0-9]{1,8})*$/', $r->lang))) {
                throw new content_exception('invalidrequest', ['what' => 'lang']);
            }
        }
    }

    /**
     * Validate byte and character length constraints on the resulting field text.
     *
     * @param string $text Resulting field text.
     * @param field_definition $fielddef Field metadata.
     * @throws content_exception When text exceeds configured limits.
     */
    private function check_size(string $text, field_definition $fielddef): void {
        $max = limits::maxtextbytes();
        if ($max > 0 && strlen($text) > $max) {
            throw new content_exception('toolarge', [
                'max' => $max,
                'size' => strlen($text),
                'unit' => get_string('contentapi_unitbytes', 'core_course'),
            ]);
        }
        if ($fielddef->maxlength !== null && \core_text::strlen($text) > $fielddef->maxlength) {
            throw new content_exception('toolarge', [
                'max' => $fielddef->maxlength,
                'size' => \core_text::strlen($text),
                'unit' => get_string('contentapi_unitchars', 'core_course'),
            ]);
        }
    }

    /**
     * Reject text containing web service or pluginfile token patterns.
     *
     * @param string $text Candidate text.
     * @throws content_exception When a token pattern is detected.
     */
    private function check_token(string $text): void {
        if (preg_match('~wstoken=|token=|webservice/pluginfile\.php~i', $text, $match, PREG_OFFSET_CAPTURE)) {
            throw new content_exception('tokenintext', ['offset' => $match[0][1]]);
        }
    }
}
