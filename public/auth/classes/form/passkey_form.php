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

namespace core_auth\form;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/authlib.php');
require_once($CFG->libdir . '/formslib.php');

/**
 * Form to add a passkey to the current user's account.
 *
 * The current password is asked for, so that a hijacked session cannot quietly add a passkey.
 *
 * @package    core_auth
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class passkey_form extends \moodleform {
    #[\Override]
    protected function definition() {
        $mform = $this->_form;
        $mform->updateAttributes(['id' => 'passkeyaddform']);

        $mform->addElement('static', 'passkeyaddhelp', '', get_string('passkeyaddhelp', 'core_auth'));

        $mform->addElement('text', 'name', get_string('passkeyname', 'core_auth'), [
            'maxlength' => \core_auth\passkey\manager::NAME_MAXLENGTH,
            'size' => 30,
        ]);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addHelpButton('name', 'passkeyname', 'core_auth');

        $mform->addElement('password', 'currentpassword', get_string('password'), ['autocomplete' => 'current-password']);
        $mform->setType('currentpassword', PARAM_RAW);
        $mform->addRule('currentpassword', null, 'required', null, 'client');

        $mform->addElement('hidden', 'credential', '');
        $mform->setType('credential', PARAM_RAW);

        $this->add_action_buttons(false, get_string('passkeyadd', 'core_auth'));
    }

    #[\Override]
    public function validation($data, $files) {
        global $DB, $USER;
        $errors = parent::validation($data, $files);

        // Check the password like a login: refused while locked out, and a wrong password counts as a failed login.
        $user = $DB->get_record('user', ['id' => $USER->id], '*', MUST_EXIST);
        if (login_is_lockedout($user)) {
            $errors['currentpassword'] = get_string('accountlocked', 'admin');
        } else if (!validate_internal_user_password($user, $data['currentpassword'])) {
            login_attempt_failed($user);
            $errors['currentpassword'] = get_string('invalidlogin');
        } else {
            login_attempt_valid($user);
        }
        $name = trim($data['name']);
        if ($name === '') {
            $errors['name'] = get_string('required');
        } else if (\core_text::strlen($name) > \core_auth\passkey\manager::NAME_MAXLENGTH) {
            $errors['name'] = get_string('maximumchars', '', \core_auth\passkey\manager::NAME_MAXLENGTH);
        } else if (empty($data['credential'])) {
            $errors['name'] = get_string('passkeyinvalid', 'core_auth');
        }
        return $errors;
    }
}
