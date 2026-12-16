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
 * Preserves existing area files when saving a caller's draft area into a content field.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class file_merger {
    /**
     * Merge existing area files into the caller's draft area, save it back, and rewrite URLs to @@PLUGINFILE@@.
     *
     * @param int $draftitemid Caller's draft item ID.
     * @param \context $context Context owning the target file area.
     * @param string $component Component owning the file area.
     * @param string $filearea File area name.
     * @param int $itemid Item ID within the file area.
     * @param string $text Updated field text referencing draft or existing files.
     * @param int|null $areamaxbytes Maximum total size of the file area in bytes, or null for no limit.
     * @return string Text with file links rewritten to @@PLUGINFILE@@ placeholders.
     * @throws content_exception When the draft area exceeds the file area limit and nothing was saved.
     */
    public static function merge_and_save(
        int $draftitemid,
        \context $context,
        string $component,
        string $filearea,
        int $itemid,
        string $text,
        ?int $areamaxbytes = null,
    ): string {
        global $CFG, $USER;
        require_once($CFG->libdir . '/filelib.php');

        $fs = get_file_storage();
        $draftrecord = [
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
        ];

        foreach ($fs->get_area_files($context->id, $component, $filearea, $itemid, 'id', true) as $file) {
            if ($file->is_directory() && $file->get_filepath() === '/') {
                continue;
            }
            $exists = $fs->file_exists(
                $draftrecord['contextid'],
                'user',
                'draft',
                $draftitemid,
                $file->get_filepath(),
                $file->get_filename(),
            );
            if ($exists) {
                continue;
            }
            $fs->create_file_from_storedfile($draftrecord, $file);
        }

        $saved = file_save_draft_area_files(
            $draftitemid,
            $context->id,
            $component,
            $filearea,
            $itemid,
            ['subdirs' => true, 'maxfiles' => -1, 'areamaxbytes' => $areamaxbytes ?? FILE_AREA_MAX_BYTES_UNLIMITED],
            $text,
        );
        if ($saved === null) {
            // The draft area exceeded the file area limit, so nothing was saved.
            throw new content_exception('invalidrequest', ['what' => 'draftItemId (the draft area exceeds the file area limit)']);
        }

        return $saved;
    }
}
