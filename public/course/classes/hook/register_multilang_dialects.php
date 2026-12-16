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

namespace core_course\hook;

use core\hook\described_hook;
use core_course\local\content\multilang_dialect;

/**
 * Hook allowing core and plugins to register multilingual markup dialects.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class register_multilang_dialects implements described_hook {
    /** @var array<string, multilang_dialect> Registered dialects keyed by lowercase dialect name. */
    private array $dialects = [];

    /**
     * Register a multilingual dialect.
     *
     * @param multilang_dialect $dialect The dialect instance.
     */
    public function add_dialect(multilang_dialect $dialect): void {
        $this->dialects[strtolower($dialect->get_name())] = $dialect;
    }

    /**
     * Return all registered multilingual dialects.
     *
     * @return array<string, multilang_dialect>
     */
    public function get_dialects(): array {
        return $this->dialects;
    }

    #[\Override]
    public static function get_hook_description(): string {
        return 'Allows core and plugins to register multilingual block dialects for the Course Content API.';
    }

    #[\Override]
    public static function get_hook_tags(): array {
        return ['course', 'content', 'filter'];
    }
}
