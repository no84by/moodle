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

namespace mod_assign\local;

use core_course\hook\register_content_providers;
use core_course\local\content\cm_content_provider;

/**
 * Content provider for the assign activity module.
 *
 * @package    mod_assign
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class content_provider extends cm_content_provider {
    /**
     * Register this content provider with the Course Content API.
     *
     * @param register_content_providers $hook Registration hook.
     */
    public static function register(register_content_providers $hook): void {
        $hook->add_provider(new self());
    }

    #[\Override]
    protected function modname(): string {
        return 'assign';
    }

    #[\Override]
    protected function content_fields(): array {
        return [
            'activity' => [
                'column' => 'activity',
                'formatcolumn' => 'activityformat',
                'filearea' => 'activityattachment',
                'maxlength' => null,
                'revision' => false,
            ],
        ];
    }
}
