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

namespace core\event;

/**
 * Event triggered when a passkey is removed from a user account.
 *
 * @package    core
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class user_passkey_deleted extends base {
    /**
     * Creates the event from a passkey record.
     *
     * @param \stdClass $passkey A record of the user_passkeys table.
     * @return self
     */
    public static function create_from_passkey(\stdClass $passkey): self {
        return self::create([
            'objectid' => $passkey->id,
            'context' => \context_user::instance($passkey->userid),
            'relateduserid' => $passkey->userid,
        ]);
    }

    #[\Override]
    protected function init() {
        $this->data['objecttable'] = 'user_passkeys';
        $this->data['crud'] = 'd';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    #[\Override]
    public static function get_name() {
        return get_string('eventuserpasskeydeleted', 'auth');
    }

    #[\Override]
    public function get_description() {
        return "The user with id '$this->userid' removed the passkey with id '$this->objectid' from the account " .
            "of the user with id '$this->relateduserid'.";
    }

    #[\Override]
    public function get_url() {
        return new \moodle_url('/user/passkeys.php', ['id' => $this->relateduserid]);
    }

    #[\Override]
    protected function validate_data() {
        parent::validate_data();
        if (!$this->relateduserid) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
    }

    #[\Override]
    public static function get_objectid_mapping() {
        return base::NOT_MAPPED;
    }

    #[\Override]
    public static function get_other_mapping() {
        return false;
    }
}
