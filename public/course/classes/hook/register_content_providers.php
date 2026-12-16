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
use core_course\local\content\content_provider;

/**
 * Hook allowing components and plugins to register course content providers.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class register_content_providers implements described_hook {
    /** @var array<string, content_provider> Registered content providers keyed by component:itemtype. */
    private array $providers = [];

    /**
     * Register a content provider.
     *
     * @param content_provider $provider The content provider instance.
     */
    public function add_provider(content_provider $provider): void {
        $key = $provider->get_component() . ':' . $provider->get_itemtype();
        $this->providers[$key] = $provider;
    }

    /**
     * Return all registered content providers.
     *
     * @return array<string, content_provider>
     */
    public function get_providers(): array {
        return $this->providers;
    }

    #[\Override]
    public static function get_hook_description(): string {
        return 'Allows core subsystems, activity modules, and plugins to register content providers for the Course Content API.';
    }

    #[\Override]
    public static function get_hook_tags(): array {
        return ['course', 'content'];
    }
}
