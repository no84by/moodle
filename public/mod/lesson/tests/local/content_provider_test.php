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

namespace mod_lesson\local;

use core_course\local\content\content_exception;
use core_course\local\content\content_reader;
use core_course\local\content\content_writer;
use core_course\local\content\dialect_registry;
use core_course\local\content\provider_registry;
use core_course\local\content\write_request;

/**
 * Tests for mod_lesson content providers (cm, page, and answer).
 *
 * @package    mod_lesson
 * @category   test
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(content_provider::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(page_content_provider::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(answer_content_provider::class)]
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
     * Verify all three mod_lesson providers are registered via db/hooks.php.
     */
    public function test_hook_registration(): void {
        $this->assertInstanceOf(content_provider::class, provider_registry::get('mod_lesson', 'cm'));
        $this->assertInstanceOf(page_content_provider::class, provider_registry::get('mod_lesson', 'page'));
        $this->assertInstanceOf(answer_content_provider::class, provider_registry::get('mod_lesson', 'answer'));
    }

    /**
     * Verify mod_lesson:cm reads and writes name and intro.
     */
    public function test_cm_name_and_intro_read_write(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $lesson = $this->getDataGenerator()->create_module('lesson', [
            'course' => $course->id,
            'name' => 'Initial Lesson',
            'intro' => '<p>Old intro</p>',
            'introformat' => FORMAT_HTML,
        ]);

        $intro = content_reader::field('mod_lesson', 'cm', (int) $lesson->cmid, 'intro', (int) $course->id);
        $req = new write_request();
        $req->component = 'mod_lesson';
        $req->itemtype = 'cm';
        $req->itemid = (int) $lesson->cmid;
        $req->field = 'intro';
        $req->mode = 'replace';
        $req->text = '<p>Updated lesson intro</p>';
        $req->format = FORMAT_HTML;
        $req->expectedhash = $intro['hash'];
        $req->reason = 'Update lesson intro';

        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('ok', $res->status);
        $this->assertSame('<p>Updated lesson intro</p>', $DB->get_field('lesson', 'intro', ['id' => $lesson->id]));
    }

    /**
     * Verify lesson pages map in linked-list display order, update title/contents, and validate on dryRun.
     */
    public function test_page_ordering_read_write_and_dryrun_validation(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $lesson = $this->getDataGenerator()->create_module('lesson', ['course' => $course->id]);
        $lessongenerator = $this->getDataGenerator()->get_plugin_generator('mod_lesson');

        // Generator inserts at pageid=0 (front of list), so page2 precedes page1 in prevpageid/nextpageid order.
        $page1 = $lessongenerator->create_content($lesson, ['title' => 'First created (second in display)']);
        $page2 = $lessongenerator->create_content($lesson, ['title' => 'Second created (first in display)']);

        $pageprovider = provider_registry::get('mod_lesson', 'page');
        $mapped = $pageprovider->map_items((int) $course->id);
        $this->assertCount(2, $mapped);
        $this->assertSame((int) $page2->id, $mapped[0]['itemid']);
        $this->assertSame((int) $page1->id, $mapped[1]['itemid']);
        $this->assertSame((int) $lesson->cmid, $mapped[0]['parentcmid']);

        $titlefield = content_reader::field('mod_lesson', 'page', (int) $page1->id, 'title', (int) $course->id);
        $req = new write_request();
        $req->component = 'mod_lesson';
        $req->itemtype = 'page';
        $req->itemid = (int) $page1->id;
        $req->field = 'title';
        $req->mode = 'replace';
        $req->expectedhash = $titlefield['hash'];
        $req->reason = 'Validate and update page title';

        // Empty and markup titles must fail during dryRun before committing.
        foreach (['', '   ', '<b>Bad title</b>'] as $badtitle) {
            $req->text = $badtitle;
            try {
                (new content_writer(content_writer::new_batchid(), true))->write_or_throw($req, (int) $course->id);
                $this->fail('Expected invalidvalue exception for title: ' . $badtitle);
            } catch (content_exception $e) {
                $this->assertSame('invalidvalue', $e->contentcode);
            }
        }

        $req->text = 'Updated Page Title';
        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('ok', $res->status);
        $this->assertSame('Updated Page Title', $DB->get_field('lesson_pages', 'title', ['id' => $page1->id]));

        $contentsfield = content_reader::field('mod_lesson', 'page', (int) $page1->id, 'contents', (int) $course->id);
        $req->field = 'contents';
        $req->text = '<p>Updated page body</p>';
        $req->format = FORMAT_HTML;
        $req->expectedhash = $contentsfield['hash'];
        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('ok', $res->status);
        $this->assertSame('<p>Updated page body</p>', $DB->get_field('lesson_pages', 'contents', ['id' => $page1->id]));
    }

    /**
     * Verify lesson answers update text/jumpto/score, validate on dryRun, and exclude integer columns from LIKE search.
     */
    public function test_answer_read_write_and_dryrun_validation(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/lesson/locallib.php');

        $course = $this->getDataGenerator()->create_course();
        $lesson = $this->getDataGenerator()->create_module('lesson', ['course' => $course->id]);
        $otherlesson = $this->getDataGenerator()->create_module('lesson', ['course' => $course->id]);
        $lessongenerator = $this->getDataGenerator()->get_plugin_generator('mod_lesson');

        $targetpage = $lessongenerator->create_content($lesson, ['title' => 'Target page']);
        $qpage = $lessongenerator->create_question_truefalse($lesson);
        $otherpage = $lessongenerator->create_content($otherlesson, ['title' => 'Other lesson page']);

        $answers = array_values($DB->get_records('lesson_answers', ['pageid' => $qpage->id], 'id ASC'));
        $this->assertNotEmpty($answers);
        $answer = $answers[0];

        // Validate jumpto under dryRun: invalid page ID from another lesson must be rejected.
        $jumpfield = content_reader::field('mod_lesson', 'answer', (int) $answer->id, 'jumpto', (int) $course->id);
        $req = new write_request();
        $req->component = 'mod_lesson';
        $req->itemtype = 'answer';
        $req->itemid = (int) $answer->id;
        $req->field = 'jumpto';
        $req->mode = 'replace';
        $req->expectedhash = $jumpfield['hash'];
        $req->reason = 'Validate jumpto';

        foreach (['notanint', (string) $otherpage->id, '99999999'] as $badjump) {
            $req->text = $badjump;
            try {
                (new content_writer(content_writer::new_batchid(), true))->write_or_throw($req, (int) $course->id);
                $this->fail('Expected invalidvalue exception for jumpto: ' . $badjump);
            } catch (content_exception $e) {
                $this->assertSame('invalidvalue', $e->contentcode);
            }
        }

        // Valid jump to a page in the same lesson succeeds.
        $req->text = (string) $targetpage->id;
        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('ok', $res->status);
        $this->assertSame((int) $targetpage->id, (int) $DB->get_field('lesson_answers', 'jumpto', ['id' => $answer->id]));

        // Valid lesson jump code succeeds.
        $req->text = (string) LESSON_NEXTPAGE;
        $req->expectedhash = $res->newhash;
        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame(LESSON_NEXTPAGE, (int) $DB->get_field('lesson_answers', 'jumpto', ['id' => $answer->id]));

        // Validate score under dryRun and persist valid integer.
        $scorefield = content_reader::field('mod_lesson', 'answer', (int) $answer->id, 'score', (int) $course->id);
        $req->field = 'score';
        $req->expectedhash = $scorefield['hash'];
        foreach (['1.5', '99999999999', '-99999999999'] as $badscore) {
            $req->text = $badscore;
            try {
                (new content_writer(content_writer::new_batchid(), true))->write_or_throw($req, (int) $course->id);
                $this->fail('Expected invalidvalue exception for score: ' . $badscore);
            } catch (content_exception $e) {
                $this->assertSame('invalidvalue', $e->contentcode);
            }
        }

        $req->text = '5';
        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame(5, (int) $DB->get_field('lesson_answers', 'score', ['id' => $answer->id]));

        // Update answer and response texts and verify search_candidates excludes integer fields safely.
        $answerfield = content_reader::field('mod_lesson', 'answer', (int) $answer->id, 'answer', (int) $course->id);
        $req->field = 'answer';
        $req->text = '<p>Searchable answer option</p>';
        $req->format = FORMAT_HTML;
        $req->expectedhash = $answerfield['hash'];
        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('<p>Searchable answer option</p>', $res->newtext);

        $responsefield = content_reader::field('mod_lesson', 'answer', (int) $answer->id, 'response', (int) $course->id);
        $req->field = 'response';
        $req->text = '<p>Searchable feedback response</p>';
        $req->format = FORMAT_HTML;
        $req->expectedhash = $responsefield['hash'];
        $res = (new content_writer(content_writer::new_batchid(), false))->write_or_throw($req, (int) $course->id);
        $this->assertSame('<p>Searchable feedback response</p>', $res->newtext);

        $answerprovider = provider_registry::get('mod_lesson', 'answer');
        $candidates = $answerprovider->search_candidates(
            (int) $course->id,
            array_keys($answerprovider->get_fields()),
            'Searchable',
        );
        $this->assertCount(2, $candidates);
        $mapped = $answerprovider->map_items((int) $course->id);
        $this->assertNotEmpty($mapped);
        $this->assertSame((int) $lesson->cmid, $mapped[0]['parentcmid']);
    }
}
