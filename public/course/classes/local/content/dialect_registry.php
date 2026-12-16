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

use core\di;
use core\hook\manager;
use core_course\hook\register_multilang_dialects;

/**
 * Registry of multilingual dialects discovered via the register_multilang_dialects hook.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class dialect_registry {
    /** @var array<string, multilang_dialect>|null Cached dialects keyed by lowercase name. */
    private static ?array $dialects = null;

    /**
     * Return all registered multilingual dialects.
     *
     * @return array<string, multilang_dialect>
     */
    public static function all(): array {
        if (self::$dialects === null) {
            self::$dialects = [];
            $hook = new register_multilang_dialects();
            di::get(manager::class)->dispatch($hook);
            foreach ($hook->get_dialects() as $dialect) {
                self::register($dialect);
            }
        }
        return self::$dialects;
    }

    /**
     * Resolve one dialect by name.
     *
     * @param string $name Dialect name (for example 'multilang').
     * @return multilang_dialect
     * @throws content_exception When the dialect is not registered.
     */
    public static function get(string $name): multilang_dialect {
        $key = strtolower($name);
        $dialects = self::all();
        if (!isset($dialects[$key])) {
            throw new content_exception('unknowndialect', ['dialect' => $name]);
        }
        return $dialects[$key];
    }

    /**
     * Register a dialect directly (primarily for unit tests or hook listeners).
     *
     * @param multilang_dialect $dialect Dialect instance.
     */
    public static function register(multilang_dialect $dialect): void {
        self::$dialects ??= [];
        self::$dialects[strtolower($dialect->get_name())] = $dialect;
    }

    /**
     * Clear the cached dialect list so the hook runs again on next lookup.
     */
    public static function reset(): void {
        self::$dialects = null;
    }
}
