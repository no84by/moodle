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

/**
 * Lists, adds and removes a user's passkeys.
 *
 * Users add passkeys to their own account only. Those who may update users can remove another user's passkeys,
 * for example after a lost phone.
 *
 * @package    core_auth
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core_auth\passkey\manager;

require_once(__DIR__ . '/../config.php');

$userid = optional_param('id', 0, PARAM_INT);
$delete = optional_param('delete', 0, PARAM_INT);
$confirm = optional_param('confirm', 0, PARAM_BOOL);

require_login(null, false);

$user = core_user::get_user($userid ?: $USER->id, '*', MUST_EXIST);
if (!manager::user_can_use($user) || !manager::can_manage($user)) {
    throw new moodle_exception('passkeynotallowed', 'core_auth');
}
$isown = $user->id == $USER->id;

$url = new moodle_url('/user/passkeys.php', $isown ? [] : ['id' => $user->id]);
$PAGE->set_url($url);
$PAGE->set_context(context_user::instance($user->id));
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('passkeys', 'core_auth'));
$PAGE->set_heading(fullname($user));
if ($isown) {
    $PAGE->navbar->add(get_string('preferences'), new moodle_url('/user/preferences.php'));
}
$PAGE->navbar->add(get_string('passkeys', 'core_auth'), $url);

$manager = new manager();

if ($delete) {
    require_sesskey();
    $passkey = $DB->get_record('user_passkeys', ['id' => $delete, 'userid' => $user->id], '*', MUST_EXIST);
    if ($confirm) {
        $manager->delete_passkey($user, $passkey->id);
        redirect($url);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        get_string('passkeydeleteconfirm', 'core_auth', format_string($passkey->name)),
        new moodle_url($url, ['delete' => $passkey->id, 'confirm' => 1, 'sesskey' => sesskey()]),
        $url,
    );
    echo $OUTPUT->footer();
    die;
}

$form = null;
if ($isown) {
    $form = new \core_auth\form\passkey_form($url);
    if ($data = $form->get_data()) {
        try {
            $manager->register($user, $data->credential, $data->name);
            redirect($url);
        } catch (moodle_exception $e) {
            \core\notification::error($e->getMessage());
        }
    }
}

$passkeys = array_map(fn(stdClass $passkey): array => [
    'name' => format_string($passkey->name),
    'timecreated' => userdate($passkey->timecreated),
    'timelastused' => $passkey->timelastused ? userdate($passkey->timelastused) : get_string('passkeynever', 'core_auth'),
    'deleteurl' => (new moodle_url($url, ['delete' => $passkey->id, 'sesskey' => sesskey()]))->out(false),
], array_values($manager->get_user_passkeys($user->id)));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('passkeys', 'core_auth'));
echo $OUTPUT->render_from_template('core_auth/passkeys', [
    'intro' => get_string('passkeysintro', 'core_auth'),
    'haspasskeys' => !empty($passkeys),
    'passkeys' => $passkeys,
]);
if ($form) {
    echo $OUTPUT->heading(get_string('passkeyadd', 'core_auth'), 3);
    // The options are created after the form was processed, because processing uses up the previous challenge.
    $PAGE->requires->js_call_amd('core_auth/passkey', 'initRegister', [
        '#passkeyaddform',
        json_encode($manager->get_registration_options($user)),
    ]);
    $form->display();
}
echo $OUTPUT->footer();
