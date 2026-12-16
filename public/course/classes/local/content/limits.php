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
 * Batch size and text size limits shared across Content API readers and writers.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class limits {
    /** @var int Default maximum items in one batch call. */
    public const DEFAULT_MAXBATCH = 50;

    /** @var int Hard upper bound for configurable batch size. */
    public const CEILING_MAXBATCH = 200;

    /** @var int Default maximum text size in bytes (1 MiB). */
    public const DEFAULT_MAXTEXTBYTES = 1048576;

    /**
     * Return the configured maximum items per batch request.
     *
     * @return int
     */
    public static function maxbatch(): int {
        $value = (int) get_config('core_course', 'contentapimaxbatch');
        return $value < 1 ? self::DEFAULT_MAXBATCH : min(self::CEILING_MAXBATCH, $value);
    }

    /**
     * Return the configured maximum text size in bytes (0 disables byte cap).
     *
     * @return int
     */
    public static function maxtextbytes(): int {
        $value = get_config('core_course', 'contentapimaxtextbytes');
        if ($value === false || $value === '') {
            return self::DEFAULT_MAXTEXTBYTES;
        }
        return max(0, (int) $value);
    }

    /**
     * Assert that a batch request does not exceed the configured batch limit.
     *
     * @param int $count Number of items in the batch.
     * @throws content_exception When the batch exceeds the maximum.
     */
    public static function assert_batch(int $count): void {
        $max = self::maxbatch();
        if ($count > $max) {
            throw new content_exception('invalidrequest', [
                'what' => get_string('contentapi_batchtoolarge', 'core_course', (object) [
                    'max' => $max,
                    'count' => $count,
                ]),
            ]);
        }
    }
}
