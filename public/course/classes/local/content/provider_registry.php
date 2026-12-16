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
use core_course\hook\register_content_providers;

/**
 * Registry of content providers discovered via the register_content_providers hook.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider_registry {
    /** @var array<string, content_provider>|null Cached providers keyed by component:itemtype. */
    private static ?array $providers = null;

    /**
     * Return all registered content providers keyed by component:itemtype.
     *
     * @return array<string, content_provider>
     */
    public static function all(): array {
        if (self::$providers === null) {
            self::$providers = [];
            $hook = new register_content_providers();
            di::get(manager::class)->dispatch($hook);
            foreach ($hook->get_providers() as $provider) {
                self::register($provider);
            }
        }
        return self::$providers;
    }

    /**
     * Look up one content provider by component and item type.
     *
     * @param string $component Component name.
     * @param string $itemtype Item type name.
     * @return content_provider
     * @throws content_exception When no provider matches the pair.
     */
    public static function get(string $component, string $itemtype): content_provider {
        $key = $component . ':' . $itemtype;
        $providers = self::all();
        if (!isset($providers[$key])) {
            throw new content_exception('invalidfield', ['what' => $component . ' ' . $itemtype]);
        }
        return $providers[$key];
    }

    /**
     * Register a content provider directly (for unit tests or hook listeners).
     *
     * @param content_provider $provider Content provider instance.
     */
    public static function register(content_provider $provider): void {
        self::$providers ??= [];
        $key = $provider->get_component() . ':' . $provider->get_itemtype();
        self::$providers[$key] = $provider;
    }

    /**
     * Clear the cached provider map so the hook runs again on next access.
     */
    public static function reset(): void {
        self::$providers = null;
    }
}
