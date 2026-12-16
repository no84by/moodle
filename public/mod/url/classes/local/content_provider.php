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

namespace mod_url\local;

use core_course\hook\register_content_providers;
use core_course\local\content\cm_content_provider;
use core_course\local\content\content_exception;
use core_course\local\content\content_item;
use core_course\local\content\field_value;

/**
 * Content provider for the url resource module.
 *
 * @package    mod_url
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
        return 'url';
    }

    #[\Override]
    protected function content_fields(): array {
        return [
            'externalurl' => [
                'column' => 'externalurl',
                'formatcolumn' => null,
                'filearea' => null,
                'maxlength' => null,
                'revision' => false,
            ],
        ];
    }

    #[\Override]
    protected function validate_and_normalize_value(content_item $item, string $field, field_value $new): field_value {
        global $CFG;

        if ($field !== 'externalurl') {
            return parent::validate_and_normalize_value($item, $field, $new);
        }

        require_once($CFG->dirroot . '/mod/url/locallib.php');
        if (trim($new->text) === '') {
            throw new content_exception('invalidvalue', [
                'field' => $field,
                'detail' => 'This is not a valid web address.',
            ]);
        }

        $fixed = url_fix_submitted_url($new->text);
        if (preg_match('|^/|', $fixed)) {
            $clean = clean_param($fixed, PARAM_URL);
            if (str_starts_with($fixed, '//') || $clean === '' || $clean !== $fixed) {
                throw new content_exception('invalidvalue', [
                    'field' => $field,
                    'detail' => 'This is not a valid web address.',
                ]);
            }
            return new field_value($clean, $new->format);
        }

        if (!url_appears_valid_url($fixed)) {
            throw new content_exception('invalidvalue', [
                'field' => $field,
                'detail' => 'This is not a valid web address.',
            ]);
        }

        $clean = clean_param($fixed, PARAM_URL);
        if ($clean === '' || $clean !== $fixed) {
            throw new content_exception('invalidvalue', [
                'field' => $field,
                'detail' => 'This is not a valid web address.',
            ]);
        }

        return new field_value($clean, $new->format);
    }
}
