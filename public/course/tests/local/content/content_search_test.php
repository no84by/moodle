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
 * Tests for provider-driven course content search.
 *
 * @package    core_course
 * @category   test
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(content_search::class)]
final class content_search_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        provider_registry::reset();
        dialect_registry::reset();
    }

    protected function tearDown(): void {
        provider_registry::reset();
        dialect_registry::reset();
        parent::tearDown();
    }

    /**
     * Regex + prefilter and language-scoped search filter hits accurately.
     */
    public function test_regex_prefilter_and_lang_filtering(): void {
        $course = $this->getDataGenerator()->create_course([
            'fullname' => 'Search Course',
            'summary' => '<span lang="en" class="multilang">Alpha 123</span><span lang="de" class="multilang">Alpha 456</span>',
        ]);

        $en = content_search::run((int) $course->id, 'Alpha\s+\d+', true, 'Alpha', 'en');
        $this->assertSame(1, $en['total']);
        $this->assertStringContainsString('123', $en['hits'][0]['excerpt']);

        $de = content_search::run((int) $course->id, 'Alpha\s+\d+', true, 'Alpha', 'de');
        $this->assertSame(1, $de['total']);
        $this->assertStringContainsString('456', $de['hits'][0]['excerpt']);

        $fr = content_search::run((int) $course->id, 'Alpha', false, null, 'fr');
        $this->assertSame(0, $fr['total']);
    }

    /**
     * Collection stops at MAXTOTAL hits and flags the result as truncated.
     */
    public function test_truncated_when_maxtotal_reached(): void {
        $course = $this->getDataGenerator()->create_course([
            'summary' => str_repeat('zeta ', content_search::MAXTOTAL + 1),
        ]);

        $capped = content_search::run((int) $course->id, 'zeta', perpage: 10);
        $this->assertTrue($capped['truncated']);
        $this->assertSame(content_search::MAXTOTAL, $capped['total']);
        $this->assertCount(10, $capped['hits']);

        $small = $this->getDataGenerator()->create_course(['summary' => 'zeta zeta']);
        $few = content_search::run((int) $small->id, 'zeta');
        $this->assertFalse($few['truncated']);
        $this->assertSame(2, $few['total']);
    }

    /**
     * Module-level moodle/course:contentread capability filters out inaccessible module candidates.
     */
    public function test_capability_filtering_hides_restricted_module_hits(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['summary' => 'Course needle text']);
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'Page needle',
            'content' => 'Module needle text',
        ]);

        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'editingteacher');
        $role = $DB->get_record('role', ['shortname' => 'editingteacher'], '*', MUST_EXIST);
        $modcontext = \context_module::instance($page->cmid);
        assign_capability('moodle/course:contentread', CAP_PROHIBIT, $role->id, $modcontext->id, true);

        provider_registry::register(new course_provider());
        provider_registry::register(new section_provider());
        provider_registry::register(new class extends cm_content_provider {
            #[\Override]
            protected function modname(): string {
                return 'page';
            }

            #[\Override]
            protected function content_fields(): array {
                return [
                    'content' => [
                        'column' => 'content',
                        'formatcolumn' => 'contentformat',
                        'filearea' => 'content',
                        'maxlength' => null,
                        'revision' => true,
                    ],
                ];
            }
        });
        dialect_registry::register(new span_multilang_dialect());

        $this->setUser($user);
        $result = content_search::run((int) $course->id, 'needle');
        $this->assertSame(1, $result['total']);
        $this->assertSame('core_course', $result['hits'][0]['component']);
    }

    /**
     * Searching a course that does not exist is a not-found error, not a database exception.
     */
    public function test_missing_course_is_not_found(): void {
        $this->expectException(content_exception::class);
        content_search::run(999999, 'zeta');
    }
}
