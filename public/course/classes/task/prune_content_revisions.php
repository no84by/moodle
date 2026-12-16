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

namespace core_course\task;

use core\task\scheduled_task;
use core_course\local\content\revision_store;

/**
 * Scheduled task pruning Course Content API revision records older than the configured retention period.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class prune_content_revisions extends scheduled_task {
    #[\Override]
    public function get_name(): string {
        return get_string('taskprunecontentrevisions', 'core_course');
    }

    #[\Override]
    public function execute(): void {
        $raw = get_config('core_course', 'contentapiretentiondays');
        $days = ($raw === false || $raw === '') ? 90 : (int) $raw;
        if ($days <= 0) {
            return;
        }
        $count = revision_store::prune_older_than($days);
        mtrace("core_course: pruned {$count} content revision(s) older than {$days} days.");
    }
}
