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
 * Tests for keyed content hashing helpers.
 *
 * @package    core_course
 * @category   test
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(content_hash::class)]
final class content_hash_test extends \advanced_testcase {
    /**
     * Verify deterministic HMAC-SHA256 output shape and format separation.
     */
    public function test_same_input_same_hash_and_shape(): void {
        $this->resetAfterTest();

        $hash = content_hash::field('text', FORMAT_HTML);
        $this->assertSame($hash, content_hash::field('text', FORMAT_HTML));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', content_hash::block('x'));
        $this->assertNotSame($hash, content_hash::field('text', FORMAT_PLAIN));
        $this->assertNotSame($hash, hash('sha256', FORMAT_HTML . "\0text"));
        $this->assertNotSame(content_hash::block('x'), hash('sha256', 'x'));
    }

    /**
     * Verify lazy key generation and sensitivity to key rotation.
     */
    public function test_key_is_generated_once_and_changes_the_hash(): void {
        $this->resetAfterTest();

        unset_config('contentapihashkey', 'core_course');
        $first = content_hash::field('text', FORMAT_HTML);
        $key = get_config('core_course', 'contentapihashkey');
        $this->assertSame(64, strlen((string) $key));
        $this->assertSame($first, content_hash::field('text', FORMAT_HTML));
        $this->assertSame($key, get_config('core_course', 'contentapihashkey'));

        set_config('contentapihashkey', str_repeat('k', 64), 'core_course');
        $this->assertNotSame($first, content_hash::field('text', FORMAT_HTML));
        $this->assertNotSame(content_hash::block('x'), hash_hmac('sha256', 'x', 'other'));
    }
}
