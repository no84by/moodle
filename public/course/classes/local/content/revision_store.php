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
 * Persistence and query helpers for the course_content_revision table.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class revision_store {
    /** @var string Revision table name. */
    public const TABLE = 'course_content_revision';

    /** @var string[] Filter keys accepted by query(), count(), and purge(). */
    private const FILTER_KEYS = ['component', 'itemtype', 'itemid', 'batchid', 'courseid'];

    /**
     * Insert a revision record.
     *
     * @param \stdClass $row Revision row without ID.
     * @return int Inserted revision ID.
     */
    public static function record(\stdClass $row): int {
        global $DB;
        return (int) $DB->insert_record(self::TABLE, $row);
    }

    /**
     * Fetch a single revision by ID.
     *
     * @param int $id Revision ID.
     * @return \stdClass
     * @throws content_exception When the revision does not exist.
     */
    public static function get(int $id): \stdClass {
        global $DB;
        $row = $DB->get_record(self::TABLE, ['id' => $id]);
        if (!$row) {
            throw new content_exception('revisionnotfound');
        }
        return $row;
    }

    /**
     * Fetch all revisions belonging to a batch in creation order.
     *
     * @param string $batchid Batch UUID.
     * @return \stdClass[] Keyed by revision ID.
     */
    public static function for_batch(string $batchid): array {
        global $DB;
        return $DB->get_records(self::TABLE, ['batchid' => $batchid], 'id ASC');
    }

    /**
     * Query revisions matching a filter, newest first.
     *
     * @param array $filter Any of component, itemtype, itemid, batchid, courseid, olderthan, exclude.
     * @param int $page Zero-based page index.
     * @param int $perpage Page size.
     * @return \stdClass[] Keyed by revision ID.
     */
    public static function query(array $filter, int $page = 0, int $perpage = 100): array {
        global $DB;
        [$where, $params] = self::where($filter);
        return $DB->get_records_select(self::TABLE, $where, $params, 'id DESC', '*', $page * $perpage, $perpage);
    }

    /**
     * List the distinct items that have revisions matching a filter.
     *
     * @param array $filter Any of component, itemtype, itemid, batchid, courseid, olderthan, exclude.
     * @return \stdClass[] Objects with component, itemtype and itemid.
     */
    public static function items(array $filter): array {
        global $DB;
        [$where, $params] = self::where($filter);
        $rs = $DB->get_recordset_sql(
            "SELECT DISTINCT component, itemtype, itemid FROM {" . self::TABLE . "} WHERE {$where}",
            $params,
        );
        $items = [];
        foreach ($rs as $row) {
            $items[] = $row;
        }
        $rs->close();
        return $items;
    }

    /**
     * Count revisions matching a filter.
     *
     * @param array $filter Any of component, itemtype, itemid, batchid, courseid, olderthan, exclude.
     * @return int
     */
    public static function count(array $filter): int {
        global $DB;
        [$where, $params] = self::where($filter);
        return (int) $DB->count_records_select(self::TABLE, $where, $params);
    }

    /**
     * Mark a revision as having been undone by a subsequent revision.
     *
     * @param int $id Undone revision ID.
     * @param int $byrevisionid Undoing revision ID.
     */
    public static function mark_undone(int $id, int $byrevisionid): void {
        global $DB;
        $DB->set_field(self::TABLE, 'undoneby', $byrevisionid, ['id' => $id]);
    }

    /**
     * Update the stored new text, format, and hash after post-write canonical re-read.
     *
     * @param int $id Revision ID.
     * @param string|null $text Canonical stored text.
     * @param int $format Stored format.
     * @param string $hash Keyed hash of the stored value.
     */
    public static function set_new(int $id, ?string $text, int $format, string $hash): void {
        global $DB;
        $DB->update_record(self::TABLE, (object) [
            'id' => $id,
            'newtext' => $text,
            'newformat' => $format,
            'newhash' => $hash,
        ]);
    }

    /**
     * Return whether a batch consists of undo operations.
     *
     * @param string $batchid Batch UUID.
     * @return bool
     */
    public static function is_undo_batch(string $batchid): bool {
        global $DB;
        return $DB->record_exists_sql(
            "SELECT 1
               FROM {" . self::TABLE . "} r
              WHERE r.batchid = :batchid
                AND EXISTS (
                    SELECT 1 FROM {" . self::TABLE . "} u WHERE u.undoneby = r.id
                )",
            ['batchid' => $batchid],
        );
    }

    /**
     * Return whether a batch exists and every revision in it has already been undone.
     *
     * @param string $batchid Batch UUID.
     * @return bool
     */
    public static function is_fully_undone(string $batchid): bool {
        global $DB;
        return $DB->record_exists(self::TABLE, ['batchid' => $batchid])
            && !$DB->record_exists_select(
                self::TABLE,
                'batchid = :batchid AND (undoneby IS NULL OR undoneby = 0)',
                ['batchid' => $batchid],
            );
    }

    /**
     * Delete revisions matching a filter.
     *
     * @param array $filter Any of component, itemtype, itemid, batchid, courseid, olderthan, exclude.
     * @return int Number of deleted rows.
     */
    public static function purge(array $filter): int {
        global $DB;
        [$where, $params] = self::where($filter);
        $count = (int) $DB->count_records_select(self::TABLE, $where, $params);
        if ($count > 0) {
            $DB->delete_records_select(self::TABLE, $where, $params);
        }
        return $count;
    }

    /**
     * Prune revisions older than the specified number of days.
     *
     * @param int $days Age threshold in days; zero or less performs no deletion.
     * @return int Number of deleted rows.
     */
    public static function prune_older_than(int $days): int {
        if ($days <= 0) {
            return 0;
        }
        return self::purge(['olderthan' => time() - $days * DAYSECS]);
    }

    /**
     * Build a parameterised WHERE clause from a filter array.
     *
     * @param array $filter Filter criteria.
     * @return array{0: string, 1: array}
     * @throws \core\exception\coding_exception On unknown keys or non-scalar values.
     */
    private static function where(array $filter): array {
        $conds = ['1 = 1'];
        $params = [];
        foreach ($filter as $key => $value) {
            if ($key === 'olderthan') {
                $conds[] = 'timecreated < :olderthan';
                $params['olderthan'] = (int) $value;
            } else if ($key === 'exclude') {
                // Items (objects with component, itemtype, itemid) whose revisions are left out.
                foreach (array_values($value) as $i => $item) {
                    $conds[] = "NOT (component = :excomponent{$i} AND itemtype = :exitemtype{$i} AND itemid = :exitemid{$i})";
                    $params["excomponent{$i}"] = (string) $item->component;
                    $params["exitemtype{$i}"] = (string) $item->itemtype;
                    $params["exitemid{$i}"] = (int) $item->itemid;
                }
            } else if (in_array($key, self::FILTER_KEYS, true)) {
                if ($value === null || is_array($value) || is_object($value)) {
                    throw new \core\exception\coding_exception("Revision filter value for {$key} must be a scalar.");
                }
                $conds[] = "{$key} = :{$key}";
                $params[$key] = $value;
            } else {
                throw new \core\exception\coding_exception("Unknown revision filter key: {$key}");
            }
        }
        return [implode(' AND ', $conds), $params];
    }
}
