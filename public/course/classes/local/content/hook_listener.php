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

use core_course\hook\register_content_providers as register_content_providers_hook;
use core_course\hook\register_multilang_dialects as register_multilang_dialects_hook;

/**
 * Core hook callbacks registering built-in course providers and the core multilang dialect.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class hook_listener {
    /**
     * Register core_course's built-in course and section content providers.
     *
     * @param register_content_providers_hook $hook The registration hook.
     */
    public static function register_content_providers(register_content_providers_hook $hook): void {
        $hook->add_provider(new course_provider());
        $hook->add_provider(new section_provider());
    }

    /**
     * Register core's span-based filter_multilang dialect.
     *
     * @param register_multilang_dialects_hook $hook The dialect registration hook.
     */
    public static function register_multilang_dialects(register_multilang_dialects_hook $hook): void {
        $hook->add_dialect(new span_multilang_dialect());
    }
}
