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

namespace mod_url\local;

use core_course\local\content\content_exception;
use core_course\local\content\content_reader;
use core_course\local\content\content_writer;
use core_course\local\content\dialect_registry;
use core_course\local\content\provider_registry;
use core_course\local\content\write_request;

/**
 * Tests for the mod_url content provider.
 *
 * @package    mod_url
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
     * Verify hook discovery and field definitions for mod_url.
     */
    public function test_hook_registration_and_fields(): void {
        $provider = provider_registry::get('mod_url', 'cm');
        $this->assertInstanceOf(content_provider::class, $provider);
        $this->assertSame(['name', 'intro', 'externalurl'], array_keys($provider->get_fields()));
    }

    /**
     * External URL writes normalise via url_fix_submitted_url(), accept root-relative URLs, and reject invalid ones.
     */
    public function test_externalurl_normalization_and_validation(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $url = $this->getDataGenerator()->create_module('url', [
            'course' => $course->id,
            'externalurl' => 'https://example.org/initial',
        ]);

        // Accept HTTPS URL.
        $current = content_reader::field('mod_url', 'cm', (int) $url->cmid, 'externalurl', (int) $course->id);
        $req = new write_request();
        $req->component = 'mod_url';
        $req->itemtype = 'cm';
        $req->itemid = (int) $url->cmid;
        $req->field = 'externalurl';
        $req->mode = 'replace';
        $req->text = 'https://example.com/resource';
        $req->expectedhash = $current['hash'];
        $req->reason = 'Set HTTPS URL';

        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('ok', $res->status);
        $this->assertSame('https://example.com/resource', $DB->get_field('url', 'externalurl', ['id' => $url->id]));

        // Normalise bare domain via url_fix_submitted_url().
        $req->text = 'example.com/docs';
        $req->expectedhash = $res->newhash;
        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('http://example.com/docs', $res->newtext);
        $this->assertSame('http://example.com/docs', $DB->get_field('url', 'externalurl', ['id' => $url->id]));

        // Accept root-relative URL matching mod_url_mod_form.
        $req->text = '/course/view.php?id=' . $course->id;
        $req->expectedhash = $res->newhash;
        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('/course/view.php?id=' . $course->id, $res->newtext);
        $this->assertSame('/course/view.php?id=' . $course->id, $DB->get_field('url', 'externalurl', ['id' => $url->id]));

        // Reject empty, malformed, protocol-relative, and javascript: URLs (including under dryRun).
        foreach (['', '   ', 'not a valid url', 'http://', 'javascript:alert(1)', '//evil.example/path'] as $badurl) {
            $req->text = $badurl;
            $req->expectedhash = $res->newhash;
            try {
                (new content_writer(content_writer::new_batchid(), true))->write_or_throw($req, (int) $course->id);
                $this->fail('Expected invalidvalue exception for URL: ' . $badurl);
            } catch (content_exception $e) {
                $this->assertSame('invalidvalue', $e->contentcode);
            }
        }
    }
}
