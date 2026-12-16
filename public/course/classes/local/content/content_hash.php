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
 * Keyed HMAC-SHA256 hashing helpers for optimistic concurrency tokens.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class content_hash {
    /**
     * Compute the keyed hash of a whole field (format NUL text).
     *
     * @param string $text Field text.
     * @param int $format Moodle text format constant.
     * @return string 64 lowercase hexadecimal characters.
     */
    public static function field(string $text, int $format): string {
        return hash_hmac('sha256', $format . "\0" . $text, self::key());
    }

    /**
     * Compute the keyed hash of a single multilingual block's inner text.
     *
     * @param string $blocktext Inner text of the block.
     * @return string 64 lowercase hexadecimal characters.
     */
    public static function block(string $blocktext): string {
        return hash_hmac('sha256', $blocktext, self::key());
    }

    /**
     * Return the per-site HMAC key, generating one lazily if not yet configured.
     *
     * Install and upgrade initialise this key; the lazy fallback supports isolated test databases.
     *
     * @return string
     */
    public static function key(): string {
        $key = get_config('core_course', 'contentapihashkey');
        if (is_string($key) && $key !== '') {
            return $key;
        }
        set_config('contentapihashkey', random_string(64), 'core_course');
        return (string) get_config('core_course', 'contentapihashkey');
    }
}
