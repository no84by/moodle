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
 * Data provider.
 *
 * @package    core_auth
 * @copyright  2018 Frédéric Massart
 * @author     Frédéric Massart <fred@branchup.tech>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace core_auth\privacy;
defined('MOODLE_INTERNAL') || die();

use context;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Data provider class.
 *
 * @package    core_auth
 * @copyright  2018 Frédéric Massart
 * @author     Frédéric Massart <fred@branchup.tech>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\subsystem\provider,
    \core_privacy\local\request\user_preference_provider {

    /**
     * Returns metadata.
     *
     * @param collection $collection The initialised collection to add items to.
     * @return collection A listing of user data stored through this system.
     */
    public static function get_metadata(collection $collection): collection {

        $collection->add_user_preference('auth_forcepasswordchange', 'privacy:metadata:userpref:forcepasswordchange');
        $collection->add_user_preference('create_password', 'privacy:metadata:userpref:createpassword');
        $collection->add_user_preference('login_failed_count', 'privacy:metadata:userpref:loginfailedcount');
        $collection->add_user_preference('login_failed_count_since_success',
            'privacy:metadata:userpref:loginfailedcountsincesuccess');
        $collection->add_user_preference('login_failed_last', 'privacy:metadata:userpref:loginfailedlast');
        $collection->add_user_preference('login_lockout', 'privacy:metadata:userpref:loginlockout');
        $collection->add_user_preference('login_lockout_ignored', 'privacy:metadata:userpref:loginlockoutignored');
        $collection->add_user_preference('login_lockout_secret', 'privacy:metadata:userpref:loginlockoutsecret');

        $collection->add_database_table('user_passkeys', [
            'userid' => 'privacy:metadata:user_passkeys:userid',
            'credentialid' => 'privacy:metadata:user_passkeys:credentialid',
            'credentialidhash' => 'privacy:metadata:user_passkeys:credentialidhash',
            'userhandle' => 'privacy:metadata:user_passkeys:userhandle',
            'publickey' => 'privacy:metadata:user_passkeys:publickey',
            'algorithm' => 'privacy:metadata:user_passkeys:algorithm',
            'signcount' => 'privacy:metadata:user_passkeys:signcount',
            'name' => 'privacy:metadata:user_passkeys:name',
            'aaguid' => 'privacy:metadata:user_passkeys:aaguid',
            'backupeligible' => 'privacy:metadata:user_passkeys:backupeligible',
            'timecreated' => 'privacy:metadata:user_passkeys:timecreated',
            'timelastused' => 'privacy:metadata:user_passkeys:timelastused',
        ], 'privacy:metadata:user_passkeys');

        return $collection;
    }

    /**
     * Export all user preferences for the plugin.
     *
     * @param int $userid The userid of the user whose data is to be exported.
     */
    public static function export_user_preferences(int $userid) {

        $yesno = function($v) {
            return transform::yesno($v);
        };
        $datetime = function($v) {
            return $v ? transform::datetime($v) : null;
        };

        $prefs = [
            ['auth_forcepasswordchange', 'forcepasswordchange', $yesno],
            ['create_password', 'createpassword', $yesno],
            ['login_failed_count', 'loginfailedcount', null],
            ['login_failed_count_since_success', 'loginfailedcountsincesuccess', null],
            ['login_failed_last', 'loginfailedlast', $datetime],
            ['login_lockout', 'loginlockout', $datetime],
            ['login_lockout_ignored', 'loginlockoutignored', $yesno],
            ['login_lockout_secret', 'loginlockoutsecret', null],
        ];

        foreach ($prefs as $prefdata) {
            list($prefname, $langkey, $transformer) = $prefdata;
            $value = get_user_preferences($prefname, null, $userid);
            if ($value === null) {
                continue;
            }
            writer::export_user_preference('core_auth', $prefname, $transformer ? $transformer($value) : $value,
                get_string("privacy:metadata:userpref:{$langkey}", 'core_auth'));
        }
    }

    /**
     * Returns the user context of a user who has passkeys.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $sql = "SELECT DISTINCT ctx.id
                  FROM {context} ctx
                  JOIN {user_passkeys} p ON p.userid = ctx.instanceid AND ctx.contextlevel = :contextlevel
                 WHERE p.userid = :userid";
        $contextlist->add_from_sql($sql, ['contextlevel' => CONTEXT_USER, 'userid' => $userid]);
        return $contextlist;
    }

    /**
     * Adds the owner of a user context, if they have passkeys.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof \core\context\user) {
            return;
        }
        $userlist->add_from_sql(
            'userid',
            "SELECT userid FROM {user_passkeys} WHERE userid = :userid",
            ['userid' => $context->instanceid],
        );
    }

    /**
     * Exports the user's passkeys, without their key material.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \core\context\user || $context->instanceid != $userid) {
                continue;
            }
            $passkeys = $DB->get_records('user_passkeys', ['userid' => $userid], 'timecreated, id');
            $data = array_map(fn($passkey) => (object) [
                'name' => $passkey->name,
                'algorithm' => (int) $passkey->algorithm,
                'signcount' => (int) $passkey->signcount,
                'aaguid' => $passkey->aaguid,
                'backupeligible' => transform::yesno($passkey->backupeligible),
                'timecreated' => transform::datetime($passkey->timecreated),
                'timelastused' => $passkey->timelastused ? transform::datetime($passkey->timelastused) : null,
            ], array_values($passkeys));
            if ($data) {
                writer::with_context($context)->export_data(
                    [get_string('passkeys', 'core_auth')],
                    (object) ['passkeys' => $data],
                );
            }
        }
    }

    /**
     * Deletes the passkeys of the owner of a user context.
     *
     * @param context $context
     */
    public static function delete_data_for_all_users_in_context(context $context) {
        if ($context instanceof \core\context\user) {
            \core_auth\passkey\manager::delete_user_passkeys($context->instanceid);
        }
    }

    /**
     * Deletes the user's passkeys.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \core\context\user && $context->instanceid == $userid) {
                \core_auth\passkey\manager::delete_user_passkeys($userid);
            }
        }
    }

    /**
     * Deletes the passkeys of the approved users in a user context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        $context = $userlist->get_context();
        if ($context instanceof \core\context\user && in_array($context->instanceid, $userlist->get_userids())) {
            \core_auth\passkey\manager::delete_user_passkeys($context->instanceid);
        }
    }
}
