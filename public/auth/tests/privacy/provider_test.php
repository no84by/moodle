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
 * Data provider tests.
 *
 * @package    core_auth
 * @category   test
 * @copyright  2018 Frédéric Massart
 * @author     Frédéric Massart <fred@branchup.tech>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace core_auth\privacy;

defined('MOODLE_INTERNAL') || die();
global $CFG;

use core_privacy\tests\provider_testcase;
use core_privacy\local\request\transform;
use core_privacy\local\request\writer;
use core_auth\privacy\provider;

/**
 * Data provider testcase class.
 *
 * @package    core_auth
 * @category   test
 * @copyright  2018 Frédéric Massart
 * @author     Frédéric Massart <fred@branchup.tech>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(provider::class)]
final class provider_test extends provider_testcase {

    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    public function test_export_user_preferences(): void {
        $dg = $this->getDataGenerator();
        $u1 = $dg->create_user();
        $u2 = $dg->create_user();
        $sysctx = \context_system::instance();
        $now = time();

        // Check nothing is there.
        writer::reset();
        provider::export_user_preferences($u1->id);
        $prefs = writer::with_context($sysctx)->get_user_preferences('core_auth');
        $this->assertEmpty((array) $prefs);

        // Set some preferences.
        set_user_preference('auth_forcepasswordchange', 1, $u1);
        set_user_preference('create_password', 1, $u1);
        set_user_preference('login_failed_count', 18, $u1);
        set_user_preference('login_failed_count_since_success', 7, $u1);
        set_user_preference('login_failed_last', $now - DAYSECS, $u1);
        set_user_preference('login_lockout', $now - HOURSECS, $u1);
        set_user_preference('login_lockout_ignored', 0, $u1);
        set_user_preference('login_lockout_secret', 'Hello world!', $u1);

        set_user_preference('auth_forcepasswordchange', 0, $u2);
        set_user_preference('create_password', 0, $u2);
        set_user_preference('login_lockout_ignored', 1, $u2);

        // Check user 1.
        writer::reset();
        provider::export_user_preferences($u1->id);
        $prefs = writer::with_context($sysctx)->get_user_preferences('core_auth');
        $this->assertEquals(transform::yesno(true), $prefs->auth_forcepasswordchange->value);
        $this->assertEquals(transform::yesno(true), $prefs->create_password->value);
        $this->assertEquals(18, $prefs->login_failed_count->value);
        $this->assertEquals(7, $prefs->login_failed_count_since_success->value);
        $this->assertEquals(transform::datetime($now - DAYSECS), $prefs->login_failed_last->value);
        $this->assertEquals(transform::datetime($now - HOURSECS), $prefs->login_lockout->value);
        $this->assertEquals(transform::yesno(false), $prefs->login_lockout_ignored->value);
        $this->assertEquals('Hello world!', $prefs->login_lockout_secret->value);

        // Check user 2.
        writer::reset();
        provider::export_user_preferences($u2->id);
        $prefs = writer::with_context($sysctx)->get_user_preferences('core_auth');
        $this->assertEquals(transform::yesno(false), $prefs->auth_forcepasswordchange->value);
        $this->assertEquals(transform::yesno(false), $prefs->create_password->value);
        $this->assertObjectNotHasProperty('login_failed_count', $prefs);
        $this->assertObjectNotHasProperty('login_failed_count_since_success', $prefs);
        $this->assertObjectNotHasProperty('login_failed_last', $prefs);
        $this->assertObjectNotHasProperty('login_lockout', $prefs);
        $this->assertEquals(transform::yesno(true), $prefs->login_lockout_ignored->value);
        $this->assertObjectNotHasProperty('login_lockout_secret', $prefs);
    }

    /**
     * Adds a passkey row for a user.
     *
     * @param int $userid
     * @param string $name
     * @return \stdClass
     */
    private function create_passkey(int $userid, string $name): \stdClass {
        global $DB;
        $credentialid = random_bytes(32);
        $record = (object) [
            'userid' => $userid,
            'credentialid' => base64_encode($credentialid),
            'credentialidhash' => hash('sha256', $credentialid),
            'userhandle' => bin2hex(random_bytes(32)),
            'publickey' => 'PEM',
            'algorithm' => -7,
            'signcount' => 3,
            'name' => $name,
            'aaguid' => '00000000-0000-0000-0000-000000000000',
            'backupeligible' => 1,
            'timecreated' => time() - DAYSECS,
            'timelastused' => 0,
        ];
        $record->id = $DB->insert_record('user_passkeys', $record);
        return $record;
    }

    public function test_get_metadata_describes_every_passkey_field(): void {
        global $DB;
        $collection = provider::get_metadata(new \core_privacy\local\metadata\collection('core_auth'));
        $table = array_values(array_filter(
            $collection->get_collection(),
            fn($item) => $item instanceof \core_privacy\local\metadata\types\database_table
                && $item->get_name() === 'user_passkeys',
        ));
        $this->assertCount(1, $table);
        $columns = array_diff(array_keys($DB->get_columns('user_passkeys')), ['id']);
        $this->assertEqualsCanonicalizing($columns, array_keys($table[0]->get_privacy_fields()));
    }

    public function test_passkey_contexts_and_users(): void {
        $u1 = $this->getDataGenerator()->create_user();
        $u2 = $this->getDataGenerator()->create_user();
        $this->create_passkey($u1->id, 'Laptop');
        $this->create_passkey($u1->id, 'Phone');
        $u1ctx = \context_user::instance($u1->id);
        $u2ctx = \context_user::instance($u2->id);

        $this->assertEquals([$u1ctx->id], provider::get_contexts_for_userid($u1->id)->get_contextids());
        $this->assertEmpty(provider::get_contexts_for_userid($u2->id)->get_contextids());

        $userlist = new \core_privacy\local\request\userlist($u1ctx, 'core_auth');
        provider::get_users_in_context($userlist);
        $this->assertEquals([$u1->id], $userlist->get_userids());
        $userlist = new \core_privacy\local\request\userlist($u2ctx, 'core_auth');
        provider::get_users_in_context($userlist);
        $this->assertEmpty($userlist->get_userids());
        $syslist = new \core_privacy\local\request\userlist(\context_system::instance(), 'core_auth');
        provider::get_users_in_context($syslist);
        $this->assertEmpty($syslist->get_userids());
    }

    public function test_export_passkeys_without_key_material(): void {
        $u1 = $this->getDataGenerator()->create_user();
        $u2 = $this->getDataGenerator()->create_user();
        $this->create_passkey($u1->id, 'Laptop');
        $this->create_passkey($u2->id, 'Phone');
        $u1ctx = \context_user::instance($u1->id);

        writer::reset();
        provider::export_user_data(new \core_privacy\local\request\approved_contextlist($u1, 'core_auth', [$u1ctx->id]));
        $data = writer::with_context($u1ctx)->get_data([get_string('passkeys', 'core_auth')]);
        $this->assertCount(1, $data->passkeys);
        $passkey = $data->passkeys[0];
        $this->assertSame('Laptop', $passkey->name);
        $this->assertSame(-7, $passkey->algorithm);
        $this->assertSame(3, $passkey->signcount);
        $this->assertSame(transform::yesno(1), $passkey->backupeligible);
        foreach (['credentialid', 'credentialidhash', 'userhandle', 'publickey'] as $field) {
            $this->assertObjectNotHasProperty($field, $passkey);
        }
    }

    public function test_delete_passkeys(): void {
        global $DB;
        $u1 = $this->getDataGenerator()->create_user();
        $u2 = $this->getDataGenerator()->create_user();
        $u3 = $this->getDataGenerator()->create_user();
        foreach ([$u1, $u2, $u3] as $user) {
            $this->create_passkey($user->id, 'Laptop');
        }
        $sysctx = \context_system::instance();
        $u1ctx = \context_user::instance($u1->id);
        $u2ctx = \context_user::instance($u2->id);
        $u3ctx = \context_user::instance($u3->id);

        // Non-user contexts must not delete any passkeys.
        provider::delete_data_for_all_users_in_context($sysctx);
        $this->assertTrue($DB->record_exists('user_passkeys', ['userid' => $u1->id]));
        $this->assertTrue($DB->record_exists('user_passkeys', ['userid' => $u2->id]));
        $this->assertTrue($DB->record_exists('user_passkeys', ['userid' => $u3->id]));

        provider::delete_data_for_all_users_in_context($u1ctx);
        $this->assertFalse($DB->record_exists('user_passkeys', ['userid' => $u1->id]));
        $this->assertTrue($DB->record_exists('user_passkeys', ['userid' => $u2->id]));
        $this->assertTrue($DB->record_exists('user_passkeys', ['userid' => $u3->id]));

        // Wrong contexts for the approved user must not delete their passkeys or another user's passkeys.
        provider::delete_data_for_user(
            new \core_privacy\local\request\approved_contextlist($u2, 'core_auth', [$u3ctx->id, $sysctx->id]),
        );
        $this->assertTrue($DB->record_exists('user_passkeys', ['userid' => $u2->id]));
        $this->assertTrue($DB->record_exists('user_passkeys', ['userid' => $u3->id]));

        provider::delete_data_for_user(new \core_privacy\local\request\approved_contextlist($u2, 'core_auth', [$u2ctx->id]));
        $this->assertFalse($DB->record_exists('user_passkeys', ['userid' => $u2->id]));
        $this->assertTrue($DB->record_exists('user_passkeys', ['userid' => $u3->id]));

        // Non-matching user IDs or non-user contexts in approved_userlist must not delete passkeys.
        provider::delete_data_for_users(new \core_privacy\local\request\approved_userlist($u3ctx, 'core_auth', [$u2->id]));
        provider::delete_data_for_users(new \core_privacy\local\request\approved_userlist($sysctx, 'core_auth', [$u3->id]));
        $this->assertTrue($DB->record_exists('user_passkeys', ['userid' => $u3->id]));

        provider::delete_data_for_users(new \core_privacy\local\request\approved_userlist($u3ctx, 'core_auth', [$u3->id]));
        $this->assertFalse($DB->record_exists('user_passkeys', ['userid' => $u3->id]));
    }
}
